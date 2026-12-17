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
 * Scope: classic-checkout stores only (block stores skipped). Order-pay /
 * order-received endpoints are untouched.
 *
 * Subscription carts (WooCommerce Subscriptions) must be placed through the real
 * WooCommerce checkout form, because that's where Subscriptions creates the
 * subscription. For those the page uses the "standard" variant: the same topbar
 * and two-column frame, with the WooCommerce form rendered inside it (customer
 * fields kept in the form but hidden, since the Krepling panel fills them in), the
 * order review on the left and the Krepling panel + Place order on the right.
 * See krepling_fullpage_checkout_is_standard_variant() (KRPL-454).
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
        $mode = function_exists('krepling_get_checkout_display_mode') ? krepling_get_checkout_display_mode() : '';
        $modeIsFullPage = $mode === 'full_page';
        $isHostedRequest = function_exists('krepling_hosted_checkout_is_request') && krepling_hosted_checkout_is_request();
        // Hosted mode doesn't redirect subscription carts out (see hosted-checkout.php),
        // so they get the full page in place on the merchant's own domain.
        $isHostedSubscription = $mode === 'hosted' && krepling_fullpage_checkout_requires_standard_form();
        // Drawer mode can't place a subscription cart either (the drawer submits on its
        // own); on the checkout page those carts get the same full-page layout (MP-P-08).
        $isDrawerSubscription = $mode === 'drawer' && krepling_fullpage_checkout_requires_standard_form();
        // Something else may require the full page whatever the mode (Checkout Studio: a live publication renders
        // the checkout page as the full page, inc/checkout-studio/render.php).
        $isForced = (bool) apply_filters('krepling_fullpage_checkout_forced', false);
        if (!$modeIsFullPage && !$isHostedRequest && !$isHostedSubscription && !$isDrawerSubscription && !$isForced) {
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

        // Subscription orders use the WC-form-coupled standard-checkout path; they get
        // the standard variant (the real WooCommerce form inside the full-page frame).
        // The filter lets a store fall back to its theme's checkout for those.
        if (krepling_fullpage_checkout_requires_standard_form()) {
            return (bool) apply_filters('krepling_fullpage_checkout_standard_variant', true)
                && (bool) apply_filters('krepling_fullpage_checkout_active', true);
        }

        return (bool) apply_filters('krepling_fullpage_checkout_active', true);
    }
}

if (!function_exists('krepling_fullpage_checkout_requires_standard_form')) {
    /**
     * Whether this checkout must be placed through the WooCommerce form (a cart with
     * a WooCommerce Subscriptions product, or a subscription payment change).
     */
    function krepling_fullpage_checkout_requires_standard_form()
    {
        return function_exists('krepling_subscriptions_requires_standard_checkout_ui')
            && krepling_subscriptions_requires_standard_checkout_ui();
    }
}

