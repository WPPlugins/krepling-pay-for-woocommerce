<?php
/**
 * Full-page checkout (native render, two-column).
 *
 * When the gateway's `checkout_display_mode` setting is `full_page`, this module
 * takes over the classic checkout PAGE with a standalone, de-chromed two-column
 * layout: order summary on the LEFT, the Krepling checkout form on the RIGHT.
 *
 * It deliberately reuses the EXACT same component stack as the drawer: the form
 * column is `krepling_get_payment_markup()` rendered inside a `.kp-drawer
 * .kp-fullpage` container, so every drawer style / animation / behaviour (auth
 * tabs, contact + card collapse, create-account, hosted fields, Apple Pay
 * express) is inherited unchanged. `.kp-fullpage` only re-lays-out the shell
 * (static two-column page instead of a slide-in panel). A small controller
 * (assets/js/fullpage-checkout/fullpage.js) relocates the summary into the left
 * column and reuses the drawer's tab / express wiring.
 *
 * Scope: classic-checkout stores only (block stores skipped). Subscriptions keep
 * the standard WooCommerce checkout (their place_order path is WC-form-coupled),
 * exactly as the drawer does. Order-pay / order-received endpoints are untouched.
 */

defined('ABSPATH') || exit;

if (!function_exists('krepling_fullpage_checkout_checkout_uses_blocks')) {
    /**
     * Whether the store's checkout page is the WooCommerce checkout block. The
     * Krepling legacy checkout only applies to the classic/shortcode checkout.
     */
    function krepling_fullpage_checkout_checkout_uses_blocks()
    {
        if (!function_exists('wc_get_page_id') || !function_exists('has_block')) {
            return false;
        }

        $checkoutPageId = wc_get_page_id('checkout');
        if ($checkoutPageId < 1) {
            return false;
        }

        $page = get_post($checkoutPageId);

        return $page instanceof WP_Post && has_block('woocommerce/checkout', $page);
    }
}

if (!function_exists('krepling_fullpage_checkout_active')) {
    /**
     * Whether the full-page checkout takeover applies to the current request.
     * Memoised — the gate runs on both wp_enqueue_scripts and template_include.
     */
    function krepling_fullpage_checkout_active()
    {
        static $active = null;
        if ($active !== null) {
            return $active;
        }

        $active = krepling_fullpage_checkout_compute_active();

        return $active;
    }

    /**
     * Uncached gate computation.
     */
    function krepling_fullpage_checkout_compute_active()
    {
        if (is_admin()) {
            return false;
        }

        if (!function_exists('krepling_is_gateway_frontend_available') || !krepling_is_gateway_frontend_available()) {
            return false;
        }

        // 'full_page' mode renders this in place on the merchant's own
        // domain; 'hosted' mode never renders it there (hosted-checkout.php
        // redirects out instead) but DOES need it once the shopper lands on
        // KREPLING_HOSTED_CHECKOUT_DOMAIN — same template, no page to slide
        // a drawer over on a dedicated checkout-only domain.
        $modeIsFullPage = function_exists('krepling_get_checkout_display_mode') && krepling_get_checkout_display_mode() === 'full_page';
        $isHostedRequest = function_exists('krepling_hosted_checkout_is_request') && krepling_hosted_checkout_is_request();
        if (!$modeIsFullPage && !$isHostedRequest) {
            return false;
        }

        if (krepling_fullpage_checkout_checkout_uses_blocks()) {
            return false;
        }

        // Only the main checkout PAGE — never order-pay / order-received.
        $isCheckout = function_exists('is_checkout') && is_checkout()
            && !(function_exists('is_wc_endpoint_url') && (is_wc_endpoint_url('order-pay') || is_wc_endpoint_url('order-received')));
        if (!$isCheckout) {
            return false;
        }

        // Subscription orders use the WC-form-coupled standard-checkout path; keep
        // the native WooCommerce checkout for those (same as the drawer).
        if (function_exists('krepling_subscriptions_requires_standard_checkout_ui') && krepling_subscriptions_requires_standard_checkout_ui()) {
            return false;
        }

        return (bool) apply_filters('krepling_fullpage_checkout_active', true);
    }
}

if (!function_exists('krepling_fullpage_checkout_asset_version')) {
    /**
     * Cache-busting version for a full-page asset (filemtime, plugin version fallback).
     */
    function krepling_fullpage_checkout_asset_version($relativePath)
    {
        $fullPath = KREPLING_PLUGIN_DIR . ltrim((string) $relativePath, '/');

        return file_exists($fullPath)
            ? filemtime($fullPath)
            : KREPLING_PLUGIN_VERSION;
    }
}

if (!function_exists('krepling_fullpage_checkout_enqueue_assets')) {
    /**
     * Enqueue the drawer component styles (reused) + the full-page layout layer +
     * the full-page controller. Runs at wp_enqueue_scripts; the legacy-checkout
     * assets are enqueued separately on is_checkout(), so they're already present.
     */
    function krepling_fullpage_checkout_enqueue_assets()
    {
        if (!krepling_fullpage_checkout_active()) {
            return;
        }

        // Reuse the drawer component/animation styling (everything is scoped
        // `.kp-drawer …`, and the full-page container carries that class).
        $drawerStyle = 'assets/css/drawer-checkout/drawer.css';
        wp_enqueue_style(
            'krepling-drawer-checkout',
            KREPLING_PLUGIN_URL . $drawerStyle,
            [],
            krepling_fullpage_checkout_asset_version($drawerStyle)
        );

        // Full-page layout layer (two-column grid + topbar; neutralises the
        // drawer's slide-in positioning). Depends on drawer.css so it loads after.
        $fpStyle = 'assets/css/fullpage-checkout/fullpage.css';
        wp_enqueue_style(
            'krepling-fullpage-checkout',
            KREPLING_PLUGIN_URL . $fpStyle,
            ['krepling-drawer-checkout'],
            krepling_fullpage_checkout_asset_version($fpStyle)
        );

        $fpScript = 'assets/js/fullpage-checkout/fullpage.js';
        wp_enqueue_script(
            'krepling-fullpage-checkout',
            KREPLING_PLUGIN_URL . $fpScript,
            [],
            krepling_fullpage_checkout_asset_version($fpScript),
            true
        );

        // Apple Pay engine for the express button (revealed only on capable
        // devices, same as the drawer).
        if (
            function_exists('krepling_is_apple_pay_frontend_available') &&
            krepling_is_apple_pay_frontend_available() &&
            function_exists('krepling_register_apple_pay_frontend_assets')
        ) {
            krepling_register_apple_pay_frontend_assets();
            wp_enqueue_script('krepling-apple-pay');
        }
    }

    add_action('wp_enqueue_scripts', 'krepling_fullpage_checkout_enqueue_assets', 45);
}

if (!function_exists('krepling_fullpage_checkout_template_include')) {
    /**
     * Replace the checkout page template with the standalone full-page layout.
     * Late priority so it wins over the theme/WooCommerce checkout template.
     */
    function krepling_fullpage_checkout_template_include($template)
    {
        if (!krepling_fullpage_checkout_active()) {
            return $template;
        }

        $custom = KREPLING_PLUGIN_DIR . 'inc/fullpage-checkout/templates/fullpage-checkout.php';

        return file_exists($custom) ? $custom : $template;
    }

    add_filter('template_include', 'krepling_fullpage_checkout_template_include', 99);
}
