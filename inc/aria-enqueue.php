<?php
if (!defined('ABSPATH')) exit;

/**
 * Kora voice relay URL. A relay token only works on the relay that issued it, so
 * the URL the gateway sent with the token (last Kora publish) wins; a
 * KREPLING_ARIA_RELAY_URL constant in wp-config is only a fallback for older
 * settings, then production.
 */
function krepling_aria_relay_url($settings = null) {
    $settings = is_array($settings) ? $settings : get_option('woocommerce_krepling_settings', []);
    if (!empty($settings['aria_relay_url_v2'])) {
        return (string) $settings['aria_relay_url_v2'];
    }
    if (defined('KREPLING_ARIA_RELAY_URL') && KREPLING_ARIA_RELAY_URL) {
        return (string) KREPLING_ARIA_RELAY_URL;
    }
    return 'wss://voice.krepling.com';
}

function krepling_enqueue_aria_widget() {
    $settings = get_option('woocommerce_krepling_settings', []);
    if (($settings['aria_enabled'] ?? 'no') !== 'yes') return;

    $scope_setting = $settings['aria_scope'] ?? 'checkout';
    // The portal's Kora screen saves 'store' (Every page), 'shopping' (Cart & checkout)
    // or 'checkout' (Checkout only). 'cart' is the older name for 'shopping'.
    $on_page = match ($scope_setting) {
        'store'              => true,
        'shopping', 'cart'   => (function_exists('is_cart') && is_cart()) || (function_exists('is_checkout') && is_checkout()),
        default              => function_exists('is_checkout') && is_checkout(),
    };
    if (!$on_page) return;
    $token = $settings['aria_token'] ?? '';
    if (!$token) return;

    $version   = $settings['aria_version'] ?? 'v1';
    $js_file   = match($version) {
        'v2'       => 'aria-v2.js',
        'v2-shop2' => 'aria-v2-shop2.js',
        default    => 'aria.js',
    };
    $relay_url = in_array($version, ['v2', 'v2-shop2'], true)
        ? krepling_aria_relay_url($settings)
        : ($settings['aria_relay_url'] ?? krepling_aria_relay_url($settings));

    wp_enqueue_script(
        'krepling-aria',
        KREPLING_PLUGIN_URL . 'assets/js/' . $js_file,
        [],
        KREPLING_PLUGIN_VERSION,
        true
    );
    wp_enqueue_style(
        'krepling-aria-style',
        KREPLING_PLUGIN_URL . 'assets/css/aria.css',
        [],
        KREPLING_PLUGIN_VERSION
    );
    wp_localize_script('krepling-aria', 'kreplingAria', [
        'relayUrl'        => esc_url_raw($relay_url, ['wss', 'ws', 'https', 'http']),
        'token'           => esc_attr($token),
        'catalogEndpoint' => rest_url('krepling-aria/v1/catalog'),
        'cartEndpoint'    => rest_url('wc/store/v1/cart/add-item'),
        'nonce'           => wp_create_nonce('wc_store_api'),
        'storeName'       => esc_js(wp_strip_all_tags(get_bloginfo('name'))),
        'storeUrl'        => home_url(),
        'accentColor'     => sanitize_hex_color($settings['plugin-btn-color'] ?? '') ?: '',
        'greeting'        => sanitize_text_field((string) ($settings['aria_greeting'] ?? '')),
        'disableAutoOpen' => function_exists('is_checkout') && is_checkout(),
        // Which pages Kora is on: the relay stops her sending the shopper to a page without her.
        'scope'           => match ($scope_setting) {
            'store'            => 'store',
            'shopping', 'cart' => 'shopping',
            default            => 'checkout',
        },
    ]);
}
add_action('wp_enqueue_scripts', 'krepling_enqueue_aria_widget', 20);
