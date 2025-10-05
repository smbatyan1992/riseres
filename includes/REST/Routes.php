<?php
namespace RiseReserve\REST;

use WP_REST_Server;

if (!defined('ABSPATH')) exit;

class Routes {
    public function hooks(): void { add_action('rest_api_init', [$this, 'register']); }

    public function register(): void {
        register_rest_route('risereserve/v1', '/slots', [
            'methods'  => WP_REST_Server::READABLE,
            'callback' => [$this, 'get_slots'],
            'permission_callback' => '__return_true',
            'args' => [
                'date'     => ['required'=>true, 'type'=>'string'],
                'guests'   => ['required'=>false, 'type'=>'integer'],
                'duration' => ['required'=>true, 'type'=>'integer'],
                'step'     => ['required'=>false, 'type'=>'integer'],
                'debug'    => ['required'=>false, 'type'=>'boolean'],
            ],
        ]);

        register_rest_route('risereserve/v1', '/availability', [
            'methods'  => WP_REST_Server::READABLE,
            'callback' => [$this, 'get_availability_overlay'],
            'permission_callback' => '__return_true',
            'args' => [
                'hall_id' => ['required'=>true, 'type'=>'integer'],
                'date'    => ['required'=>true, 'type'=>'string'],
            ],
        ]);

        register_rest_route('risereserve/v1', '/cart/add', [
            'methods'  => WP_REST_Server::CREATABLE,
            'callback' => [$this, 'add_to_cart'],
            'permission_callback' => '__return_true',
        ]);
    }

    public function get_slots(\WP_REST_Request $req) {
        $date     = sanitize_text_field($req['date']);
        $guests   = max(1,(int)($req['guests'] ?? 1));
        $duration = (int)$req['duration'];
        $step     = (int)($req['step'] ?? 0);
        $debug    = (bool)$req['debug'];

        if ($duration <= 0) $duration = 60;
        if ($duration <= 12) $duration *= 60; // hours → minutes
        if ($step <= 0) $step = (int)get_option('risereserve_slot_step_minutes', 60);
        if ($step < 5) $step = 5;

        $avail = new \RiseReserve\Domain\Availability();
        $data  = $avail->for_date($date, $guests, $duration, $step, $debug);

        foreach ($data['halls'] as &$h) {
            $rate = (float)get_post_meta($h['hall_id'], '_rr_base_price', true); // hourly
            foreach ($h['slots'] as &$sl) {
                $price = $this->compute_price($h['hall_id'], $date, $sl['from'], $sl['to'], $rate);
                $sl['price'] = $price;
                $sl['price_html'] = function_exists('wc_price') ? wc_price($price) : number_format($price,2);
            }
        }

        return rest_ensure_response([
            'date'             => $date,
            'duration_minutes' => $duration,
            'step'             => $step,
            'halls'            => $data['halls'],
        ]);
    }

    public function get_availability_overlay(\WP_REST_Request $req) {
        $hall_id = (int)$req['hall_id'];
        $date    = sanitize_text_field($req['date']);

        $cleanOpt = (int)get_option('risereserve_cleaning_minutes', 0);

        $avail  = new \RiseReserve\Domain\Availability();
        $ranges = $avail->busy_ranges_api($hall_id, $date, $cleanOpt);

        return rest_ensure_response([
            'hall_id'       => $hall_id,
            'date'          => $date,
            'cleaning_gap'  => $cleanOpt,
            'booked_ranges' => array_map(fn($r) => ['from'=>$r[0],'to'=>$r[1]], $ranges),
        ]);
    }

    public function add_to_cart(\WP_REST_Request $req) {
        if (!function_exists('WC')) return new \WP_Error('no_woo', 'WooCommerce not active');
        if (function_exists('wc_load_cart')) wc_load_cart();

        $hall_id = (int)$req->get_param('hall_id');
        $date    = sanitize_text_field($req->get_param('date'));
        $from    = substr(sanitize_text_field($req->get_param('from')),0,5);
        $to      = substr(sanitize_text_field($req->get_param('to')),0,5);
        $guests  = max(1,(int)$req->get_param('guests'));

        // hidden booking product (create once)
        $product_id = (int)get_option('risereserve_wc_product_id', 0);
        if ($product_id <= 0) {
            $product_id = wc_get_product_id_by_sku('rr_booking') ?: 0;
            if (!$product_id) {
                $product_id = wp_insert_post(['post_title'=>'Reservation','post_status'=>'private','post_type'=>'product']);
                if ($product_id) {
                    update_post_meta($product_id,'_sku','rr_booking');
                    update_post_meta($product_id,'_virtual','yes');
                    update_post_meta($product_id,'_regular_price','0');
                    update_post_meta($product_id,'_price','0');
                    update_post_meta($product_id,'_sold_individually','yes');
                    update_option('risereserve_wc_product_id',$product_id);
                }
            }
        }
        if ($product_id <= 0) return new \WP_Error('no_product','Booking product missing');

        // price
        $rate  = (float)get_post_meta($hall_id,'_rr_base_price',true);
        $price = $this->compute_price($hall_id,$date,$from,$to,$rate);

        // Pending CPT hold
        $booking_id = wp_insert_post([
            'post_type'   => 'rr_booking',
            'post_status' => 'publish',
            'post_title'  => sprintf('Hall #%d — %s %s→%s', $hall_id, $date, $from, $to),
        ]);
        if ($booking_id) {
            update_post_meta($booking_id,'_rr_hall_id',$hall_id);
            update_post_meta($booking_id,'_rr_date',$date);
            update_post_meta($booking_id,'_rr_from',$from);
            update_post_meta($booking_id,'_rr_to',$to);
            update_post_meta($booking_id,'_rr_duration',$this->minutes_between($from,$to));
            update_post_meta($booking_id,'_rr_guests',$guests);
            update_post_meta($booking_id,'_rr_price',$price);
            update_post_meta($booking_id,'_rr_status','pending');

            $holdMin = (int)get_option('risereserve_hold_minutes', 15);
            $holdUntil = gmdate('Y-m-d H:i:s', time() + max(0,$holdMin)*60);
            update_post_meta($booking_id,'_rr_hold_until',$holdUntil);
        }

        $cart = \WC()->cart;
        if (!$cart) return new \WP_Error('no_cart','No Woo cart');

        $hall_title = get_the_title($hall_id);
        // Cart name like "Hall Iron 10.09.25 16:00 - 18:00"
        $prettyDate = date_i18n('d.m.y', strtotime($date));
        $displayName = sprintf('%s %s %s - %s', $hall_title, $prettyDate, $from, $to);

        $data = [
            '_rr_booking_id' => $booking_id,
            '_rr_title'      => $displayName,
            '_rr_price'      => $price,
            '_rr_hall_id'    => $hall_id,
            '_rr_date'       => $date,
            '_rr_from'       => $from,
            '_rr_to'         => $to,
            '_rr_guests'     => $guests,
        ];
        $key = $cart->add_to_cart($product_id, 1, 0, [], $data);
        if (!$key) return new \WP_Error('cart_fail','Could not add to cart');

        if (WC()->session) {
            $ids = (array) WC()->session->get('rr_hold_ids', []);
            $ids[] = (int)$booking_id;
            WC()->session->set('rr_hold_ids', array_values(array_unique(array_map('intval',$ids))));
        }

        return rest_ensure_response(['ok'=>true, 'redirect'=>wc_get_cart_url()]);
    }