if (!function_exists('krepling_fullpage_checkout_is_standard_variant')) {
    /**
     * Whether the full page renders the standard variant (WooCommerce form inside the
     * full-page frame) instead of the self-contained Krepling form.
     */
    function krepling_fullpage_checkout_is_standard_variant()
    {
        return krepling_fullpage_checkout_active() && krepling_fullpage_checkout_requires_standard_form();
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

        // Standard variant: the frame (topbar, shell) plus the layer that lays the
        // WooCommerce form out in two columns. The Krepling panel inside the form is
        // the classic one, driven by the legacy-checkout assets, so fullpage.js (which
        // relocates the self-contained form's pieces) and the drawer styles stay off.
        if (krepling_fullpage_checkout_requires_standard_form()) {
            $fpStyle = 'assets/css/fullpage-checkout/fullpage.css';
            wp_enqueue_style(
                'krepling-fullpage-checkout',
                KREPLING_PLUGIN_URL . $fpStyle,
                [],
                krepling_fullpage_checkout_asset_version($fpStyle)
            );
            $stdStyle = 'assets/css/fullpage-checkout/fullpage-standard.css';
            wp_enqueue_style(
                'krepling-fullpage-checkout-standard',
                KREPLING_PLUGIN_URL . $stdStyle,
                ['krepling-fullpage-checkout'],
                krepling_fullpage_checkout_asset_version($stdStyle)
            );
            // Place order takes the Checkout Builder button colour.
            $settings = get_option('woocommerce_krepling_settings', []);
            $buttonColor = sanitize_hex_color((string) ($settings['plugin-btn-color'] ?? ''));
            if ($buttonColor) {
                wp_add_inline_style('krepling-fullpage-checkout-standard', '.kp-fullpage-std{--kp-fp-btn:' . $buttonColor . '}');
            }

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

/*
 * Checkout Builder settings on the standard variant (WooCommerce Subscriptions
 * carts, KRPL-454). The Krepling panel itself reads the builder settings in
 * payment-shell.php; these cover the parts that live in WooCommerce's form: the
 * order review (product images), required address fields (hide address), the gift
 * choice, and a fallback when WooCommerce rejects a field the page doesn't show.
 */

if (!function_exists('krepling_fullpage_standard_request_context')) {
    /**
     * Whether this request renders or submits the standard-variant checkout: the
     * checkout page itself, or WooCommerce's update_order_review / checkout AJAX
     * calls (is_checkout() is false there) for a full-page or hosted store whose
     * cart holds a WooCommerce Subscriptions product.
     */
    function krepling_fullpage_standard_request_context()
    {
        if (is_admin() && !wp_doing_ajax()) {
            return false;
        }

        $mode = function_exists('krepling_get_checkout_display_mode') ? krepling_get_checkout_display_mode() : '';
        if (!in_array($mode, ['full_page', 'hosted', 'drawer'], true)) {
            return false;
        }

        if (!function_exists('krepling_subscriptions_is_active') || !krepling_subscriptions_is_active()
            || !function_exists('krepling_subscriptions_cart_contains_subscription')
            || !krepling_subscriptions_cart_contains_subscription()) {
            return false;
        }

        if (krepling_fullpage_checkout_checkout_uses_blocks()) {
            return false;
        }

        $wcAjax = isset($_REQUEST['wc-ajax']) ? sanitize_key(wp_unslash($_REQUEST['wc-ajax'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only context check.
        if (in_array($wcAjax, ['update_order_review', 'checkout'], true)) {
            return (bool) apply_filters('krepling_fullpage_checkout_standard_variant', true);
        }

        return function_exists('is_checkout') && is_checkout()
            && !(function_exists('is_wc_endpoint_url') && is_wc_endpoint_url())
            && (bool) apply_filters('krepling_fullpage_checkout_standard_variant', true);
    }
}

if (!function_exists('krepling_fullpage_standard_review_thumbnail')) {
    /**
     * Builder "large product images": show each product's image in the order review.
     */
    function krepling_fullpage_standard_review_thumbnail($name, $cartItem, $cartItemKey)
    {
        $wcAjax = isset($_REQUEST['wc-ajax']) ? sanitize_key(wp_unslash($_REQUEST['wc-ajax'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only context check.
        $inReview = (function_exists('is_checkout') && is_checkout()) || $wcAjax === 'update_order_review';
        if (!$inReview || !krepling_fullpage_standard_request_context()) {
            return $name;
        }

        $settings = get_option('woocommerce_krepling_settings', []);
        if (($settings['product_image_style'] ?? 'none') !== 'large') {
            return $name;
        }

        $product = isset($cartItem['data']) ? $cartItem['data'] : null;
        if (!$product || !is_callable([$product, 'get_image'])) {
            return $name;
        }

        return '<span class="kp-fp-std-thumb">' . $product->get_image('woocommerce_thumbnail') . '</span>' . $name;
    }

    add_filter('woocommerce_cart_item_name', 'krepling_fullpage_standard_review_thumbnail', 20, 3);
}

if (!function_exists('krepling_fullpage_standard_checkout_fields')) {
    /**
     * Builder "hide address": the panel collects no address, so WooCommerce mustn't
     * require the (hidden) address fields either.
     */
    function krepling_fullpage_standard_checkout_fields($fields)
    {
        $settings = get_option('woocommerce_krepling_settings', []);
        if (($settings['hide_Address'] ?? '') !== 'yes' || !krepling_fullpage_standard_request_context()) {
            return $fields;
        }

        foreach (['billing', 'shipping'] as $group) {
            foreach (['address_1', 'city', 'state', 'postcode'] as $key) {
                if (isset($fields[$group][$group . '_' . $key])) {
                    $fields[$group][$group . '_' . $key]['required'] = false;
                }
            }
        }

        return $fields;
    }

    add_filter('woocommerce_checkout_fields', 'krepling_fullpage_standard_checkout_fields', 20);
}

if (!function_exists('krepling_checkout_save_gift_choice')) {
    /**
     * Builder "gift" nudge on WooCommerce-form checkouts: the checkbox is part of the
     * form, so keep it on the order (meta + a note the merchant sees).
     */
    function krepling_checkout_save_gift_choice($order, $data)
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the checkout nonce before creating the order.
        if (empty($_POST['kp_order_is_gift']) || !($order instanceof WC_Order) || $order->get_payment_method() !== 'krepling') {
            return;
        }

        $order->update_meta_data('_krepling_is_gift', 'yes');
    }

    add_action('woocommerce_checkout_create_order', 'krepling_checkout_save_gift_choice', 20, 2);

    function krepling_checkout_note_gift_choice($order)
    {
        if ($order instanceof WC_Order && $order->get_meta('_krepling_is_gift') === 'yes') {
            $order->add_order_note(__('The customer marked this order as a gift.', 'krepling-pay-for-woocommerce'));
        }
    }

    add_action('woocommerce_checkout_order_created', 'krepling_checkout_note_gift_choice', 20);
}

if (!function_exists('krepling_fullpage_standard_field_fallback_script')) {
    /**
     * If WooCommerce rejects a field this page keeps hidden (e.g. one another plugin
     * added and made required), show WooCommerce's own fields so the shopper can fix
     * it instead of being stuck.
     */
    function krepling_fullpage_standard_field_fallback_script()
    {
        if (!function_exists('krepling_fullpage_checkout_is_standard_variant') || !krepling_fullpage_checkout_is_standard_variant()) {
            return;
        }

        wp_add_inline_script('wc-checkout', <<<'JS'
jQuery(function ($) {
    $(document.body).on('checkout_error', function () {
        var details = document.getElementById('customer_details');
        if (!details) { return; }
        var hiddenFieldFailed = $('.woocommerce-error li[data-id]').toArray().some(function (li) {
            var id = li.getAttribute('data-id');
            return id && details.querySelector('#' + CSS.escape(id) + ', [name="' + id.replace(/"/g, '') + '"]');
        });
        if (hiddenFieldFailed) {
            document.body.classList.add('kp-fullpage-std-show-fields');
        }
    });
});
JS
        );
    }

    add_action('wp_enqueue_scripts', 'krepling_fullpage_standard_field_fallback_script', 50);
}
