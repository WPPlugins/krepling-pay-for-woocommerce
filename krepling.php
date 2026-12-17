<?php
/*
 * Plugin Name: Krepling Pay for WooCommerce
 * Plugin URI: https://krepling.com/
 * Description: Enable fast and secure transactions with Krepling's customer friendly checkout. Store payment information safely for card-not-present transactions.
 * Version: 1.3.13
 * Author: Krepling
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 6.5
 * Requires PHP: 8.0
 * Requires Plugins: woocommerce
 * WC requires at least: 6.0
 * WC tested up to: 8.2
 * Text Domain: krepling-pay-for-woocommerce
 * Domain Path: /languages
 *
 * @package WooCommerce
 */

defined('ABSPATH') || exit;

if (!defined('KREPLING_PLUGIN_VERSION')) {
    define('KREPLING_PLUGIN_VERSION', '1.3.13');
}

if (!defined('KREPLING_PLUGIN_FILE')) {
    define('KREPLING_PLUGIN_FILE', __FILE__);
}

if (!defined('KREPLING_PLUGIN_DIR')) {
    define('KREPLING_PLUGIN_DIR', plugin_dir_path(KREPLING_PLUGIN_FILE));
}

if (!defined('KREPLING_PLUGIN_URL')) {
    define('KREPLING_PLUGIN_URL', plugin_dir_url(KREPLING_PLUGIN_FILE));
}

require_once KREPLING_PLUGIN_DIR . 'inc/runtime-config.php';
require_once KREPLING_PLUGIN_DIR . 'inc/transport-errors.php';
require_once KREPLING_PLUGIN_DIR . 'inc/card-data-guard.php';

if (!function_exists('krepling_is_woocommerce_available')) {
    function krepling_is_woocommerce_available()
    {
        return class_exists('WooCommerce') ||
            class_exists('WC_Payment_Gateway') ||
            function_exists('WC') ||
            did_action('woocommerce_loaded');
    }
}

if (!function_exists('krepling_load_runtime_dependencies')) {
    function krepling_load_runtime_dependencies()
    {
        static $loaded = false;

        if ($loaded) {
            return;
        }

        $loaded = true;

        require_once KREPLING_PLUGIN_DIR . 'krepling-services-auth.php';
        require_once KREPLING_PLUGIN_DIR . 'fastapi-order-endpoint.php';
        require_once KREPLING_PLUGIN_DIR . 'krepling-session.php';
        require_once KREPLING_PLUGIN_DIR . 'inc/controller/helpers.php';
        require_once KREPLING_PLUGIN_DIR . 'inc/krepling-block-payment.php';
        require_once KREPLING_PLUGIN_DIR . 'inc/apple-pay.php';
        require_once KREPLING_PLUGIN_DIR . 'inc/krepling-subscriptions.php';
        require_once KREPLING_PLUGIN_DIR . 'inc/refunds.php';
        require_once KREPLING_PLUGIN_DIR . 'inc/portal-refund-sync.php';
        require_once KREPLING_PLUGIN_DIR . 'inc/account-payment-methods.php';
        require_once KREPLING_PLUGIN_DIR . 'inc/block-checkout/bootstrap.php';
        require_once KREPLING_PLUGIN_DIR . 'inc/class-krepling-gateway-bootstrap.php';
        require_once KREPLING_PLUGIN_DIR . 'inc/legacy-checkout/bootstrap.php';
        require_once KREPLING_PLUGIN_DIR . 'inc/drawer-checkout/bootstrap.php';
        require_once KREPLING_PLUGIN_DIR . 'inc/fullpage-checkout/bootstrap.php';
        require_once KREPLING_PLUGIN_DIR . 'inc/order-received/bootstrap.php';
        require_once KREPLING_PLUGIN_DIR . 'inc/checkout-studio/bootstrap.php';
        require_once KREPLING_PLUGIN_DIR . 'inc/aria.php';
        require_once KREPLING_PLUGIN_DIR . 'inc/aria-enqueue.php';
        require_once KREPLING_PLUGIN_DIR . 'inc/kora-cart-handoff.php';
        if (defined('KREPLING_DEMO_MODE') && filter_var(KREPLING_DEMO_MODE, FILTER_VALIDATE_BOOLEAN) === true) {
            require_once KREPLING_PLUGIN_DIR . 'inc/demo-bridge.php';
        }

        Krepling_Gateway_Bootstrap::register_hooks();
    }
}

if (!function_exists('krepling_woocommerce_missing_notice')) {
    function krepling_woocommerce_missing_notice()
    {
        if (!current_user_can('activate_plugins')) {
            return;
        }

        echo wp_kses_post(
            sprintf(
                '<div class="notice notice-error"><p>%s</p></div>',
                esc_html__(
                    'Krepling Pay for WooCommerce requires WooCommerce to be installed and active.',
                    'krepling-pay-for-woocommerce'
                )
            )
        );
    }
}

if (!function_exists('krepling_bootstrap_plugin')) {
    function krepling_bootstrap_plugin()
    {
        if (!krepling_is_woocommerce_available()) {
            if (is_admin()) {
                add_action('admin_notices', 'krepling_woocommerce_missing_notice');
            }

            return;
        }

        krepling_load_runtime_dependencies();
    }
}

add_action('plugins_loaded', 'krepling_bootstrap_plugin', 20);

function krepling_get_dynamic_css_vars()
{
    $config_data = get_option('woocommerce_krepling_settings', []);

    $button_color = !empty($config_data['plugin-btn-color']) ? sanitize_hex_color($config_data['plugin-btn-color']) : '#9117f2';
    $bg_color     = !empty($config_data['plugin-bg-color']) ? sanitize_hex_color($config_data['plugin-bg-color']) : '#ffffff';
    $text_color   = !empty($config_data['plugin-text-color']) ? sanitize_hex_color($config_data['plugin-text-color']) : '#000000';
    $input_color  = !empty($config_data['plugin-input-color']) ? sanitize_hex_color($config_data['plugin-input-color']) : '#ffffff';

    if (!$button_color) {
        $button_color = '#9117f2';
    }
    if (!$bg_color) {
        $bg_color = '#ffffff';
    }
    if (!$text_color) {
        $text_color = '#000000';
    }
    if (!$input_color) {
        $input_color = '#ffffff';
    }

    $border_color = $button_color . '7F';

    return ":root {\n" .
        "  --kp-button-color: {$button_color};\n" .
        "  --kp-background-color: {$bg_color};\n" .
        "  --kp-text-color: {$text_color};\n" .
        "  --kp-input-color: {$input_color};\n" .
        "  --kp-border-color: {$border_color};\n" .
        "}\n";
}

function krepling_is_only_payment_method_enabled()
{
    $settings = get_option('woocommerce_krepling_settings', []);

    return isset($settings['only_checkout_payment_method']) &&
        'yes' === $settings['only_checkout_payment_method'];
}

/**
 * Resolve the configured checkout display mode.
 *
 * Returns 'drawer' (default), 'full_page', or 'hosted'. Shared by the
 * server-side render decision and the frontend config so both agree.
 *
 * 'hosted' renders nothing in place — inc/legacy-checkout/hosted-checkout.php
 * redirects the shopper to KREPLING_HOSTED_CHECKOUT_DOMAIN instead, which
 * renders the same full-page checkout under a Krepling-owned domain.
 */
function krepling_get_checkout_display_mode()
{
    $settings = get_option('woocommerce_krepling_settings', []);
    $mode = isset($settings['checkout_display_mode'])
        ? sanitize_text_field((string) $settings['checkout_display_mode'])
        : 'full_page';

    // 'hosted' only works where KREPLING_HOSTED_CHECKOUT_DOMAIN is set. Without it there's
    // nowhere to redirect, and the store showed WooCommerce's form with the inline Krepling
    // form inside it (two checkouts, KRPL-494); give those stores the full page instead.
    if ($mode === 'hosted' && (!defined('KREPLING_HOSTED_CHECKOUT_DOMAIN') || KREPLING_HOSTED_CHECKOUT_DOMAIN === '')) {
        return 'full_page';
    }

    // New installs (no saved mode) get the full-page checkout; stores that saved
    // 'legacy' keep the inline layout.
    return in_array($mode, ['legacy', 'drawer', 'full_page', 'hosted'], true) ? $mode : 'full_page';
}

/**
 * Whether the Krepling-branded order confirmation (order-received) page is on.
 *
 * Opt-in (defaults off) so existing stores keep the standard WooCommerce
 * order-received page until the merchant explicitly enables it.
 */
function krepling_is_custom_order_received_enabled()
{
    $settings = get_option('woocommerce_krepling_settings', []);

    return isset($settings['order_received_page']) &&
        'yes' === $settings['order_received_page'];
}

/**
 * Destination for the order confirmation page's "Track your order" link.
 *
 * Placeholder for now (a real shopper-portal/order-tracking URL comes later).
 * Filterable so it can be overridden without a code change.
 */
function krepling_get_order_tracking_url()
{
    return (string) apply_filters('krepling_order_tracking_url', 'https://www.krepling.com/');
}

