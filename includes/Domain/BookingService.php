<?php
/**
 * File: includes/Domain/BookingService.php
 * Namespace: RiseReserve\Domain
 *
 * Responsibilities:
 *  - Persist CPT rr_booking -> custom DB tables (wp_riseres_bookings / wp_riseres_booking_items)
 *  - Map WP hall post ID -> table hall ID automatically
 *  - Compute duration from from_time/to_time when _rr_duration is missing/wrong
 *  - Fill informative fields (customer_name/email/phone/start_datetime/end_datetime/woo_order_id/paid_at)
 *  - Provide simple overlap guard
 *  - Provide cancel helper by order_id
 */

namespace RiseReserve\Domain;

if (!defined('ABSPATH')) exit;

class BookingService
{
    /* ============================
     * Public API
     * ============================ */

    /**
     * Persist a single CPT rr_booking into custom tables.
     * Returns DB booking ID (int) on success, or false.
     */
    public function persist_from_cpt_to_tables(int $booking_post_id, int $order_id) {
        global $wpdb;

        $booking_post_id = (int)$booking_post_id;
        $order_id        = (int)$order_id;
        if ($booking_post_id <= 0 || $order_id <= 0) return false;

        // --- 1) Read CPT meta (created earlier by your booking flow) ---
        $hall_meta = (int) get_post_meta($booking_post_id, '_rr_hall_id', true); // may be WP post ID or table ID
        $date      = (string) get_post_meta($booking_post_id, '_rr_date', true);  // YYYY-MM-DD
        $from      = (string) get_post_meta($booking_post_id, '_rr_from', true);  // HH:MM
        $to        = (string) get_post_meta($booking_post_id, '_rr_to',   true);  // HH:MM
        $dur_meta  = (int)    get_post_meta($booking_post_id, '_rr_duration', true);
        $price     = (float)  get_post_meta($booking_post_id, '_rr_price',    true);
        $guests    = (int)    get_post_meta($booking_post_id, '_rr_guests',   true);

        // --- 2) Resolve hall_id: must be the PK from wp_riseres_halls ---
        $tblH    = $wpdb->prefix . 'riseres_halls';
        $hall_id = 0;

        // 2.1 Assume meta is already the table ID
        if ($hall_meta > 0) {
            $exists = (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $tblH WHERE id = %d", $hall_meta));
            if ($exists > 0) $hall_id = $hall_meta;
        }
        // 2.2 If not, assume it's WP hall post ID -> read its _rr_table_hall_id
        if ($hall_id === 0 && $hall_meta > 0) {
            $maybe_table_id = (int) get_post_meta($hall_meta, '_rr_table_hall_id', true);
            if ($maybe_table_id > 0) {
                $exists = (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $tblH WHERE id = %d", $maybe_table_id));
                if ($exists > 0) $hall_id = $maybe_table_id;
            }
        }

        // Basic validation
        if ($hall_id <= 0 || !$date || !$from || !$to) {
            if (function_exists('rr_log')) rr_log("[RR] persist: invalid data hall_id=$hall_id date=$date from=$from to=$to (booking_post_id=$booking_post_id)");
            return false;
        }

        // --- 3) Normalize and compute duration ---
        $from = substr($from, 0, 5);
        $to   = substr($to,   0, 5);
        $duration = max(0, $this->calc_minutes($from, $to));

        // --- 4) Overlap guard (same hall/date, crossing time ranges) ---
        if ($this->has_overlap($hall_id, $date, $from, $to)) {
            if (function_exists('rr_log')) rr_log("[RR] persist: overlap guard (hall_id=$hall_id, $date $from-$to)");
            return false;
        }

        // --- 5) Customer & payment info from Woo order (optional) ---
        $customer_name = null; $email = null; $phone = null; $payment_method = null;
        if (function_exists('wc_get_order')) {
            $order = wc_get_order($order_id);
            if ($order) {
                $customer_name = trim(($order->get_billing_first_name() ?: '') . ' ' . ($order->get_billing_last_name() ?: '')) ?: null;
                $email         = $order->get_billing_email() ?: null;
                $phone         = $order->get_billing_phone() ?: null;
                $payment_method= $order->get_payment_method() ?: null;
            }
        }

        // --- 6) Insert into wp_riseres_bookings (only known-good columns present in your DB) ---
        $tblB = $this->tbl_bookings();
        $now  = current_time('mysql');
        $start_dt = $date . ' ' . $from . ':00';
        $end_dt   = $date . ' ' . $to   . ':00';

        $dataB = [
            'hall_id'        => $hall_id,
            'date'           => $date,
            'from_time'      => $from,
            'to_time'        => $to,
            'order_id'       => $order_id,
            'status'         => 'confirmed',
            'duration'       => $duration,
            'total'          => $price,
            'paid_at'        => $now,

            // informative/compat fields (your table shows them existing)
            'customer_name'  => $customer_name,
            'email'          => $email,
            'phone'          => $phone,
            'guests'         => $guests,
            'start_datetime' => $start_dt,
            'end_datetime'   => $end_dt,
            'payment_method' => $payment_method,
            'woo_order_id'   => $order_id,
            'total_amount'   => $price,
            'paid_amount'    => $price,

            // created_at/updated_at in your table are auto-filled by DEFAULT/CURRENT_TIMESTAMP
        ];

        if (function_exists('rr_log')) rr_log('[RR] persist dataB: ' . json_encode($dataB));

        $ok = $wpdb->insert($tblB, $dataB);
        if (!$ok) {
            if (function_exists('rr_log')) rr_log('[RR] Insert bookings failed: ' . $wpdb->last_error);
            return false;
        }
        $db_booking_id = (int)$wpdb->insert_id;

        // --- 7) Insert one booking_item line (title + price) ---
        $tblI = $this->tbl_items();
        $title = sprintf('Hall #%d — %s %s→%s', $hall_id, $date, $from, $to);
        $wpdb->insert($tblI, [
            'booking_id' => $db_booking_id,
            'title'      => $title,
            'price'      => $price,
        ]);
        if (!$wpdb->insert_id && function_exists('rr_log')) {
            rr_log('[RR] Insert booking_items failed: ' . $wpdb->last_error);
        }

        // --- 8) Trace back to CPT for convenience ---
        update_post_meta($booking_post_id, '_rr_status', 'confirmed');
        update_post_meta($booking_post_id, '_rr_wc_order', $order_id);
        update_post_meta($booking_post_id, '_rr_db_booking_id', $db_booking_id);

        if (function_exists('rr_log')) rr_log("[RR] persist OK: db_booking_id=$db_booking_id");
        return $db_booking_id;
    }

    /**
     * Mark all bookings for given Woo order as cancelled.
     */
    public function mark_cancelled_by_order(int $order_id): void {
        global $wpdb;
        $order_id = (int)$order_id;
        if ($order_id <= 0) return;

        $tbl = $this->tbl_bookings();
        $wpdb->update($tbl, [
            'status'     => 'cancelled',
            'updated_at' => current_time('mysql'),
        ], [
            'order_id' => $order_id,
        ], ['%s','%s'], ['%d']);
    }

    /* ============================
     * Helpers
     * ============================ */

    /** Full table name for bookings */
    private function tbl_bookings(): string {
        global $wpdb;
        return $wpdb->prefix . 'riseres_bookings';
    }

    /** Full table name for booking items */
    private function tbl_items(): string {
        global $wpdb;
        return $wpdb->prefix . 'riseres_booking_items';
    }

    /**
     * Overlap detection on normalized fields (date/from_time/to_time).
     * Not (A ends <= B starts OR A starts >= B ends).
     */
private function has_overlap(int $hall_id, string $date, string $from, string $to): bool {
    global $wpdb;
    $tbl  = $this->tbl_bookings();
    $from = substr($from, 0, 5);
    $to   = substr($to,   0, 5);
    $gap  = (int) get_option('risereserve_cleaning_minutes', 10);
    $step = (int) get_option('risereserve_slot_step_minutes', 30);

    // продлеваем конец на клининг и округляем вверх до шага
    [$h,$m] = explode(':', $to);
    $mins   = (int)$h*60 + (int)$m + $gap;
    if ($step > 0) {
        $mins = (int) (ceil($mins / $step) * $step);
    }
    $to_gap = sprintf('%02d:%02d', floor($mins/60), $mins%60);

    $sql = "
        SELECT COUNT(*) FROM {$tbl}
        WHERE hall_id = %d
          AND `date` = %s
          AND status IN ('confirmed','hold')
          AND NOT (to_time <= %s OR from_time >= %s)
    ";
    $cnt = (int)$wpdb->get_var($wpdb->prepare($sql, $hall_id, $date, $from, $to_gap));
    return $cnt > 0;
}




    /**
     * Compute minutes between HH:MM times. Returns 0 on parse error or negative.
     */
    private function calc_minutes(string $from, string $to): int {
        $from = substr($from, 0, 5);
        $to   = substr($to,   0, 5);

        $f = \DateTime::createFromFormat('H:i', $from);
        $t = \DateTime::createFromFormat('H:i', $to);
        if (!$f || !$t) return 0;

        $diff = $t->getTimestamp() - $f->getTimestamp();
        return $diff > 0 ? (int) round($diff / 60) : 0;
    }
}