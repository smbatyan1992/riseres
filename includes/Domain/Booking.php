<?php
namespace RiseReserve\Domain;

if (!defined('ABSPATH')) exit;

class Booking {
    // hold time for pending bookings before payment (minutes)
    const HOLD_MINUTES = 15;

    public function create_pending(array $data): array {
        $date   = sanitize_text_field($data['date']   ?? '');
        $from   = sanitize_text_field($data['from']   ?? '');
        $to     = sanitize_text_field($data['to']     ?? '');
        $hallId = (int)($data['hall_id'] ?? 0);
        $guests = max(1,(int)($data['guests'] ?? 1));
        $durMin = max(30,(int)($data['duration'] ?? 60));
        $price  = (float)($data['price'] ?? 0);

        if (!preg_match('~^\d{4}-\d{2}-\d{2}$~',$date) || !$hallId || !$from || !$to) {
            return ['error'=>'Bad payload'];
        }

        // Optional: detect conflicts here (existing confirmed bookings overlap)
        // v1: skip or just allow; we’ll add collision checks later.

        $post_id = wp_insert_post([
            'post_type'   => 'rr_booking',
            'post_status' => 'publish',
            'post_title'  => sprintf('Hall #%d — %s %s→%s', $hallId, $date, $from, $to),
        ], true);

        if (is_wp_error($post_id)) {
            return ['error'=>$post_id->get_error_message()];
        }

        $hold_until = time() + self::HOLD_MINUTES*60;

        update_post_meta($post_id,'_rr_status',    'pending');
        update_post_meta($post_id,'_rr_hall_id',   $hallId);
        update_post_meta($post_id,'_rr_date',      $date);
        update_post_meta($post_id,'_rr_from',      $from);
        update_post_meta($post_id,'_rr_to',        $to);
        update_post_meta($post_id,'_rr_guests',    $guests);
        update_post_meta($post_id,'_rr_duration',  $durMin);
        update_post_meta($post_id,'_rr_price',     $price);
        update_post_meta($post_id,'_rr_hold_until',$hold_until);

        return [
            'booking_id' => $post_id,
            'hold_until' => $hold_until,
            'price'      => $price,
        ];
    }

    public function mark_confirmed(int $booking_id, int $order_id): void {
        update_post_meta($booking_id,'_rr_wc_order', $order_id);
        update_post_meta($booking_id,'_rr_status',   'confirmed');
    }
}