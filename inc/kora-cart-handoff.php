<?php
if (!defined('ABSPATH')) exit;

/**
 * Kora checkout hand-off. Kora never takes card details: its checkout link/QR goes to
 * `<relay>/pay/<uuid>`, which redirects here as `/?krepling_kora_cart=<uuid>`. We fetch that cart
 * server to server from the relay (proving we're the store with our relay token), rebuild it in
 * WooCommerce with WooCommerce's own products and prices, and open the normal Krepling checkout.
 * Works on another device too (a scanned QR), since the cart comes from the relay, not a session.
 */

function krepling_kora_cart_relay_https_base($settings) {
    $relay = function_exists('krepling_aria_relay_url') ? krepling_aria_relay_url($settings) : '';
    $relay = preg_replace('#^wss://#i', 'https://', (string) $relay);
    $relay = preg_replace('#^ws://#i', 'http://', $relay);
    return untrailingslashit($relay);
}

function krepling_kora_cart_fail($message) {
    if (function_exists('wc_add_notice')) {
        wc_add_notice($message, 'error');
    }
    wp_safe_redirect(function_exists('wc_get_cart_url') ? wc_get_cart_url() : home_url('/'));
    exit;
}

function krepling_kora_cart_handoff() {
    if (empty($_GET['krepling_kora_cart']) || is_admin() || wp_doing_ajax()) return;
    $uuid = sanitize_text_field(wp_unslash($_GET['krepling_kora_cart']));
    if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid)) return;
    if (!function_exists('WC') || !WC()->cart) return;

    nocache_headers();
    // Start a WooCommerce session for a first-time visitor (e.g. a phone that scanned the QR),
    // so the cart and any notice survive the redirect.
    if (WC()->session && !WC()->session->has_session()) {
        WC()->session->set_customer_session_cookie(true);
    }
    $settings = get_option('woocommerce_krepling_settings', []);
    $token    = (string) ($settings['aria_token'] ?? '');
    $relay    = krepling_kora_cart_relay_https_base($settings);
    if ($token === '' || $relay === '') {
        krepling_kora_cart_fail(__("Kora's checkout link couldn't be opened on this store. Please add the items to your cart and check out.", 'krepling'));
    }

    $response = wp_remote_get(
        $relay . '/api/kora-cart/' . rawurlencode($uuid) . '?token=' . rawurlencode($token),
        ['timeout' => 10]
    );
    $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
    $body = $code === 200 ? json_decode((string) wp_remote_retrieve_body($response), true) : null;
    if (!is_array($body) || empty($body['items']) || !is_array($body['items'])) {
        $message = $code === 410
            ? __('This checkout link has expired or was already used. Ask Kora for a new one, or check out from your cart.', 'krepling')
            : __("Kora's checkout link couldn't be opened. Please add the items to your cart and check out.", 'krepling');
        krepling_kora_cart_fail($message);
    }

    WC()->cart->empty_cart();
    $skipped = 0;
    foreach ($body['items'] as $item) {
        $product_id   = absint($item['product_id'] ?? 0);
        $variation_id = absint($item['variation_id'] ?? 0);
        $quantity     = max(1, min(99, absint($item['quantity'] ?? 1)));
        $product      = $product_id ? wc_get_product($variation_id ?: $product_id) : null;
        if (!$product || !$product->is_purchasable() || !$product->is_in_stock()) {
            $skipped++;
            continue;
        }
        // Kora's catalog lists each variation as its own product: add it under its parent.
        $attributes = [];
        if ($product->is_type('variation')) {
            $variation_id = $product->get_id();
            $product_id   = $product->get_parent_id();
            $attributes   = $product->get_variation_attributes();
        }
        if (!WC()->cart->add_to_cart($product_id, $quantity, $variation_id, $attributes)) {
            $skipped++;
        }
    }
    // WooCommerce prices the cart; nothing from the relay sets a price.
    if (WC()->cart->is_empty()) {
        krepling_kora_cart_fail(__("The items Kora added aren't available any more. Please choose them again from the store.", 'krepling'));
    }
    if ($skipped > 0) {
        wc_add_notice(__('Some items from your Kora cart are no longer available and were left out.', 'krepling'), 'notice');
    }
    wp_safe_redirect(wc_get_checkout_url());
    exit;
}
add_action('template_redirect', 'krepling_kora_cart_handoff', 5);
