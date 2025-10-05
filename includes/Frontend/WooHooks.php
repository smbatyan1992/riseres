<?php
// Release a pending rr_booking hold immediately
if (!function_exists('rr_release_hold')) {
    function rr_release_hold($booking_id) {
        $booking_id = (int)$booking_id;
        if ($booking_id <= 0) return;
        update_post_meta($booking_id, '_rr_status', 'void');
        // push expiration to the past so overlay never picks it up
        update_post_meta($booking_id, '_rr_hold_until', gmdate('Y-m-d H:i:s', time() - 60));
        // Optional: delete instead of void
        // wp_trash_post($booking_id);
    }
}

// When a single item is removed from cart, release the hold
add_action('woocommerce_cart_item_removed', function($cart_item_key, $cart){
    $removed = $cart->removed_cart_contents[ $cart_item_key ] ?? null;
    if (!$removed) return;
    $bid = isset($removed['_rr_booking_id']) ? (int)$removed['_rr_booking_id'] : 0;
    if ($bid) rr_release_hold($bid);

    // Also forget it from the session list
    if ($bid && function_exists('WC') && WC()->session) {
        $ids = (array) WC()->session->get('rr_hold_ids', []);
        $ids = array_diff($ids, [$bid]);
        WC()->session->set('rr_hold_ids', array_values($ids));
    }
}, 10, 2);

// When the whole cart is emptied, release any holds we tracked in the session
add_action('woocommerce_cart_emptied', function($cart){
    if (!function_exists('WC') || !WC()->session) return;
    $ids = (array) WC()->session->get('rr_hold_ids', []);
    foreach ($ids as $bid) rr_release_hold($bid);
    WC()->session->set('rr_hold_ids', []);
}, 10, 1);

?>