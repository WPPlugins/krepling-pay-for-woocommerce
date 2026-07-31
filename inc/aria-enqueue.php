<?php
if (!defined('ABSPATH')) exit;

function krepling_enqueue_aria_widget() {
    // Only load the voice widget on checkout and cart pages. Loading it
    // globally causes unnecessary asset weight and extends Kora's reach to
    // pages where it has no business intercepting user interactions.
    $scope = function_exists('is_checkout') && function_exists('is_cart')
        ? (is_checkout() || is_cart())
        : false;
    if (!$scope) return;

    $settings = get_option('woocommerce_krepling_settings', []);
    if (($settings['aria_enabled'] ?? 'no') !== 'yes') return;
    $token = $settings['aria_token'] ?? '';
    if (!$token) return;

    $version   = $settings['aria_version'] ?? 'v1';
    $js_file   = match($version) {
        'v2'       => 'aria-v2.js',
        'v2-shop2' => 'aria-v2-shop2.js',
        default    => 'aria.js',
    };
    $relay_url = (in_array($version, ['v2', 'v2-shop2']) && !empty($settings['aria_relay_url_v2']))
        ? $settings['aria_relay_url_v2']
        : ($settings['aria_relay_url'] ?? 'wss://voice.staging.krepling.com');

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
    ]);
}
add_action('wp_enqueue_scripts', 'krepling_enqueue_aria_widget', 20);