function krepling_is_express_checkout_enabled()
{
    $settings = get_option('woocommerce_krepling_settings', []);

    if (!array_key_exists('express_checkout_enabled', $settings)) {
        return true;
    }

    return isset($settings['express_checkout_enabled']) &&
        'yes' === $settings['express_checkout_enabled'];
}

function krepling_is_store_api_request()
{
    if (!defined('REST_REQUEST') || !REST_REQUEST) {
        return false;
    }

    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only request inspection used only to detect Store API traffic.
    $restRoute = isset($_REQUEST['rest_route'])
        ? sanitize_text_field(wp_unslash($_REQUEST['rest_route']))
        : '';
    // phpcs:enable WordPress.Security.NonceVerification.Recommended

    if ($restRoute !== '') {
        return strpos($restRoute, '/wc/store/') === 0;
    }

    $requestUri = isset($_SERVER['REQUEST_URI'])
        ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI']))
        : '';

    return strpos($requestUri, '/wc/store/') !== false;
}

function krepling_should_limit_checkout_gateways()
{
    $isCheckout = function_exists('is_checkout') && is_checkout();
    $isCheckoutPayPage = function_exists('is_checkout_pay_page') && is_checkout_pay_page();

    if ($isCheckout || $isCheckoutPayPage || wp_doing_ajax()) {
        return true;
    }

    return krepling_is_store_api_request();
}