    // ------- pricing helpers --------

    private function compute_price(int $hall_id, string $date, string $from, string $to, float $base_rate): float {
        $durationMin = $this->minutes_between($from,$to);
        $hours = $durationMin / 60.0;
        $rate  = max(0.0,(float)$base_rate);
        $price = $rate * $hours;

        $json = get_post_meta($hall_id,'_rr_day_prices',true);
        $map  = $json ? json_decode($json,true) : [];

        if (is_array($map) && isset($map[$date])) {
            $ov = $map[$date];

            // Combined object (day + rules)
            if (is_array($ov) && (isset($ov['price_type']) || isset($ov['rules']))) {
                if (isset($ov['price_type'])) {
                    $type=(string)$ov['price_type']; $am=(float)($ov['amount']??0);
                    if ($type==='fixed')   $price = max(0.0, $am * $hours);
                    if ($type==='percent') $price = max(0.0, $rate * (1.0 - ($am/100)) * $hours);
                }
                if (!empty($ov['rules']) && is_array($ov['rules'])) {
                    foreach ($ov['rules'] as $rule) {
                        $rf=substr((string)($rule['from']??''),0,5);
                        $rt=substr((string)($rule['to']??''),0,5);
                        $tp=(string)($rule['type']??''); $am=(float)($rule['amount']??0);
                        if ($this->overlaps($from,$to,$rf,$rt)) {
                            if ($tp==='fixed')   $price = max(0.0, $am * $hours);
                            if ($tp==='percent') $price = max(0.0, $rate * (1.0 - ($am/100)) * $hours);
                        }
                    }
                }
            }
            // Legacy: pure day object
            elseif (isset($ov['price_type'])) {
                $tp=(string)$ov['price_type']; $am=(float)($ov['amount']??0);
                if ($tp==='fixed')   $price = max(0.0, $am * $hours);
                if ($tp==='percent') $price = max(0.0, $rate * (1.0 - ($am/100)) * $hours);
            }
            // Legacy: pure rules array
            elseif (is_array($ov)) {
                foreach ($ov as $rule) {
                    $rf=substr((string)($rule['from']??''),0,5);
                    $rt=substr((string)($rule['to']??''),0,5);
                    $tp=(string)($rule['type']??''); $am=(float)($rule['amount']??0);
                    if ($this->overlaps($from,$to,$rf,$rt)) {
                        if ($tp==='fixed')   $price = max(0.0, $am * $hours);
                        if ($tp==='percent') $price = max(0.0, $rate * (1.0 - ($am/100)) * $hours);
                    }
                }
            }
        }
        return round($price,2);
    }

    private function minutes_between(string $from, string $to): int {
        $f=$this->t2n(substr($from,0,5)); $t=$this->t2n(substr($to,0,5));
        if ($f<0||$t<0) return 0; if ($t <= $f) $t += 1440; return $t-$f;
    }
    private function overlaps(string $aF,string $aT,string $bF,string $bT): bool {
        $af=$this->t2n($aF); $at=$this->t2n($aT); $bf=$this->t2n($bF); $bt=$this->t2n($bT);
        if ($af<0||$at<0||$bf<0||$bt<0) return false;
        if ($at <= $af) $at += 1440; if ($bt <= $bf) $bt += 1440;
        return max($af,$bf) < min($at,$bt)
            || max($af,$bf+1440) < min($at,$bt+1440)
            || max($af+1440,$bf) < min($at+1440,$bt);
    }
    private function t2n(string $t): int { $t=substr(trim($t),0,5); if(!preg_match('/^\d{2}:\d{2}$/',$t)) return -1; [$h,$m]=array_map('intval',explode(':',$t,2)); return ($h>=0&&$h<24&&$m>=0&&$m<60)?$h*60+$m:-1; }
}