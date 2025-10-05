<?php
namespace RiseReserve\Admin;

if (!defined('ABSPATH')) exit;

class BookingsCPT {

    public function hooks(){
        add_action('init',               [$this,'register_cpt']);          // <-- register the CPT
        add_action('add_meta_boxes',     [$this,'add_meta']);
        add_action('manage_rr_booking_posts_columns',        [$this,'cols']);
        add_action('manage_rr_booking_posts_custom_column',  [$this,'col_content'], 10, 2);
        add_filter('manage_edit-rr_booking_sortable_columns',[$this,'cols_sortable']);

        add_action('admin_post_rr_booking_cancel', [$this,'handle_cancel']);
        add_action('admin_post_rr_booking_refund', [$this,'handle_refund']);
    }

    public function register_cpt(){
        $labels = [
            'name'               => __('Bookings','risereserve'),
            'singular_name'      => __('Booking','risereserve'),
            'menu_name'          => __('Bookings','risereserve'),
            'add_new'            => __('Add Booking','risereserve'),
            'add_new_item'       => __('Add Booking','risereserve'),
            'edit_item'          => __('Edit Booking','risereserve'),
            'new_item'           => __('New Booking','risereserve'),
            'view_item'          => __('View Booking','risereserve'),
            'search_items'       => __('Search Bookings','risereserve'),
            'not_found'          => __('No bookings found','risereserve'),
            'not_found_in_trash' => __('No bookings in trash','risereserve'),
        ];
        $args = [
            'labels'             => $labels,
            'public'             => false,
            'show_ui'            => true,
            'show_in_menu'       => true,
            'menu_icon'          => 'dashicons-calendar-alt',
            'capability_type'    => 'post',
            'hierarchical'       => false,
            'supports'           => ['title'],
            'has_archive'        => false,
            'rewrite'            => false,
        ];
        register_post_type('rr_booking', $args);
    }

    // ------- admin list columns -------
    public function cols($cols){
        $out = [];
        $out['cb']      = $cols['cb'] ?? '';
        $out['title']   = __('Booking','risereserve');
        $out['hall']    = __('Hall','risereserve');
        $out['when']    = __('When','risereserve');
        $out['guests']  = __('Guests','risereserve');
        $out['price']   = __('Price','risereserve');
        $out['status']  = __('Status','risereserve');
        $out['order']   = __('Order','risereserve');
        $out['date']    = $cols['date'] ?? __('Date');
        return $out;
    }
    public function col_content($col, $post_id){
        switch ($col){
            case 'hall':
                $hid = (int)get_post_meta($post_id,'_rr_hall_id',true);
                echo $hid ? '#'.esc_html($hid).' — '.esc_html(get_the_title($hid)) : '—';
                break;
            case 'when':
                $d = get_post_meta($post_id,'_rr_date',true);
                $f = substr((string)get_post_meta($post_id,'_rr_from',true),0,5);
                $t = substr((string)get_post_meta($post_id,'_rr_to',true),0,5);
                echo $d ? esc_html("$d  $f → $t") : '—';
                break;
            case 'guests':
                echo esc_html((int)get_post_meta($post_id,'_rr_guests',true) ?: 0);
                break;
            case 'price':
                $p = (float)get_post_meta($post_id,'_rr_price',true);
                echo function_exists('wc_price') ? wc_price($p) : esc_html(number_format($p,2));
                break;
            case 'status':
                echo esc_html((string)get_post_meta($post_id,'_rr_status',true) ?: 'pending');
                break;
            case 'order':
                $oid = (int)get_post_meta($post_id,'_rr_order_id',true);
                if ($oid && function_exists('wc_get_order')) {
                    $o = wc_get_order($oid);
                    $st = $o ? $o->get_status() : '';
                    echo $o ? ('#'.esc_html($oid).' ('.esc_html($st).')') : '—';
                } else echo '—';
                break;
        }
    }
    public function cols_sortable($cols){
        $cols['when']   = 'when';
        $cols['status'] = 'status';
        $cols['order']  = 'order';
        return $cols;
    }

    // ------- meta box (details + actions) -------
    public function add_meta(){
        add_meta_box('rr_booking_actions', __('Booking Details & Actions','risereserve'),
            [$this,'render_meta'], 'rr_booking', 'normal', 'high');
    }