if (!function_exists('krepling_checkout_debug_log')) {
    function krepling_checkout_debug_log($label, $data = null)
    {
        if (!function_exists('krepling_debug_enabled') || !krepling_debug_enabled()) {
            return;
        }

        $encoded = function_exists('krepling_debug_build_log_suffix')
            ? krepling_debug_build_log_suffix($data)
            : (is_scalar($data) ? (string) $data : wp_json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        // TODO: remove checkout availability debug logging after the subscription Blocks rollout is stable.
        krepling_log_debug_message(
            '[KREPLING CHECKOUT DEBUG] ' . $label . ($encoded !== '' ? ' => ' . $encoded : '')
        );
    }
}

if (!function_exists('krepling_saved_cards_debug_log')) {
    function krepling_saved_cards_debug_log($label, $data = null)
    {
        if (!function_exists('krepling_debug_enabled') || !krepling_debug_enabled()) {
            return;
        }

        $encoded = function_exists('krepling_debug_build_log_suffix')
            ? krepling_debug_build_log_suffix($data)
            : (is_scalar($data) ? (string) $data : wp_json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        // TODO: remove saved-card debug logging after duplicate-card investigation is complete.
        krepling_log_debug_message(
            '[KREPLING SAVED CARDS DEBUG] ' . $label . ($encoded !== '' ? ' => ' . $encoded : '')
        );
    }
}

if (!function_exists('krepling_saved_payment_method_summary')) {
    function krepling_saved_payment_method_summary($paymentMethod)
    {
        if (!is_object($paymentMethod)) {
            return [];
        }

        $last4 = preg_replace('/\D+/', '', (string) ($paymentMethod->maskedCardNumber ?? ''));
        $last4 = $last4 !== '' ? substr($last4, -4) : '';
        $holderName = trim(
            implode(
                ' ',
                array_filter([
                    sanitize_text_field((string) ($paymentMethod->cardHolderFirstName ?? '')),
                    sanitize_text_field((string) ($paymentMethod->cardHolderLastName ?? '')),
                ])
            )
        );

        return [
            'card_id' => sanitize_text_field((string) ($paymentMethod->cardId ?? '')),
            'user_id' => absint($paymentMethod->userId ?? 0),
            'brand' => sanitize_key((string) ($paymentMethod->cardType ?? '')),
            'last4' => $last4,
            'expiry' => sanitize_text_field((string) ($paymentMethod->expiryDate ?? '')),
            'holder' => $holderName,
            'is_default' => !empty($paymentMethod->isSetdefaultCard),
            'is_new_card' => !empty($paymentMethod->isNewCard),
        ];
    }
}

if (!function_exists('krepling_saved_payment_method_fingerprint')) {
    function krepling_saved_payment_method_fingerprint($paymentMethod)
    {
        if (!is_object($paymentMethod)) {
            return '';
        }

        $summary = krepling_saved_payment_method_summary($paymentMethod);
        $holder = strtolower(trim((string) ($summary['holder'] ?? '')));
        $last4 = sanitize_text_field((string) ($summary['last4'] ?? ''));
        if ($last4 === '') {
            $cardNumberDigits = preg_replace('/\D+/', '', (string) ($paymentMethod->cardNumber ?? ''));
            $last4 = $cardNumberDigits !== '' ? substr($cardNumberDigits, -4) : '';
        }
        $expiry = sanitize_text_field((string) ($summary['expiry'] ?? ''));
        $brand = sanitize_key((string) ($summary['brand'] ?? ''));
        $userId = absint($summary['user_id'] ?? 0);

        if ($last4 === '' && $expiry === '' && $brand === '' && $holder === '' && $userId === 0) {
            return '';
        }

        return implode('|', [
            $userId,
            $brand,
            $last4,
            $expiry,
            sanitize_text_field($holder),
        ]);
    }
}

if (!function_exists('krepling_get_distinct_saved_payment_methods')) {
    function krepling_get_distinct_saved_payment_methods($userDetail, $context = '')
    {
        if (
            !is_object($userDetail) ||
            !isset($userDetail->paymentMethodVM) ||
            !is_array($userDetail->paymentMethodVM)
        ) {
            return [];
        }

        $rawPaymentMethods = array_values(array_filter(
            $userDetail->paymentMethodVM,
            static function ($paymentMethod) {
                return is_object($paymentMethod);
            }
        ));

        if (empty($rawPaymentMethods)) {
            return [];
        }

        $cacheKey = md5(wp_json_encode([
            'context' => (string) $context,
            'methods' => array_map('krepling_saved_payment_method_summary', $rawPaymentMethods),
        ]));
        static $cache = [];

        if (isset($cache[$cacheKey])) {
            return $cache[$cacheKey];
        }

        $distinctPaymentMethods = [];
        $indexByFingerprint = [];
        $duplicateSummaries = [];

        foreach ($rawPaymentMethods as $index => $paymentMethod) {
            $fingerprint = krepling_saved_payment_method_fingerprint($paymentMethod);

            if ($fingerprint === '') {
                $fingerprint = 'fallback:' . sanitize_text_field((string) ($paymentMethod->cardId ?? '')) . ':' . absint($index);
            }

            if (!isset($indexByFingerprint[$fingerprint])) {
                $indexByFingerprint[$fingerprint] = count($distinctPaymentMethods);
                $distinctPaymentMethods[] = $paymentMethod;
                continue;
            }

            $existingIndex = $indexByFingerprint[$fingerprint];
            $existingPaymentMethod = $distinctPaymentMethods[$existingIndex];
            $preferCurrent = !empty($paymentMethod->isSetdefaultCard) && empty($existingPaymentMethod->isSetdefaultCard);

            $duplicateSummaries[] = [
                'kept' => krepling_saved_payment_method_summary($preferCurrent ? $paymentMethod : $existingPaymentMethod),
                'skipped' => krepling_saved_payment_method_summary($preferCurrent ? $existingPaymentMethod : $paymentMethod),
            ];

            if ($preferCurrent) {
                $distinctPaymentMethods[$existingIndex] = $paymentMethod;
            }
        }

        krepling_saved_cards_debug_log('saved_cards.distinct', [
            'context' => sanitize_key((string) $context),
            'raw_count' => count($rawPaymentMethods),
            'distinct_count' => count($distinctPaymentMethods),
            'duplicate_count' => count($duplicateSummaries),
            'distinct_cards' => array_map('krepling_saved_payment_method_summary', $distinctPaymentMethods),
            'duplicates_skipped' => $duplicateSummaries,
        ]);

        $cache[$cacheKey] = $distinctPaymentMethods;

        return $distinctPaymentMethods;
    }
}

if (!function_exists('krepling_normalize_user_detail_payment_methods')) {
    function krepling_normalize_user_detail_payment_methods($userDetail, $context = '')
    {
        if (!is_object($userDetail)) {
            return $userDetail;
        }

        $distinctPaymentMethods = krepling_get_distinct_saved_payment_methods($userDetail, $context);

        if (empty($distinctPaymentMethods)) {
            return $userDetail;
        }

        $normalizedUserDetail = clone $userDetail;
        $normalizedUserDetail->paymentMethodVM = array_values($distinctPaymentMethods);

        return $normalizedUserDetail;
    }
}

function krepling_should_limit_external_payment_ui()
{
    if (!krepling_is_only_payment_method_enabled()) {
        return false;
    }

    if (is_admin() && !wp_doing_ajax() && !krepling_is_store_api_request()) {
        return false;
    }

    return true;
}

function krepling_is_paypal_payments_context($context = '')
{
    $normalized = is_string($context) ? strtolower($context) : '';

    return in_array(
        $normalized,
        [
            '',
            'product',
            'cart',
            'checkout',
            'mini-cart',
            'pay-now',
            'checkout-block',
            'cart-block',
            'checkout-block-express',
        ],
        true
    );
}

function krepling_disable_paypal_payments_buttons($disabled, $context = '')
{
    if (!krepling_should_limit_external_payment_ui()) {
        return $disabled;
    }

    if (!krepling_is_paypal_payments_context($context)) {
        return $disabled;
    }

    return true;
}
add_filter('woocommerce_paypal_payments_buttons_disabled', 'krepling_disable_paypal_payments_buttons', 999, 2);

function krepling_disable_paypal_payments_product_buttons($disabled, $context_data = [])
{
    if (!krepling_should_limit_external_payment_ui()) {
        return $disabled;
    }

    return true;
}
add_filter('woocommerce_paypal_payments_product_buttons_disabled', 'krepling_disable_paypal_payments_product_buttons', 999, 2);

function krepling_disable_paypal_payments_paylater($disabled, $location = '')
{
    if (!krepling_should_limit_external_payment_ui()) {
        return $disabled;
    }

    if (!krepling_is_paypal_payments_context($location) && !in_array($location, ['shop', 'home'], true)) {
        return $disabled;
    }

    return true;
}
add_filter('woocommerce_paypal_payments_buttons_paylater_disabled', 'krepling_disable_paypal_payments_paylater', 999, 2);

function krepling_disable_paypal_payments_product_paylater($disabled, $context_data = [])
{
    if (!krepling_should_limit_external_payment_ui()) {
        return $disabled;
    }

    return true;
}
add_filter('woocommerce_paypal_payments_product_buttons_paylater_disabled', 'krepling_disable_paypal_payments_product_paylater', 999, 2);

function krepling_should_render_paypal_paylater_messaging($should_render)
{
    if (!krepling_should_limit_external_payment_ui()) {
        return $should_render;
    }

    return false;
}
add_filter('woocommerce_paypal_payments_should_render_pay_later_messaging', 'krepling_should_render_paypal_paylater_messaging', 999);

function krepling_disable_paypal_payments_renderer_hook($hook)
{
    if (!krepling_should_limit_external_payment_ui()) {
        return $hook;
    }

    return 'krepling_paypal_payments_render_disabled';
}
add_filter('woocommerce_paypal_payments_checkout_button_renderer_hook', 'krepling_disable_paypal_payments_renderer_hook', 999);
add_filter('woocommerce_paypal_payments_proceed_to_checkout_button_renderer_hook', 'krepling_disable_paypal_payments_renderer_hook', 999);
add_filter('woocommerce_paypal_payments_mini_cart_button_renderer_hook', 'krepling_disable_paypal_payments_renderer_hook', 999);
add_filter('woocommerce_paypal_payments_single_product_renderer_hook', 'krepling_disable_paypal_payments_renderer_hook', 999);
add_filter('woocommerce_paypal_payments_checkout_dcc_renderer_hook', 'krepling_disable_paypal_payments_renderer_hook', 999);
add_filter('woocommerce_paypal_payments_pay_order_dcc_renderer_hook', 'krepling_disable_paypal_payments_renderer_hook', 999);
add_filter('woocommerce_paypal_payments_checkout_axo_renderer_hook', 'krepling_disable_paypal_payments_renderer_hook', 999);
add_filter('woocommerce_paypal_payments_checkout_messages_renderer_hook', 'krepling_disable_paypal_payments_renderer_hook', 999);
add_filter('woocommerce_paypal_payments_cart_messages_renderer_hook', 'krepling_disable_paypal_payments_renderer_hook', 999);
add_filter('woocommerce_paypal_payments_pay_order_messages_renderer_hook', 'krepling_disable_paypal_payments_renderer_hook', 999);
add_filter('woocommerce_paypal_payments_product_messages_renderer_hook', 'krepling_disable_paypal_payments_renderer_hook', 999);
add_filter('woocommerce_paypal_payments_shop_messages_renderer_hook', 'krepling_disable_paypal_payments_renderer_hook', 999);
add_filter('woocommerce_paypal_payments_home_messages_renderer_hook', 'krepling_disable_paypal_payments_renderer_hook', 999);
add_filter('woocommerce_paypal_payments_applepay_render_hook_product', 'krepling_disable_paypal_payments_renderer_hook', 999);
add_filter('woocommerce_paypal_payments_applepay_cart_button_render_hook', 'krepling_disable_paypal_payments_renderer_hook', 999);
add_filter('woocommerce_paypal_payments_applepay_checkout_button_render_hook', 'krepling_disable_paypal_payments_renderer_hook', 999);
add_filter('woocommerce_paypal_payments_applepay_payorder_button_render_hook', 'krepling_disable_paypal_payments_renderer_hook', 999);
add_filter('woocommerce_paypal_payments_applepay_minicart_button_render_hook', 'krepling_disable_paypal_payments_renderer_hook', 999);
add_filter('woocommerce_paypal_payments_googlepay_single_product_button_render_hook', 'krepling_disable_paypal_payments_renderer_hook', 999);
add_filter('woocommerce_paypal_payments_googlepay_cart_button_render_hook', 'krepling_disable_paypal_payments_renderer_hook', 999);
add_filter('woocommerce_paypal_payments_googlepay_checkout_button_render_hook', 'krepling_disable_paypal_payments_renderer_hook', 999);
add_filter('woocommerce_paypal_payments_googlepay_payorder_button_render_hook', 'krepling_disable_paypal_payments_renderer_hook', 999);
add_filter('woocommerce_paypal_payments_googlepay_minicart_button_render_hook', 'krepling_disable_paypal_payments_renderer_hook', 999);

function krepling_disable_paypal_payments_eligibility($is_eligible)
{
    if (!krepling_should_limit_external_payment_ui()) {
        return $is_eligible;
    }

    return false;
}
add_filter('woocommerce_paypal_payments_is_eligible_for_applepay', 'krepling_disable_paypal_payments_eligibility', 999);
add_filter('woocommerce_paypal_payments_is_eligible_for_googlepay', 'krepling_disable_paypal_payments_eligibility', 999);
add_filter('woocommerce_paypal_payments_is_eligible_for_axo', 'krepling_disable_paypal_payments_eligibility', 999);

function krepling_disable_paypal_paylater_blocks($enabled)
{
    if (!krepling_should_limit_external_payment_ui()) {
        return $enabled;
    }

    return false;
}
add_filter(
    'woocommerce.feature-flags.woocommerce_paypal_payments.paylater_block_enabled',
    'krepling_disable_paypal_paylater_blocks',
    999
);
add_filter(
    'woocommerce.feature-flags.woocommerce_paypal_payments.paylater_wc_blocks_enabled',
    'krepling_disable_paypal_paylater_blocks',
    999
);
add_filter(
    'woocommerce.feature-flags.woocommerce_paypal_payments.paylater_wc_blocks_cart_under_totals_enabled',
    'krepling_disable_paypal_paylater_blocks',
    999
);

function krepling_maybe_dequeue_paypal_assets()
{
    global $wp_styles;

    if (!krepling_should_limit_external_payment_ui()) {
        return;
    }

    $isCheckout = function_exists('is_checkout') && is_checkout();
    $isCheckoutPayPage = function_exists('is_checkout_pay_page') && is_checkout_pay_page();
    $hasCheckoutBlock = function_exists('has_block') &&
        (has_block('woocommerce/checkout') || has_block('woocommerce/cart'));

    if (
        krepling_is_store_api_request() ||
        $isCheckout ||
        $isCheckoutPayPage ||
        $hasCheckoutBlock
    ) {
        return;
    }

    $script_handles = [
        'ppcp-smart-button',
        'ppcp-checkout-block',
        'ppcp-advanced-card-checkout-block',
        'ppcp-applepay-block',
        'ppcp-googlepay-block',
        'ppcp-axo-block',
        'ppcp-paylater-block',
        'ppcp-cart-paylater-block',
        'ppcp-checkout-paylater-block',
        'wc-ppcp-applepay',
        'wc-ppcp-googlepay',
        'wc-ppcp-axo',
        'wc-ppcp-paypal-insights',
        'wc-ppcp-paypal-insights-end-checkout',
    ];

    foreach ($script_handles as $handle) {
        wp_dequeue_script($handle);
        wp_deregister_script($handle);
    }

    $style_handles = [
        'wc-ppcp-blocks',
        'wc-ppcp-axo-block',
        'wc-ppcp-applepay',
        'wc-ppcp-googlepay',
        'wc-ppcp-axo',
        'ppcp-local-apms-gateway',
        'ppcp-pwc-payment-method',
    ];

    foreach ($style_handles as $handle) {
        wp_dequeue_style($handle);
        wp_deregister_style($handle);
    }

    if (
        isset($wp_styles->registered['gateway']) &&
        isset($wp_styles->registered['gateway']->src) &&
        is_string($wp_styles->registered['gateway']->src) &&
        strpos($wp_styles->registered['gateway']->src, 'woocommerce-paypal-payments') !== false
    ) {
        wp_dequeue_style('gateway');
        wp_deregister_style('gateway');
    }
}
add_action('wp_enqueue_scripts', 'krepling_maybe_dequeue_paypal_assets', 999);
add_action('wp_print_scripts', 'krepling_maybe_dequeue_paypal_assets', 999);
add_action('wp_print_styles', 'krepling_maybe_dequeue_paypal_assets', 999);

add_filter('woocommerce_available_payment_gateways', 'krepling_limit_checkout_payment_methods', 999);
function krepling_limit_checkout_payment_methods($gateways)
{
    // TODO: remove checkout availability debug logging after the subscription Blocks rollout is stable.
    krepling_checkout_debug_log('available_payment_gateways.filter_start', [
        'initial_gateways' => is_array($gateways) ? array_keys($gateways) : [],
        'is_only_payment_method_enabled' => krepling_is_only_payment_method_enabled(),
        'is_admin' => is_admin(),
        'wp_doing_ajax' => wp_doing_ajax(),
        'is_store_api_request' => krepling_is_store_api_request(),
        'should_limit_checkout_gateways' => krepling_should_limit_checkout_gateways(),
        'cart_contains_subscription' => function_exists('krepling_subscriptions_cart_contains_subscription')
            ? krepling_subscriptions_cart_contains_subscription()
            : false,
    ]);

    if (
        !krepling_is_only_payment_method_enabled() ||
        !is_array($gateways) ||
        empty($gateways)
    ) {
        return $gateways;
    }

    if (
        is_admin() &&
        !wp_doing_ajax() &&
        !krepling_is_store_api_request()
    ) {
        return $gateways;
    }

    if (!krepling_should_limit_checkout_gateways()) {
        return $gateways;
    }

    if (!isset($gateways['krepling'])) {
        krepling_checkout_debug_log('available_payment_gateways.krepling_missing', [
            'remaining_gateways' => is_array($gateways) ? array_keys($gateways) : [],
        ]);
        return $gateways;
    }

    $limitedGateways = [
        'krepling' => $gateways['krepling'],
    ];

    krepling_checkout_debug_log('available_payment_gateways.filter_result', [
        'remaining_gateways' => array_keys($limitedGateways),
    ]);

    return $limitedGateways;
}

function krepling_get_maps_script_url()
{
    $cache_key = 'krepling_maps_script_url';
    $cached = get_transient($cache_key);

    if ($cached !== false) {
        return $cached;
    }

    $response = wp_remote_get(krepling_services_get_base() . '/config/maps-js-url', [
        'timeout'     => 15,
        'redirection' => 3,
        'httpversion' => '1.1',
        'blocking'    => true,
        'headers'     => [
            'Accept' => 'application/json',
        ],
    ]);

    if (is_wp_error($response)) {
        krepling_log_debug_message('Krepling Maps config error: ' . $response->get_error_message());
        return '';
    }

    $status_code = (int) wp_remote_retrieve_response_code($response);
    $body        = (string) wp_remote_retrieve_body($response);
    $data        = json_decode($body, true);

    if ($status_code < 200 || $status_code >= 300) {
        krepling_log_debug_message('Krepling Maps config HTTP ' . $status_code . ' BODY: ' . $body);
        return '';
    }

    if (!is_array($data) || empty($data['script_url'])) {
        krepling_log_debug_message('Krepling Maps config invalid response BODY: ' . $body);
        return '';
    }

    $script_url = esc_url_raw($data['script_url']);

    set_transient($cache_key, $script_url, 12 * HOUR_IN_SECONDS);

    return $script_url;
}

function krepling_get_hosted_fields_iframe_origin()
{
    $origin = apply_filters(
        'krepling_hosted_fields_iframe_origin',
        defined('KREPLING_HOSTED_FIELDS_IFRAME_ORIGIN')
            ? KREPLING_HOSTED_FIELDS_IFRAME_ORIGIN
            : (defined('KREPLING_GATEWAY_API_BASE') ? KREPLING_GATEWAY_API_BASE : '')
    );

    return untrailingslashit(esc_url_raw((string) $origin));
}

function krepling_get_hosted_fields_sdk_url()
{
    // Hosted fields v2 (KRPL-486/KRPL-559): the card is tokenized inside the iframe
    // origin and this page only receives the token. v1 paths stay live for older plugins.
    $defaultUrl = krepling_get_hosted_fields_iframe_origin() . '/static/hosted-fields/v2/krepling-hosted-fields-sdk.js';
    $sdkUrl = apply_filters('krepling_hosted_fields_sdk_url', $defaultUrl);

    return esc_url_raw((string) $sdkUrl);
}

function krepling_get_ga_measurement_id()
{
    // The default lives in inc/runtime-config.php (KREPLING_GA_MEASUREMENT_ID),
    // overridable per environment by an env var, a constant (e.g. in wp-config.php),
    // or the 'krepling_ga_measurement_id' filter — no code change required.
    $measurementId = defined('KREPLING_GA_MEASUREMENT_ID') ? KREPLING_GA_MEASUREMENT_ID : '';

    return sanitize_text_field((string) apply_filters('krepling_ga_measurement_id', $measurementId));
}

function krepling_get_ga_consent_default()
{
    // Default consent stance for analytics. Override via the
    // KREPLING_GA_CONSENT_DEFAULT env var/constant (see inc/runtime-config.php)
    // or the 'krepling_ga_consent_default' filter.
    $consentDefault = defined('KREPLING_GA_CONSENT_DEFAULT') ? KREPLING_GA_CONSENT_DEFAULT : 'granted';
    $consentDefault = strtolower(trim((string) apply_filters('krepling_ga_consent_default', $consentDefault)));

    return $consentDefault === 'denied' ? 'denied' : 'granted';
}

/**
 * Resolve the visitor's consent region server-side using WooCommerce's built-in
 * (MaxMind-based) geolocation — free, no client request, no rate limit.
 *
 * Returns: 'opt_in' (EU/EEA/UK), 'opt_out' (US), 'none' (elsewhere), or ''
 * (unknown — the banner then fails safe to opt-in).
 */
function krepling_resolve_consent_region()
{
    $optInCountries = [
        'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR',
        'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK',
        'SI', 'ES', 'SE', // EU 27
        'IS', 'LI', 'NO', // EEA
        'GB',             // UK GDPR
    ];

    $country = '';

    if (class_exists('WC_Geolocation')) {
        $geo = WC_Geolocation::geolocate_ip('', true, true);

        if (is_array($geo) && !empty($geo['country'])) {
            $country = strtoupper((string) $geo['country']);
        }
    }

    // Cloudflare-fronted stores expose the country header for free as a fallback.
    if ($country === '' && !empty($_SERVER['HTTP_CF_IPCOUNTRY'])) {
        $country = strtoupper(sanitize_text_field(wp_unslash($_SERVER['HTTP_CF_IPCOUNTRY'])));
    }

    if ($country === '' || $country === 'XX') {
        $region = '';
    } elseif (in_array($country, $optInCountries, true)) {
        $region = 'opt_in';
    } elseif ($country === 'US') {
        $region = 'opt_out';
    } else {
        $region = 'none';
    }

    return (string) apply_filters('krepling_consent_region', $region, $country);
}

function krepling_get_frontend_script_data()
{
    $config_data = get_option('woocommerce_krepling_settings', []);
    $merchantId = !empty($config_data['merchant_id'])
        ? sanitize_text_field((string) $config_data['merchant_id'])
        : '';
    $servicesBase = esc_url_raw(krepling_services_get_base());
    $hostedFieldsIframeOrigin = krepling_get_hosted_fields_iframe_origin();
    $analyticsBannerEnabled = !empty($config_data['analytics_consent_banner'])
        && $config_data['analytics_consent_banner'] === 'yes';

    return [
        'base_url'                      => esc_url_raw(plugin_dir_url(__FILE__)),
        'ajax_url'                      => esc_url_raw(admin_url('admin-ajax.php')),
        'ajax_action'                   => 'krepling_dispatch',
        'services_base'                 => $servicesBase,
        'public_service_token_endpoint' => esc_url_raw(rest_url('krepling/v1/public-service-token')),
        'hosted_fields_auth_endpoint'   => esc_url_raw(rest_url('krepling/v1/hosted-fields-auth')),
        'hide_Address'                  => !empty($config_data['hide_Address']) ? sanitize_text_field((string) $config_data['hide_Address']) : '',
        'kp_button_color'               => !empty($config_data['plugin-btn-color']) ? sanitize_hex_color($config_data['plugin-btn-color']) : '#7700e2',
        'debug_enabled'                 => function_exists('krepling_debug_enabled') ? krepling_debug_enabled() : false,
        'csrf_nonce'                    => wp_create_nonce('krepling_action_nonce'),
        'krepling_nonce'                => wp_create_nonce('krepling_action_nonce'),
        'merchant_id'                   => $merchantId,
        'display_mode'                  => krepling_get_checkout_display_mode(),
        'analytics'                     => [
            'measurement_id'  => krepling_get_ga_measurement_id(),
            // Consent framework stays active so opt-outs can be honored later.
            'consent_mode'    => true,
            // 'granted' = send by default (revocable); 'denied' = hold until granted.
            'consent_default' => krepling_get_ga_consent_default(),
            // Built-in, geo-aware consent banner (off by default; merchant opt-in).
            'banner'          => $analyticsBannerEnabled,
            // Region resolved server-side (WooCommerce geolocation) so the banner
            // needs no client-side geo request. Only computed when the banner is on.
            'consent_region'  => $analyticsBannerEnabled ? krepling_resolve_consent_region() : '',
            'debug'           => function_exists('krepling_debug_enabled') && krepling_debug_enabled(),
        ],
        'hosted_fields'                 => [
            'enabled'                => krepling_is_gateway_frontend_available(),
            'sdk_url'                => krepling_get_hosted_fields_sdk_url(),
            'iframe_origin'          => $hostedFieldsIframeOrigin,
            'field_url'              => '/hosted-fields/v2/field.html',
            'tokenization_url'       => defined('KREPLING_CHECKOUT_TOKENIZE_URL') && KREPLING_CHECKOUT_TOKENIZE_URL
                ? esc_url_raw((string) KREPLING_CHECKOUT_TOKENIZE_URL)
                : ($servicesBase !== ''
                    ? trailingslashit($servicesBase) . 'checkout/payment-method/tokenize'
                    : ''),
            'authorization_endpoint' => esc_url_raw(rest_url('krepling/v1/hosted-fields-auth')),
            'merchant_id'            => $merchantId,
            'field_height'           => 34,
            'source'                 => 'woocommerce_iframe',
        ],
    ];
}

function krepling_ajax_dispatch_bridge()
{
    // KRPL-564: card numbers / security codes are only entered in the hosted fields;
    // refuse any action that carries one before it is read or logged.
    krepling_reject_card_data_in_ajax_request('krepling_dispatch');

    require_once KREPLING_PLUGIN_DIR . 'inc/controller/bootstrap.php';
    require_once KREPLING_PLUGIN_DIR . 'inc/controller/legacy-api.php';
    require_once KREPLING_PLUGIN_DIR . 'inc/controller/actions/migrated.php';
    require_once KREPLING_PLUGIN_DIR . 'inc/controller/dispatcher.php';

    $response = krepling_dispatch_action(krepling_controller_request_action());

    if ($response === false || $response === null) {
        wp_send_json([
            'status'  => 400,
            'message' => __('Invalid Krepling action.', 'krepling-pay-for-woocommerce'),
        ], 400);
    }

    wp_send_json($response);
}

add_action('wp_ajax_krepling_dispatch', 'krepling_ajax_dispatch_bridge');
add_action('wp_ajax_nopriv_krepling_dispatch', 'krepling_ajax_dispatch_bridge');

function krepling_is_gateway_frontend_available()
{
    $settings = get_option('woocommerce_krepling_settings', []);

    if (($settings['enabled'] ?? 'no') !== 'yes') {
        return false;
    }

    if (empty($settings['merchant_id']) || empty($settings['secret_id'])) {
        return false;
    }

    return true;
}

function krepling_get_gateway_button_title()
{
    $settings = get_option('woocommerce_krepling_settings', []);
    $title = !empty($settings['title'])
        ? (string) $settings['title']
        : '';

    return krepling_normalize_gateway_title($title);
}

function krepling_normalize_gateway_title($title = '')
{
    $title = wp_strip_all_tags((string) $title);
    $title = trim($title);

    if ($title === '' || strcasecmp($title, 'Krepling Checkout') === 0) {
        return __('Krepling Pay', 'krepling-pay-for-woocommerce');
    }

    return $title;
}

function krepling_should_enqueue_express_placeholder_assets()
{
    if (
        is_admin() &&
        !wp_doing_ajax() &&
        !krepling_is_store_api_request()
    ) {
        return false;
    }

    if (!krepling_is_apple_pay_frontend_available()) {
        return false;
    }

    if (!function_exists('is_product') || !function_exists('is_cart')) {
        return false;
    }

    if (
        function_exists('krepling_subscriptions_is_change_payment_page') &&
        krepling_subscriptions_is_change_payment_page()
    ) {
        return true;
    }

    // Checkout too: block checkout renders the Apple Pay overlay and needs these styles,
    // otherwise the theme's button styles paint over Apple's button.
    return is_shop() || is_product_taxonomy() || is_product() || is_cart() || (function_exists('is_checkout') && is_checkout());
}

function krepling_is_product_archive_context()
{
    return function_exists('is_shop') && (is_shop() || is_product_taxonomy());
}

function krepling_enqueue_express_placeholder_assets()
{
    if (!krepling_should_enqueue_express_placeholder_assets()) {
        return;
    }

    krepling_register_apple_pay_frontend_assets();

    $relative_path = 'assets/css/krepling-express-payment.css';
    $style_path = KREPLING_PLUGIN_DIR . $relative_path;

    wp_enqueue_style(
        'krepling-express-payment',
        KREPLING_PLUGIN_URL . $relative_path,
        [],
        file_exists($style_path) ? filemtime($style_path) : KREPLING_PLUGIN_VERSION
    );

    wp_enqueue_script('krepling-apple-pay');
}
add_action('wp_enqueue_scripts', 'krepling_enqueue_express_placeholder_assets', 25);

function krepling_get_express_placeholder_markup($context = 'default', $product = null)
{
    return krepling_get_apple_pay_markup($context, $product);
}

function krepling_render_shop_loop_express_placeholder()
{
    global $product;
    $isSupportedLoopContext = krepling_is_product_archive_context();

    if (
        !krepling_is_apple_pay_frontend_available() ||
        !$isSupportedLoopContext ||
        !krepling_product_supports_apple_pay($product, 'shop')
    ) {
        return;
    }

    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Safe HTML generated by internal template helper.
    echo krepling_get_express_placeholder_markup('shop', $product);
}
add_action('woocommerce_after_shop_loop_item', 'krepling_render_shop_loop_express_placeholder', 15);

function krepling_append_cart_loop_express_placeholder($html, $product, $args = [])
{
    if (
        !krepling_is_apple_pay_frontend_available() ||
        !function_exists('is_cart') ||
        !is_cart() ||
        !krepling_product_supports_apple_pay($product, 'shop')
    ) {
        return $html;
    }

    $placeholder = krepling_get_express_placeholder_markup('shop', $product);

    if ($placeholder === '') {
        return $html;
    }

    if (is_string($html) && strpos($html, 'data-krepling-apple-pay') !== false) {
        return $html;
    }

    if (
        is_string($html) &&
        strpos($html, 'wc-block-components-product-button') !== false &&
        preg_match('/<\/div>\s*$/', $html) === 1
    ) {
        return preg_replace('/<\/div>\s*$/', $placeholder . '</div>', $html, 1);
    }

    return $html . $placeholder;
}
add_filter('woocommerce_loop_add_to_cart_link', 'krepling_append_cart_loop_express_placeholder', 20, 3);

function krepling_append_legacy_cart_grid_express_placeholder($html, $data, $product)
{
    if (
        !krepling_is_apple_pay_frontend_available() ||
        !function_exists('is_cart') ||
        !is_cart() ||
        !krepling_product_supports_apple_pay($product, 'shop')
    ) {
        return $html;
    }

    $placeholder = krepling_get_express_placeholder_markup('shop', $product);

    if ($placeholder === '') {
        return $html;
    }

    if (is_string($html) && strpos($html, 'data-krepling-apple-pay') !== false) {
        return $html;
    }

    $buttonMarkup = '';
    if (is_object($data) && isset($data->button) && is_string($data->button)) {
        $buttonMarkup = $data->button;
    }

    if ($buttonMarkup !== '' && is_string($html) && strpos($html, $buttonMarkup) !== false) {
        return str_replace($buttonMarkup, $buttonMarkup . $placeholder, $html);
    }

    if (is_string($html) && preg_match('/<\/li>\s*$/', $html) === 1) {
        return preg_replace('/<\/li>\s*$/', $placeholder . '</li>', $html, 1);
    }

    return $html . $placeholder;
}
add_filter('woocommerce_blocks_product_grid_item_html', 'krepling_append_legacy_cart_grid_express_placeholder', 20, 3);

function krepling_render_single_product_express_placeholder()
{
    global $product;

    if (
        !krepling_is_apple_pay_frontend_available() ||
        !function_exists('is_product') ||
        !is_product() ||
        !krepling_product_supports_apple_pay($product, 'product')
    ) {
        return;
    }

    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Safe HTML generated by internal template helper.
    echo krepling_get_express_placeholder_markup('product', $product);
}
add_action('woocommerce_after_add_to_cart_form', 'krepling_render_single_product_express_placeholder', 15);

function krepling_render_cart_express_placeholder()
{
    if (
        !krepling_is_apple_pay_frontend_available() ||
        !function_exists('is_cart') ||
        !is_cart() ||
        !function_exists('WC') ||
        !WC()->cart ||
        WC()->cart->is_empty()
    ) {
        return;
    }

    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Safe HTML generated by internal template helper.
    echo krepling_get_express_placeholder_markup('cart');
}
add_action('woocommerce_proceed_to_checkout', 'krepling_render_cart_express_placeholder', 30);

if (!function_exists('krepling_should_handle_subscription_change_payment_submission')) {
    function krepling_should_handle_subscription_change_payment_submission()
    {
        if (
            !function_exists('krepling_subscriptions_is_active') ||
            !krepling_subscriptions_is_active() ||
            !function_exists('is_checkout_pay_page') ||
            !is_checkout_pay_page()
        ) {
            return false;
        }

        $requestMethod = isset($_SERVER['REQUEST_METHOD']) && !is_array($_SERVER['REQUEST_METHOD'])
            ? strtoupper(sanitize_text_field(wp_unslash((string) $_SERVER['REQUEST_METHOD'])))
            : '';

        if ($requestMethod !== 'POST') {
            return false;
        }

        $nonceValue = '';
        if (isset($_REQUEST['woocommerce-pay-nonce']) && !is_array($_REQUEST['woocommerce-pay-nonce'])) {
            $nonceValue = sanitize_text_field(wp_unslash((string) $_REQUEST['woocommerce-pay-nonce']));
        } elseif (isset($_REQUEST['_wpnonce']) && !is_array($_REQUEST['_wpnonce'])) {
            $nonceValue = sanitize_text_field(wp_unslash((string) $_REQUEST['_wpnonce']));
        }

        if ($nonceValue === '' || !wp_verify_nonce($nonceValue, 'woocommerce-pay')) {
            return false;
        }

        if (
            !isset($_POST['woocommerce_change_payment'], $_POST['woocommerce_pay'], $_POST['payment_method']) ||
            is_array($_POST['payment_method'])
        ) {
            return false;
        }

        $paymentMethod = sanitize_text_field(wp_unslash((string) $_POST['payment_method']));

        return $paymentMethod === 'krepling';
    }
}

if (!function_exists('krepling_handle_subscription_change_payment_submission')) {
    function krepling_handle_subscription_change_payment_submission()
    {
        if (!krepling_should_handle_subscription_change_payment_submission()) {
            return;
        }

        $targetOrder = function_exists('krepling_subscriptions_get_change_payment_target_order')
            ? krepling_subscriptions_get_change_payment_target_order()
            : null;

        $nonceValue = '';
        if (isset($_REQUEST['woocommerce-pay-nonce']) && !is_array($_REQUEST['woocommerce-pay-nonce'])) {
            $nonceValue = sanitize_text_field(wp_unslash((string) $_REQUEST['woocommerce-pay-nonce']));
        } elseif (isset($_REQUEST['_wpnonce']) && !is_array($_REQUEST['_wpnonce'])) {
            $nonceValue = sanitize_text_field(wp_unslash((string) $_REQUEST['_wpnonce']));
        }

        $nonceValid = $nonceValue !== '' ? (bool) wp_verify_nonce($nonceValue, 'woocommerce-pay') : false;

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Read-only request inspection for change-payment debug logging after nonce capture.
        krepling_checkout_debug_log('change_payment.custom_handler.entry', [
            'order_id' => $targetOrder instanceof WC_Order ? $targetOrder->get_id() : 0,
            'order_exists' => $targetOrder instanceof WC_Order,
            'nonce_present' => $nonceValue !== '',
            'nonce_valid' => $nonceValid,
            'has_wcsnonce_post' => isset($_POST['_wcsnonce']),
            'posted_wc_token_selector' => isset($_POST['wc-krepling-payment-token']) && !is_array($_POST['wc-krepling-payment-token'])
                ? sanitize_text_field(wp_unslash((string) $_POST['wc-krepling-payment-token']))
                : '',
            'posted_change_payment_target' => isset($_POST['woocommerce_change_payment']) && !is_array($_POST['woocommerce_change_payment'])
                ? absint(wp_unslash((string) $_POST['woocommerce_change_payment']))
                : 0,
        ]);
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        if (!($targetOrder instanceof WC_Order) || !$nonceValid) {
            return;
        }

        $availableGateways = WC()->payment_gateways()->get_available_payment_gateways();
        $gateway = $availableGateways['krepling'] ?? null;

        if (!($gateway instanceof WC_Payment_Gateway)) {
            wc_add_notice(
                __('Krepling payment gateway is unavailable. Please contact the store administrator.', 'krepling-pay-for-woocommerce'),
                'error'
            );

            krepling_checkout_debug_log('change_payment.custom_handler.gateway_missing', [
                'order_id' => $targetOrder->get_id(),
                'available_gateways' => array_keys((array) $availableGateways),
            ]);

            return;
        }

        $targetOrder->set_payment_method($gateway);
        $targetOrder->save();

        $gateway->validate_fields();

        if (wc_notice_count('error') > 0) {
            krepling_checkout_debug_log('change_payment.custom_handler.validation_failed', [
                'order_id' => $targetOrder->get_id(),
                'notice_count' => wc_notice_count('error'),
            ]);
            return;
        }

        $result = $gateway->process_payment($targetOrder->get_id());

        krepling_checkout_debug_log('change_payment.custom_handler.result', [
            'order_id' => $targetOrder->get_id(),
            'result' => is_array($result) ? sanitize_text_field((string) ($result['result'] ?? '')) : '',
            'redirect' => is_array($result) ? esc_url_raw((string) ($result['redirect'] ?? '')) : '',
            'notice_count' => wc_notice_count('error'),
        ]);

        if (
            is_array($result) &&
            isset($result['result']) &&
            $result['result'] === 'success' &&
            !empty($result['redirect'])
        ) {
            wp_safe_redirect((string) $result['redirect']);
            exit;
        }
    }
}
add_action('wp', 'krepling_handle_subscription_change_payment_submission', 19);

if (!function_exists('krepling_log_pay_action_context')) {
    function krepling_log_pay_action_context($label, $order)
    {
        if (!function_exists('krepling_checkout_debug_log') || !($order instanceof WC_Order)) {
            return;
        }

        $requestMethod = isset($_SERVER['REQUEST_METHOD']) && !is_array($_SERVER['REQUEST_METHOD'])
            ? strtoupper(sanitize_text_field(wp_unslash((string) $_SERVER['REQUEST_METHOD'])))
            : '';
        $requestUri = isset($_SERVER['REQUEST_URI']) && !is_array($_SERVER['REQUEST_URI'])
            ? sanitize_text_field(wp_unslash((string) $_SERVER['REQUEST_URI']))
            : '';
        $payOrder = function_exists('krepling_subscriptions_get_current_pay_order')
            ? krepling_subscriptions_get_current_pay_order()
            : null;
        $isSubscriptionOrder = function_exists('krepling_subscriptions_should_process_order')
            ? krepling_subscriptions_should_process_order($order)
            : false;
        $isChangePaymentPage = function_exists('krepling_subscriptions_is_change_payment_page')
            ? krepling_subscriptions_is_change_payment_page($order)
            : false;

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Read-only request inspection for checkout debug logging.
        krepling_checkout_debug_log($label, [
            'request_method' => $requestMethod,
            'request_uri' => $requestUri,
            'order_id' => $order->get_id(),
            'order_status' => $order->get_status(),
            'order_total' => wc_format_decimal((string) $order->get_total(), 2),
            'order_needs_payment' => $order->needs_payment(),
            'pay_order_id' => $payOrder instanceof WC_Order ? $payOrder->get_id() : 0,
            'pay_order_matches' => $payOrder instanceof WC_Order && $payOrder->get_id() === $order->get_id(),
            'is_checkout_pay_page' => function_exists('is_checkout_pay_page') ? (bool) is_checkout_pay_page() : false,
            'is_subscription_order' => $isSubscriptionOrder,
            'is_change_payment_page' => $isChangePaymentPage,
            'posted_payment_method' => isset($_POST['payment_method']) && !is_array($_POST['payment_method'])
                ? sanitize_text_field(wp_unslash((string) $_POST['payment_method']))
                : '',
            'posted_wc_token_selector' => isset($_POST['wc-krepling-payment-token']) && !is_array($_POST['wc-krepling-payment-token'])
                ? sanitize_text_field(wp_unslash((string) $_POST['wc-krepling-payment-token']))
                : '',
            'posted_woocommerce_change_payment' => isset($_POST['woocommerce_change_payment']) && !is_array($_POST['woocommerce_change_payment'])
                ? absint(wp_unslash((string) $_POST['woocommerce_change_payment']))
                : 0,
            'has_woocommerce_pay_post' => isset($_POST['woocommerce_pay']),
            'has_woocommerce_pay_nonce_post' => isset($_POST['woocommerce-pay-nonce']),
            'has_wcsnonce_post' => isset($_POST['_wcsnonce']),
        ]);
        // phpcs:enable WordPress.Security.NonceVerification.Missing
    }
}

if (!function_exists('krepling_log_before_pay_action')) {
    function krepling_log_before_pay_action($order)
    {
        krepling_log_pay_action_context('before_pay_action.context', $order);
    }
}
add_action('woocommerce_before_pay_action', 'krepling_log_before_pay_action', 10, 1);

if (!function_exists('krepling_log_after_pay_action')) {
    function krepling_log_after_pay_action($order)
    {
        krepling_log_pay_action_context('after_pay_action.context', $order);
    }
}
add_action('woocommerce_after_pay_action', 'krepling_log_after_pay_action', 10, 1);

if (!function_exists('krepling_log_pay_action_preconditions')) {
    function krepling_log_pay_action_preconditions()
    {
        if (!function_exists('krepling_checkout_debug_log')) {
            return;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Read-only request inspection for checkout debug logging.
        $hasWooPayPost = isset($_POST['woocommerce_pay']);
        $hasChangePaymentPost = isset($_POST['woocommerce_change_payment']);
        $isCheckoutPayPage = function_exists('is_checkout_pay_page') ? (bool) is_checkout_pay_page() : false;

        if (!$isCheckoutPayPage && !$hasWooPayPost && !$hasChangePaymentPost) {
            return;
        }

        global $wp;

        $orderId = 0;
        if (isset($wp->query_vars['order-pay'])) {
            $orderId = absint($wp->query_vars['order-pay']);
        }
        if ($orderId < 1 && function_exists('get_query_var')) {
            $orderId = absint(get_query_var('order-pay'));
        }

        $orderKey = isset($_GET['key']) && !is_array($_GET['key'])
            ? sanitize_text_field(wp_unslash((string) $_GET['key']))
            : '';
        $nonceValue = '';
        if (isset($_REQUEST['woocommerce-pay-nonce']) && !is_array($_REQUEST['woocommerce-pay-nonce'])) {
            $nonceValue = sanitize_text_field(wp_unslash((string) $_REQUEST['woocommerce-pay-nonce']));
        } elseif (isset($_REQUEST['_wpnonce']) && !is_array($_REQUEST['_wpnonce'])) {
            $nonceValue = sanitize_text_field(wp_unslash((string) $_REQUEST['_wpnonce']));
        }

        $order = $orderId > 0 ? wc_get_order($orderId) : null;
        $nonceValid = $nonceValue !== '' ? (bool) wp_verify_nonce($nonceValue, 'woocommerce-pay') : false;
        $orderExists = $order instanceof WC_Order;
        $orderKeyMatches = $orderExists && $orderKey !== ''
            ? hash_equals($order->get_order_key(), $orderKey)
            : false;
        $orderNeedsPayment = $orderExists ? (bool) $order->needs_payment() : false;
        $isSubscriptionOrder = $orderExists && function_exists('krepling_subscriptions_should_process_order')
            ? (bool) krepling_subscriptions_should_process_order($order)
            : false;
        $isChangePaymentPage = $orderExists && function_exists('krepling_subscriptions_is_change_payment_page')
            ? (bool) krepling_subscriptions_is_change_payment_page($order)
            : false;

        krepling_checkout_debug_log('pay_action.preconditions', [
            'request_method' => isset($_SERVER['REQUEST_METHOD']) && !is_array($_SERVER['REQUEST_METHOD'])
                ? strtoupper(sanitize_text_field(wp_unslash((string) $_SERVER['REQUEST_METHOD'])))
                : '',
            'request_uri' => isset($_SERVER['REQUEST_URI']) && !is_array($_SERVER['REQUEST_URI'])
                ? sanitize_text_field(wp_unslash((string) $_SERVER['REQUEST_URI']))
                : '',
            'is_checkout_pay_page' => $isCheckoutPayPage,
            'query_order_pay' => $orderId,
            'order_exists' => $orderExists,
            'order_status' => $orderExists ? $order->get_status() : '',
            'order_key_present' => $orderKey !== '',
            'order_key_matches' => $orderKeyMatches,
            'order_needs_payment' => $orderNeedsPayment,
            'nonce_present' => $nonceValue !== '',
            'nonce_valid' => $nonceValid,
            'is_subscription_order' => $isSubscriptionOrder,
            'is_change_payment_page' => $isChangePaymentPage,
            'posted_payment_method' => isset($_POST['payment_method']) && !is_array($_POST['payment_method'])
                ? sanitize_text_field(wp_unslash((string) $_POST['payment_method']))
                : '',
            'posted_wc_token_selector' => isset($_POST['wc-krepling-payment-token']) && !is_array($_POST['wc-krepling-payment-token'])
                ? sanitize_text_field(wp_unslash((string) $_POST['wc-krepling-payment-token']))
                : '',
            'posted_woocommerce_change_payment' => isset($_POST['woocommerce_change_payment']) && !is_array($_POST['woocommerce_change_payment'])
                ? absint(wp_unslash((string) $_POST['woocommerce_change_payment']))
                : 0,
            'has_woocommerce_pay_post' => $hasWooPayPost,
            'has_woocommerce_pay_nonce_post' => isset($_POST['woocommerce-pay-nonce']),
            'has_wcsnonce_post' => isset($_POST['_wcsnonce']),
        ]);
        // phpcs:enable WordPress.Security.NonceVerification.Missing
    }
}
add_action('wp', 'krepling_log_pay_action_preconditions', 19);

/**
 * Render the payment surface for the current checkout.
 *
 * @param callable|null $collect_summary Optional full-page summary receiver.
 */
function krepling_get_payment_markup( ?callable $collect_summary = null ): string {
    if (!function_exists('WC')) {
        return '';
    }

    $render_block_style_change_payment = function_exists('krepling_subscriptions_should_render_block_style_change_payment_ui') &&
        krepling_subscriptions_should_render_block_style_change_payment_ui();

    if (function_exists('krepling_checkout_debug_log')) {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Read-only request inspection for checkout debug logging.
        $requestMethod = isset($_SERVER['REQUEST_METHOD']) && !is_array($_SERVER['REQUEST_METHOD'])
            ? strtoupper(sanitize_text_field(wp_unslash((string) $_SERVER['REQUEST_METHOD'])))
            : '';
        $requestUri = isset($_SERVER['REQUEST_URI']) && !is_array($_SERVER['REQUEST_URI'])
            ? sanitize_text_field(wp_unslash((string) $_SERVER['REQUEST_URI']))
            : '';

        krepling_checkout_debug_log('payment_markup.render', [
            'request_method' => $requestMethod,
            'request_uri' => $requestUri,
            'is_checkout' => function_exists('is_checkout') ? (bool) is_checkout() : false,
            'is_checkout_pay_page' => function_exists('is_checkout_pay_page') ? (bool) is_checkout_pay_page() : false,
            'is_wc_endpoint_url' => function_exists('is_wc_endpoint_url') ? (bool) is_wc_endpoint_url() : false,
            'render_block_style_change_payment' => $render_block_style_change_payment,
            'posted_payment_method' => isset($_POST['payment_method']) && !is_array($_POST['payment_method'])
                ? sanitize_text_field(wp_unslash((string) $_POST['payment_method']))
                : '',
            'has_woocommerce_pay_post' => isset($_POST['woocommerce_pay']),
            'has_woocommerce_pay_nonce_post' => isset($_POST['woocommerce-pay-nonce']),
            'has_woocommerce_change_payment_post' => isset($_POST['woocommerce_change_payment']),
        ]);
        // phpcs:enable WordPress.Security.NonceVerification.Missing
    }

    if ( $render_block_style_change_payment ) {
        return krepling_get_subscription_change_payment_block_markup();
    }

    return function_exists( 'krepling_get_new_legacy_payment_markup' ) ? krepling_get_new_legacy_payment_markup( $collect_summary ) : '';
}

function krepling_get_subscription_change_payment_block_markup(array $args = [])
{
    $defaults = [
        'title' => __('Payment options', 'krepling-pay-for-woocommerce'),
        'description' => '',
    ];
    $args = wp_parse_args($args, $defaults);

    if (function_exists('krepling_checkout_debug_log')) {
        $payOrder = function_exists('krepling_subscriptions_get_current_pay_order')
            ? krepling_subscriptions_get_current_pay_order()
            : null;

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Read-only request inspection for checkout debug logging.
        krepling_checkout_debug_log('change_payment.block_markup.render', [
            'order_id' => $payOrder instanceof WC_Order ? $payOrder->get_id() : 0,
            'title' => sanitize_text_field((string) ($args['title'] ?? '')),
            'description_present' => !empty($args['description']),
            'has_woocommerce_pay_post' => isset($_POST['woocommerce_pay']),
            'has_woocommerce_pay_nonce_post' => isset($_POST['woocommerce-pay-nonce']),
            'has_woocommerce_change_payment_post' => isset($_POST['woocommerce_change_payment']),
            'posted_wc_token_selector' => isset($_POST['wc-krepling-payment-token']) && !is_array($_POST['wc-krepling-payment-token'])
                ? sanitize_text_field(wp_unslash((string) $_POST['wc-krepling-payment-token']))
                : '',
        ]);
        // phpcs:enable WordPress.Security.NonceVerification.Missing
    }

    ob_start();
    include KREPLING_PLUGIN_DIR . 'inc/partials/krepling-subscription-change-payment-block.php';
    return (string) ob_get_clean();
}

function krepling_get_guest_card_fields_markup(array $args = [])
{
    $defaults = [
        'context' => 'legacy',
        'title' => '',
    ];
    $args = wp_parse_args($args, $defaults);

    ob_start();
    include KREPLING_PLUGIN_DIR . 'inc/partials/krepling-guest-card-fields.php';
    return (string) ob_get_clean();
}

function krepling_get_powered_footer_markup(array $args = [])
{
    $defaults = [
        'context' => 'legacy',
        'include_id' => false,
        'class' => '',
    ];
    $args = wp_parse_args($args, $defaults);

    ob_start();
    include KREPLING_PLUGIN_DIR . 'inc/partials/krepling-powered-footer.php';
    return (string) ob_get_clean();
}

function krepling_get_block_checkout_fields_markup(array $args = [])
{
    $defaults = [
        'title' => __('Checkout Details', 'krepling-pay-for-woocommerce'),
    ];
    $args = wp_parse_args($args, $defaults);

    ob_start();
    include KREPLING_PLUGIN_DIR . 'inc/partials/krepling-block-checkout-fields.php';
    return (string) ob_get_clean();
}

/*
 * This action hook activate your payment gateway
 */
register_activation_hook(KREPLING_PLUGIN_FILE, 'krepling_method_activate');
register_deactivation_hook(KREPLING_PLUGIN_FILE, function () {
    // KRPL-809: stop the 15-minute portal refund check while the plugin is off.
    if (function_exists('wp_clear_scheduled_hook')) {
        wp_clear_scheduled_hook('krepling_portal_refund_sync');
    }
});

function krepling_method_activate()
{
    require_once KREPLING_PLUGIN_DIR . 'inc/class-krepling-gateway-bootstrap.php';
    Krepling_Gateway_Bootstrap::load_gateway_class();
}

/*
 * This action hook uninstall/delete your payment gateway
 */
register_uninstall_hook(KREPLING_PLUGIN_FILE, 'krepling_method_uninstall');

function krepling_method_uninstall()
{
    delete_option('woocommerce_krepling_settings');
    delete_option('woocommerce_krepling_logo');
    delete_transient('krepling_maps_script_url');
    // Kora's store-read caches and scope-upgrade marker (the plugin's runtime files aren't loaded on uninstall).
    require_once KREPLING_PLUGIN_DIR . 'inc/aria-cache.php';
    require_once KREPLING_PLUGIN_DIR . 'inc/aria-scope.php';
    krepling_aria_cache_forget_all();
    krepling_aria_scope_forget_upgrade();
}

/*
 * Declare compatibility with WooCommerce Cart & Checkout blocks.
 */

add_action('before_woocommerce_init', function () {
    if (!class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        return;
    }

    \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
        'custom_order_tables',
        KREPLING_PLUGIN_FILE,
        true
    );

    \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
        'cart_checkout_blocks',
        KREPLING_PLUGIN_FILE,
        true
    );
});

/*
 * Remove default place order button for Krepling payment method and apply validations
 */
add_filter('woocommerce_order_button_html', 'krepling_remove_place_order_button_for_specific_payments');
function krepling_remove_place_order_button_for_specific_payments($button)
{
    if (!function_exists('WC') || !WC() || !isset(WC()->session) || !is_object(WC()->session)) {
        return $button;
    }

    // Here define your targeted payment(s) method(s) in the array
    $targeted_payments_methods = array('krepling');
    $chosen_payment_method     = WC()->session->get('chosen_payment_method'); // The chosen payment

    $useStandardCheckout = function_exists('krepling_subscriptions_requires_standard_checkout_ui') &&
        krepling_subscriptions_requires_standard_checkout_ui();

    // For matched payment(s) method(s), we remove place order button (on checkout page)
    if (
        in_array($chosen_payment_method, $targeted_payments_methods, true) &&
        !(function_exists('is_wc_endpoint_url') && is_wc_endpoint_url()) &&
        !$useStandardCheckout
    ) {
        $requiredFieldChecks = [
            'billing_first_name' => [
                'getter' => 'get_billing_first_name',
                'message' => 'First name is required field',
            ],
            'billing_last_name' => [
                'getter' => 'get_billing_last_name',
                'message' => 'Last Name is a required field',
            ],
            'billing_country' => [
                'getter' => 'get_billing_country',
                'message' => 'Country is a required field',
            ],
            'billing_address_1' => [
                'getter' => 'get_billing_address_1',
                'message' => 'Street Address is a required field',
            ],
            'billing_city' => [
                'getter' => 'get_billing_city',
                'message' => 'Town / City is a required field',
            ],
            'billing_state' => [
                'getter' => 'get_billing_state',
                'message' => 'Province / State is a required field',
            ],
            'billing_postcode' => [
                'getter' => 'get_billing_postcode',
                'message' => 'Postcode / ZIP is a required field',
            ],
        ];
        $customer = null;

        if (function_exists('WC')) {
            $wc = WC();
            if ($wc && isset($wc->customer) && is_object($wc->customer)) {
                $customer = $wc->customer;
            }
        }

        $button = '';

        // Only check fields when an order is actually being submitted. This filter
        // also runs on every checkout render, where it showed "First name is
        // required field" before the shopper had typed anything.
        $isCheckoutSubmission = (function_exists('doing_action') && doing_action('woocommerce_checkout_process')) ||
            (isset($_REQUEST['wc-ajax']) && 'checkout' === sanitize_key(wp_unslash($_REQUEST['wc-ajax'])));
        if (!$isCheckoutSubmission) {
            return $button;
        }

        wc_clear_notices();

        foreach ($requiredFieldChecks as $requestKey => $fieldConfig) {
            $requestField = function_exists('krepling_request_checkout_field')
                ? krepling_request_checkout_field($requestKey)
                : ['present' => false, 'value' => ''];
            $value = $requestField['value'];

            if (
                !$requestField['present'] &&
                $customer &&
                method_exists($customer, $fieldConfig['getter'])
            ) {
                $value = trim((string) $customer->{$fieldConfig['getter']}());
            }

            if ($value === '' || $value === 'undefined') {
                wc_add_notice($fieldConfig['message'], 'error');
                break;
            }
        }
    }
    return $button;
}

add_action('template_redirect', 'krepling_redirect_pending_checkout_retry', 20);
function krepling_redirect_pending_checkout_retry()
{
    if (
        is_admin() ||
        wp_doing_ajax() ||
        (defined('REST_REQUEST') && REST_REQUEST) ||
        !function_exists('is_checkout') ||
        !is_checkout() ||
        is_wc_endpoint_url()
    ) {
        return;
    }

    $requestMethod = isset($_SERVER['REQUEST_METHOD']) && !is_array($_SERVER['REQUEST_METHOD'])
        ? strtoupper(sanitize_text_field(wp_unslash((string) $_SERVER['REQUEST_METHOD'])))
        : 'GET';

    if ('GET' !== $requestMethod) {
        return;
    }

    if (!function_exists('WC') || !WC()->cart || !WC()->cart->is_empty()) {
        return;
    }

    $pendingOrder = function_exists('krepling_get_current_pending_order')
        ? krepling_get_current_pending_order()
        : null;

    if (!($pendingOrder instanceof WC_Order)) {
        return;
    }

    $paymentUrl = $pendingOrder->get_checkout_payment_url();

    if (empty($paymentUrl)) {
        return;
    }

    if (function_exists('krepling_checkout_debug_log')) {
        krepling_checkout_debug_log('pending_checkout.redirect', [
            'order_id' => $pendingOrder->get_id(),
            'order_status' => $pendingOrder->get_status(),
            'target' => $paymentUrl,
        ]);
    }

    wp_safe_redirect($paymentUrl);
    exit;
}

/*
 * Update checkout on payment method change
 */
add_action('wp_enqueue_scripts', 'krepling_enqueue_checkout_payment_refresh_script');
function krepling_enqueue_checkout_payment_refresh_script()
{
    if (
        !function_exists('is_checkout') ||
        !is_checkout() ||
        (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url())
    ) {
        return;
    }

    wp_enqueue_script(
        'krepling-checkout-payment-refresh',
        KREPLING_PLUGIN_URL . 'assets/js/checkout-payment-refresh.js',
        ['jquery'],
        file_exists(KREPLING_PLUGIN_DIR . 'assets/js/checkout-payment-refresh.js')
            ? filemtime(KREPLING_PLUGIN_DIR . 'assets/js/checkout-payment-refresh.js')
            : KREPLING_PLUGIN_VERSION,
        true
    );
}

/**
 * Explain the two refund buttons on Krepling orders: "Refund via Krepling Pay" returns the money
 * (inc/refunds.php) and shows in the merchant portal; "Refund manually" only records it in
 * WooCommerce. A refund made in the portal is not copied back to the WooCommerce order.
 */
function krepling_admin_order_refund_notice($order_id)
{
    $order = function_exists('wc_get_order') ? wc_get_order($order_id) : null;
    if (!$order || $order->get_payment_method() !== 'krepling') {
        return;
    }
    ?>
    <tr>
        <td colspan="3" class="krepling-refund-note" style="padding-top:10px;color:#646970;text-align:right;">
            <?php echo esc_html__('"Refund via Krepling Pay" returns the money to the shopper\'s card and shows the refund in your Krepling merchant portal. "Refund manually" only records the refund in WooCommerce; it does not return any money. Refunds made in the Krepling merchant portal are not added to this order.', 'krepling-pay-for-woocommerce'); ?>
        </td>
    </tr>
    <?php
}
add_action('woocommerce_admin_order_totals_after_total', 'krepling_admin_order_refund_notice', 20);
