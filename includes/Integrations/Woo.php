<?php
namespace RiseReserve\Integrations;

if (!defined('ABSPATH')) exit;

class Woo {

    public function hooks(): void {
        add_action('woocommerce_before_calculate_totals', [$this,'apply_line_prices'], 20);
        add_action('woocommerce_checkout_create_order_line_item', [$this,'copy_cart_meta_to_order_item'], 10, 4);

        // name in cart/order = _rr_title
        add_filter('woocommerce_cart_item_name', [$this,'cart_item_name'], 10, 3);
        add_filter('woocommerce_order_item_name', [$this,'order_item_name'], 10, 2);

        // Insert rows on order creation
        add_action('woocommerce_new_order', [$this,'insert_bookings_for_order'], 15);
        add_action('woocommerce_checkout_order_processed', [$this,'insert_bookings_for_order'], 15);

        // Remove rows on cancel/refund
        add_action('woocommerce_order_status_cancelled', [$this,'remove_bookings_for_order'], 10);
        add_action('woocommerce_order_fully_refunded',  [$this,'remove_bookings_for_order'], 10);

        // Release holds if cart items removed / emptied
        add_action('woocommerce_cart_item_removed', [$this,'release_hold_on_remove'], 10, 2);
        add_action('woocommerce_cart_emptied',      [$this,'release_all_holds_on_empty'], 10);
    }

    // price from _rr_price
    public function apply_line_prices($cart){
        if (is_admin() && !defined('DOING_AJAX')) return;
        foreach ($cart->get_cart() as $item) {
            if (!empty($item['_rr_price'])) {
                $item['data']->set_price( (float)$item['_rr_price'] );
            }
        }
    }

    public function copy_cart_meta_to_order_item($item, $cart_item_key, $values, $order){
        foreach (['_rr_booking_id','_rr_title','_rr_price','_rr_hall_id','_rr_date','_rr_from','_rr_to','_rr_guests'] as $k) {
            if (isset($values[$k])) $item->add_meta_data($k, $values[$k], true);
        }
    }

    public function cart_item_name($name, $cart_item, $cart_key){
        if (!empty($cart_item['_rr_title'])) return esc_html($cart_item['_rr_title']);
        return $name;
    }
    public function order_item_name($name, $item){
        $t = $item->get_meta('_rr_title', true);
        return $t ? esc_html($t) : $name;
    }

    public function insert_bookings_for_order($order_id){
        $order = wc_get_order($order_id); if (!$order) return;

        global $wpdb; $table = $this->detect_table($wpdb); if (!$table) return;

        $cols = $wpdb->get_results("SHOW COLUMNS FROM {$table}", ARRAY_A);
        $names = $cols ? array_map(fn($c)=>$c['Field'], $cols) : [];
        $hasStatus = in_array('status', $names, true);
        $hasOrder  = in_array('order_id', $names, true);
        $hasItem   = in_array('order_item_id', $names, true);

        foreach ($order->get_items() as $item_id=>$item) {
            $hall_id = (int)$item->get_meta('_rr_hall_id', true);
            $date    = (string)$item->get_meta('_rr_date', true);
            $from    = substr((string)$item->get_meta('_rr_from', true),0,5);
            $to      = substr((string)$item->get_meta('_rr_to', true),0,5);
            if (!$hall_id || !$date || !$from || !$to) continue;

            $table_hall = (int)get_post_meta($hall_id, '_rr_table_hall_id', true) ?: $hall_id;

            $data = [
                'hall_id'   => $table_hall,
                'date'      => $date,
                'from_time' => $from,
                'to_time'   => $to,
            ];
            if ($hasStatus) $data['status'] = 'booked';
            if ($hasOrder)  $data['order_id'] = (int)$order_id;
            if ($hasItem)   $data['order_item_id'] = (int)$item_id;

            $fmt = ['%d','%s','%s','%s']; if ($hasStatus) $fmt[]='%s'; if ($hasOrder) $fmt[]='%d'; if ($hasItem) $fmt[]='%d';

            if ($wpdb->insert($table, $data, $fmt)) {
                $row_id = (int)$wpdb->insert_id;
                $item->add_meta_data('_rr_table_row_id', $row_id, true);
                $item->save();

                $bid = (int)$item->get_meta('_rr_booking_id', true);
                if ($bid) {
                    update_post_meta($bid,'_rr_order_id',$order_id);
                    update_post_meta($bid,'_rr_status','confirmed');
                    update_post_meta($bid,'_rr_table_row_id',$row_id);
                }
            }
        }
    }

    public function remove_bookings_for_order($order_id){
        $order = wc_get_order($order_id); if (!$order) return;
        global $wpdb; $table = $this->detect_table($wpdb); if (!$table) return;

        $cols = $wpdb->get_results("SHOW COLUMNS FROM {$table}", ARRAY_A);
        $names = $cols ? array_map(fn($c)=>$c['Field'], $cols) : [];
        $hasRow  = in_array('id', $names, true);
        $hasOrd  = in_array('order_id', $names, true);
        $hasItem = in_array('order_item_id', $names, true);

        foreach ($order->get_items() as $item_id=>$item) {
            $row_id = (int)$item->get_meta('_rr_table_row_id', true);
            if ($row_id && $hasRow) $wpdb->delete($table, ['id'=>$row_id], ['%d']);
            elseif ($hasOrd && $hasItem) $wpdb->delete($table, ['order_id'=>(int)$order_id, 'order_item_id'=>(int)$item_id], ['%d','%d']);

            $bid = (int)$item->get_meta('_rr_booking_id', true);
            if ($bid) update_post_meta($bid,'_rr_status','cancelled');
        }
    }

    public function release_hold_on_remove($cart_item_key, $cart){
        $removed = $cart->removed_cart_contents[$cart_item_key] ?? null; if (!$removed) return;
        $bid = (int)($removed['_rr_booking_id'] ?? 0);
        if ($bid) $this->release_hold($bid);
        if (WC()->session && $bid) {
            $ids = (array)WC()->session->get('rr_hold_ids', []);
            $ids = array_diff($ids, [$bid]);
            WC()->session->set('rr_hold_ids', array_values($ids));
        }
    }
    public function release_all_holds_on_empty(){
        if (!WC()->session) return;
        $ids = (array)WC()->session->get('rr_hold_ids', []);
        foreach ($ids as $bid) $this->release_hold($bid);
        WC()->session->set('rr_hold_ids', []);
    }
    private function release_hold($bid){
        update_post_meta((int)$bid,'_rr_status','void');
        update_post_meta((int)$bid,'_rr_hold_until', gmdate('Y-m-d H:i:s', time()-60));
    }

    private function detect_table($wpdb){
        foreach ([$wpdb->prefix.'rr_bookings', $wpdb->prefix.'riseres_bookings', $wpdb->prefix.'rise_reserve_bookings'] as $cand) {
            $has = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $cand));
            if ($has) return $cand;
        }
        return null;
    }
}