    public function render_meta($post){
        $hall_id  = (int)get_post_meta($post->ID,'_rr_hall_id',true);
        $date     = (string)get_post_meta($post->ID,'_rr_date',true);
        $from     = (string)get_post_meta($post->ID,'_rr_from',true);
        $to       = (string)get_post_meta($post->ID,'_rr_to',true);
        $dur      = (int)get_post_meta($post->ID,'_rr_duration',true);
        $guests   = (int)get_post_meta($post->ID,'_rr_guests',true);
        $price    = (float)get_post_meta($post->ID,'_rr_price',true);
        $status   = (string)get_post_meta($post->ID,'_rr_status',true);
        $hold     = (string)get_post_meta($post->ID,'_rr_hold_until',true);
        $order_id = (int)get_post_meta($post->ID,'_rr_order_id',true);

        $order_status = '—';
        if ($order_id && function_exists('wc_get_order')) {
            $o = wc_get_order($order_id);
            if ($o) $order_status = $o->get_status();
        }

        wp_nonce_field('rr_booking_actions_'.$post->ID, 'rr_booking_actions_n');

        echo '<table class="widefat striped"><tbody>';
        echo '<tr><th>'.esc_html__('Hall','risereserve').'</th><td>#'.esc_html($hall_id).' — '.esc_html(get_the_title($hall_id)).'</td></tr>';
        echo '<tr><th>'.esc_html__('Date & time','risereserve').'</th><td>'.esc_html($date.' '.$from.'→'.$to).' ('.esc_html($dur).' min)</td></tr>';
        echo '<tr><th>'.esc_html__('Guests','risereserve').'</th><td>'.esc_html($guests).'</td></tr>';
        echo '<tr><th>'.esc_html__('Price','risereserve').'</th><td>'.esc_html( function_exists('wc_price')? wc_price($price): $price ).'</td></tr>';
        echo '<tr><th>'.esc_html__('Booking status','risereserve').'</th><td>'.esc_html($status).'</td></tr>';
        echo '<tr><th>'.esc_html__('Hold until','risereserve').'</th><td>'.esc_html($hold ?: '—').'</td></tr>';
        echo '<tr><th>'.esc_html__('Order','risereserve').'</th><td>'.($order_id ? ('#'.esc_html($order_id).' ('.esc_html($order_status).')') : '—').'</td></tr>';
        echo '</tbody></table>';

        echo '<p style="margin-top:10px">';
        if ($order_id) {
            $cancel = wp_nonce_url( admin_url('admin-post.php?action=rr_booking_cancel&post_id='.$post->ID), 'rr_booking_actions_'.$post->ID, '_wpnonce' );
            $refund = wp_nonce_url( admin_url('admin-post.php?action=rr_booking_refund&post_id='.$post->ID), 'rr_booking_actions_'.$post->ID, '_wpnonce' );
            echo '<a class="button button-secondary" href="'.esc_url($cancel).'" onclick="return confirm(\'Cancel this booking and order?\');">'.esc_html__('Cancel booking','risereserve').'</a> ';
            echo '<a class="button button-secondary" href="'.esc_url($refund).'" onclick="return confirm(\'Refund order?\');">'.esc_html__('Refund','risereserve').'</a>';
        } else {
            echo '<em>'.esc_html__('No linked Woo order yet. This may still be a pending hold.','risereserve').'</em>';
        }
        echo '</p>';
    }

    // ------- actions -------
    public function handle_cancel(){
        $post_id = (int)($_GET['post_id'] ?? 0);
        if (!$post_id) wp_die('Missing booking');
        check_admin_referer('rr_booking_actions_'.$post_id, '_wpnonce');
        if (!current_user_can('edit_post', $post_id)) wp_die('No permission');

        $order_id = (int)get_post_meta($post_id,'_rr_order_id',true);
        if ($order_id && function_exists('wc_get_order')) {
            $o = wc_get_order($order_id);
            if ($o) $o->update_status('cancelled', 'Cancelled from Booking CPT.');
        }
        $this->delete_rows_for_order($order_id);
        update_post_meta($post_id,'_rr_status','cancelled');

        wp_safe_redirect( get_edit_post_link($post_id,'') ); exit;
    }

    public function handle_refund(){
        $post_id = (int)($_GET['post_id'] ?? 0);
        if (!$post_id) wp_die('Missing booking');
        check_admin_referer('rr_booking_actions_'.$post_id, '_wpnonce');
        if (!current_user_can('edit_post', $post_id)) wp_die('No permission');

        $order_id = (int)get_post_meta($post_id,'_rr_order_id',true);
        if ($order_id && function_exists('wc_get_order')) {
            $o = wc_get_order($order_id);
            if ($o) {
                $remain = $o->get_remaining_refund_amount();
                if ($remain > 0.0) {
                    wc_create_refund(['amount'=>$remain,'reason'=>'Refund from Booking CPT','order_id'=>$order_id]);
                    $o->update_status('refunded','Refunded from Booking CPT.');
                } else {
                    $o->update_status('cancelled','Cancel from Booking CPT (no refundable amount).');
                }
            }
        }
        $this->delete_rows_for_order($order_id);
        update_post_meta($post_id,'_rr_status','refunded');

        wp_safe_redirect( get_edit_post_link($post_id,'') ); exit;
    }

    private function delete_rows_for_order($order_id){
        if (!$order_id) return;
        $order = wc_get_order($order_id); if (!$order) return;

        global $wpdb;
        foreach ([$wpdb->prefix.'rr_bookings', $wpdb->prefix.'riseres_bookings', $wpdb->prefix.'rise_reserve_bookings'] as $cand) {
            $has = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $cand));
            if ($has) { $table = $cand; break; }
        }
        if (empty($table)) return;

        $cols = $wpdb->get_results("SHOW COLUMNS FROM {$table}", ARRAY_A);
        $names = $cols ? array_map(fn($c)=>$c['Field'], $cols) : [];
        $hasRow  = in_array('id', $names, true);
        $hasOrd  = in_array('order_id', $names, true);
        $hasItem = in_array('order_item_id', $names, true);

        foreach ($order->get_items() as $item_id=>$item) {
            $row_id = (int)$item->get_meta('_rr_table_row_id', true);
            if ($row_id && $hasRow) $wpdb->delete($table, ['id'=>$row_id], ['%d']);
            elseif ($hasOrd && $hasItem) $wpdb->delete($table, ['order_id'=>(int)$order_id, 'order_item_id'=>(int)$item_id], ['%d','%d']);
        }
    }
}