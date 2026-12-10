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

// The v2 widget's parts (assets/js/aria-v2/), in the order they're printed; the boot (aria-v2.js) comes after them.
// Its own list (KreplingKora.PARTS) and the widget tests' loader read the same names (boot-guard.test.mjs).
const KREPLING_ARIA_V2_PARTS = ['core', 'panel', 'chat', 'products', 'checkout', 'cart', 'navigate', 'audio', 'session'];
// The v2 widget's styles (assets/css/), by handle, in order; the first keeps the 'krepling-aria-style' handle.
const KREPLING_ARIA_V2_STYLES = [
    'krepling-aria-style'  => 'kora-panel.css',
    'krepling-aria-states' => 'kora-panel-states.css',
    'krepling-aria-pay'    => 'kora-panel-pay.css',
];

function krepling_enqueue_aria_widget() {
    $settings = get_option('woocommerce_krepling_settings', []);
    if (($settings['aria_enabled'] ?? 'no') !== 'yes') return;

    $scope_setting = $settings['aria_scope'] ?? 'checkout';
    if (!krepling_aria_scope_includes_page($scope_setting)) return;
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
        $version === 'v2' ? krepling_aria_enqueue_register_v2_parts() : [],
        KREPLING_PLUGIN_VERSION,
        true
    );
    krepling_aria_enqueue_styles($version);
    wp_localize_script('krepling-aria', 'kreplingAria', krepling_aria_enqueue_config($settings, $token, $relay_url));
}
add_action('wp_enqueue_scripts', 'krepling_enqueue_aria_widget', 20);

/**
 * Is this page one the merchant put Kora on? The portal's Kora screen saves 'store' (Every page),
 * 'shopping' (Cart & checkout) or 'checkout' (Checkout only). 'cart' is the older name for 'shopping'.
 */
function krepling_aria_scope_includes_page($scope_setting) {
    return match ($scope_setting) {
        'store'              => true,
        'shopping', 'cart'   => (function_exists('is_cart') && is_cart()) || (function_exists('is_checkout') && is_checkout()),
        default              => function_exists('is_checkout') && is_checkout(),
    };
}

/** The scope setting as the relay knows it (kreplingAria.scope). */
function krepling_aria_scope($scope_setting) {
    return match ($scope_setting) {
        'store'            => 'store',
        'shopping', 'cart' => 'shopping',
        default            => 'checkout',
    };
}

/**
 * The widget's styles. The v2 widget has the December 2026 design in its own files (KREPLING_ARIA_V2_STYLES), each
 * after the one before; the v1 and v2-shop2 widgets keep aria.css. The first file keeps the 'krepling-aria-style'
 * handle either way.
 */
function krepling_aria_enqueue_styles($version) {
    if ($version !== 'v2') {
        wp_enqueue_style('krepling-aria-style', KREPLING_PLUGIN_URL . 'assets/css/aria.css', [], KREPLING_PLUGIN_VERSION);
        return;
    }
    $previous = [];
    foreach (KREPLING_ARIA_V2_STYLES as $handle => $file) {
        wp_enqueue_style($handle, KREPLING_PLUGIN_URL . 'assets/css/' . $file, $previous, KREPLING_PLUGIN_VERSION);
        $previous = [$handle];
    }
}

/**
 * The v2 widget is split into classic scripts (assets/js/aria-v2/*.js) that share one object,
 * window.KreplingKora. They are registered here as a chain — each part depends on the one before —
 * and 'krepling-aria' (assets/js/aria-v2.js, the boot) depends on the last, so WordPress prints
 * them in order, then the kreplingAria config, then the boot. The parts only define functions, so
 * no widget code runs before the config is there. Returns the boot script's deps.
 */
function krepling_aria_enqueue_register_v2_parts() {
    $previous = [];
    foreach (KREPLING_ARIA_V2_PARTS as $part) {
        $handle = 'krepling-aria-v2-' . $part;
        wp_register_script(
            $handle,
            KREPLING_PLUGIN_URL . 'assets/js/aria-v2/' . $part . '.js',
            $previous,
            KREPLING_PLUGIN_VERSION,
            true
        );
        $previous = [$handle];
    }
    return $previous;
}

/** The kreplingAria object the widget reads (wp_localize_script). */
function krepling_aria_enqueue_config($settings, $token, $relay_url) {
    return [
        'relayUrl'        => esc_url_raw($relay_url, ['wss', 'ws', 'https', 'http']),
        'token'           => esc_attr($token),
        'catalogEndpoint' => rest_url('krepling-aria/v1/catalog'),
        'cartEndpoint'    => rest_url('wc/store/v1/cart/add-item'),
        'nonce'           => wp_create_nonce('wc_store_api'),
        'storeName'       => esc_js(wp_strip_all_tags(get_bloginfo('name'))),
        'accentColor'     => sanitize_hex_color($settings['plugin-btn-color'] ?? '') ?: '',
        'greeting'        => sanitize_text_field((string) ($settings['aria_greeting'] ?? '')),
        'disableAutoOpen' => function_exists('is_checkout') && is_checkout(),
    ] + krepling_aria_store_config($settings);
}

/** The store's part of the widget's config, the same on every page. */
function krepling_aria_store_config($settings) {
    return [
        'storeUrl'   => home_url(),
        // Which pages Kora is on: the relay stops her sending the shopper to a page without her.
        'scope'      => krepling_aria_scope($settings['aria_scope'] ?? 'checkout'),
        // Where "take me to my account" goes (navigate_to_page 'account', aria-v2/navigate.js).
        'accountUrl' => krepling_aria_account_url(),
    ];
}

/**
 * The shopper's saved addresses on the store's My account page, where Kora sends them to manage their
 * account details (the relay's prompt); '' when the store has no My account page.
 */
function krepling_aria_account_url() {
    if (!function_exists('wc_get_page_id') || wc_get_page_id('myaccount') <= 0) return '';
    return esc_url_raw(wc_get_endpoint_url('edit-address', '', wc_get_page_permalink('myaccount')));
}
