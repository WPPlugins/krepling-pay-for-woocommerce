<?php
/**
 * Drawer checkout shell (native render).
 *
 * When the gateway's `checkout_display_mode` setting is `drawer`, this module
 * mounts a slide-in panel + scrim once in the site footer, site-wide. A buy /
 * checkout action opens the panel, which AJAX-renders the Krepling checkout
 * markup (krepling_get_payment_markup() — the same UI as the checkout page, with
 * NO surrounding WooCommerce billing/coupon/order-review chrome) into the panel.
 * The checkout's own MutationObserver (assets/js/legacy-checkout/index.js) then
 * auto-initialises it, so the entire payment/auth/hosted-fields flow is reused
 * unchanged. The card iframes only initialise once the drawer is opened.
 *
 * Scope: classic-checkout stores only (block stores are skipped). Triggers:
 * cart "Proceed to checkout", mini-cart checkout links, and a single-product
 * "Buy now" button.
 */

defined('ABSPATH') || exit;

if (!function_exists('krepling_drawer_checkout_checkout_uses_blocks')) {
    /**
     * Whether the store's checkout page is built with the WooCommerce checkout
     * block. The Krepling legacy checkout (and therefore this drawer) only
     * applies to the classic/shortcode checkout, so block stores are skipped.
     */
    function krepling_drawer_checkout_checkout_uses_blocks()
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

if (!function_exists('krepling_drawer_checkout_should_boot')) {
    /**
     * Whether the drawer shell should load on the current request.
     */
    function krepling_drawer_checkout_should_boot()
    {
        if (is_admin()) {
            return false;
        }

        if (!function_exists('krepling_is_gateway_frontend_available') || !krepling_is_gateway_frontend_available()) {
            return false;
        }

        if (!function_exists('krepling_get_checkout_display_mode') || krepling_get_checkout_display_mode() !== 'drawer') {
            return false;
        }

        // On the checkout page a subscription cart gets the full-page subscription
        // layout (WooCommerce form inside the full-page frame), not the drawer.
        if (function_exists('krepling_fullpage_checkout_is_standard_variant') && krepling_fullpage_checkout_is_standard_variant()) {
            return false;
        }

        // The drawer hosts the classic Krepling checkout; skip block stores.
        if (krepling_drawer_checkout_checkout_uses_blocks()) {
            return false;
        }

        // Available site-wide (product, shop, cart, home, mini-cart…) so the
        // drawer can be launched from anywhere. On the checkout page itself the
        // SAME drawer is used directly: it auto-opens and the inline gateway
        // panel is suppressed (see krepling_drawer_checkout_suppresses_inline()),
        // so there is one drawer, not a separate inline panel.
        return (bool) apply_filters('krepling_drawer_checkout_should_boot', true);
    }
}

if (!function_exists('krepling_drawer_checkout_suppresses_inline')) {
    /**
     * Whether to SUPPRESS the gateway's inline payment panel on the checkout page
     * so the auto-opened footer drawer is the single Krepling checkout surface.
     *
     * The checkout page reuses the exact site-wide drawer (footer-mounted, scrim,
     * AJAX-rendered) — auto-opened on load. WooCommerce would otherwise ALSO
     * render the panel inline via payment_fields(), producing two booted
     * `.kp-legacy-checkout` instances (duplicate element ids → hosted-field
     * double-mount). So payment_fields() renders nothing in this mode.
     *
     * Must also catch the order-review refresh (`wc-ajax=update_order_review`,
     * fired on load for shipping calc and re-rendering the payment section) where
     * is_checkout() is FALSE — otherwise the refresh re-introduces the inline
     * panel. Order-pay / order-received endpoints keep their normal inline render.
     */
    function krepling_drawer_checkout_suppresses_inline()
    {
        if (is_admin()) {
            return false;
        }

        if (!function_exists('krepling_is_gateway_frontend_available') || !krepling_is_gateway_frontend_available()) {
            return false;
        }

        if (!function_exists('krepling_get_checkout_display_mode') || krepling_get_checkout_display_mode() !== 'drawer') {
            return false;
        }

        if (krepling_drawer_checkout_checkout_uses_blocks()) {
            return false;
        }

        // Subscription orders use the WC-form-coupled standard-checkout path
        // (checkout-bridge → place_order), which the self-contained drawer
        // submission does not drive — keep the inline panel for those.
        if (function_exists('krepling_subscriptions_requires_standard_checkout_ui') && krepling_subscriptions_requires_standard_checkout_ui()) {
            return false;
        }

        $wcAjax = isset($_REQUEST['wc-ajax']) ? sanitize_key(wp_unslash($_REQUEST['wc-ajax'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display gate.
        $onReviewAjax = ($wcAjax === 'update_order_review');

        $onCheckoutPage = function_exists('is_checkout') && is_checkout()
            && !(function_exists('is_wc_endpoint_url') && (is_wc_endpoint_url('order-pay') || is_wc_endpoint_url('order-received')));

        if (!$onCheckoutPage && !$onReviewAjax) {
            return false;
        }

        return (bool) apply_filters('krepling_drawer_checkout_suppresses_inline', true);
    }
}

if (!function_exists('krepling_drawer_checkout_is_checkout_page')) {
    /**
     * Whether we are rendering the main checkout PAGE (not an AJAX refresh) in
     * drawer mode — used to auto-open the drawer + pass the cart URL to the JS.
     */
    function krepling_drawer_checkout_is_checkout_page()
    {
        return krepling_drawer_checkout_suppresses_inline()
            && function_exists('is_checkout') && is_checkout()
            && !(function_exists('is_wc_endpoint_url') && (is_wc_endpoint_url('order-pay') || is_wc_endpoint_url('order-received')));
    }
}

if (!function_exists('krepling_drawer_checkout_asset_version')) {
    /**
     * Cache-busting version for a drawer asset (filemtime, plugin version fallback).
     */
    function krepling_drawer_checkout_asset_version($relativePath)
    {
        $fullPath = KREPLING_PLUGIN_DIR . ltrim((string) $relativePath, '/');

        return file_exists($fullPath)
            ? filemtime($fullPath)
            : KREPLING_PLUGIN_VERSION;
    }
}

if (!function_exists('krepling_drawer_checkout_enqueue_assets')) {
    /**
     * Enqueue the drawer shell styles + controller and pass it its config.
     */
    function krepling_drawer_checkout_enqueue_assets()
    {
        if (!krepling_drawer_checkout_should_boot()) {
            return;
        }

        $stylePath = 'assets/css/drawer-checkout/drawer.css';
        wp_enqueue_style(
            'krepling-drawer-checkout',
            KREPLING_PLUGIN_URL . $stylePath,
            [],
            krepling_drawer_checkout_asset_version($stylePath)
        );

        $scriptPath = 'assets/js/drawer-checkout/drawer.js';
        wp_enqueue_script(
            'krepling-drawer-checkout',
            KREPLING_PLUGIN_URL . $scriptPath,
            [],
            krepling_drawer_checkout_asset_version($scriptPath),
            true
        );

        wp_localize_script(
            'krepling-drawer-checkout',
            'kreplingDrawerConfig',
            [
                'ajaxUrl'      => esc_url_raw(admin_url('admin-ajax.php')),
                'renderAction' => 'krepling_drawer_render',
                'renderNonce'  => wp_create_nonce('krepling_drawer_render'),
                // WooCommerce's own (validated) AJAX add-to-cart endpoint, used by
                // the "Buy now" button to add the product before opening the drawer.
                'addToCartUrl' => class_exists('WC_AJAX') ? esc_url_raw(WC_AJAX::get_endpoint('add_to_cart')) : '',
                // On the checkout page the SAME drawer is used directly: auto-open
                // on load (no trigger exists there). Closing just hides it; a
                // re-open button in the payment section brings it back.
                'checkout'     => krepling_drawer_checkout_is_checkout_page(),
            ]
        );

        // Load the Apple Pay engine so the drawer's express button works. The
        // drawer JS re-binds it after each AJAX render. Only when Apple Pay is
        // configured/available; the script itself still hides the button on
        // non-Apple devices.
        if (
            function_exists('krepling_is_apple_pay_frontend_available') &&
            krepling_is_apple_pay_frontend_available() &&
            function_exists('krepling_register_apple_pay_frontend_assets')
        ) {
            krepling_register_apple_pay_frontend_assets();
            wp_enqueue_script('krepling-apple-pay');
        }
    }

    add_action('wp_enqueue_scripts', 'krepling_drawer_checkout_enqueue_assets', 45);
}

if (!function_exists('krepling_drawer_checkout_ajax_render')) {
    /**
     * AJAX: render the Krepling checkout panel markup for the current cart.
     *
     * Returns just the `.kp-legacy-checkout` markup (no WooCommerce checkout
     * chrome). The drawer controller injects it; the checkout JS observer boots
     * it. Re-rendered on demand so it always reflects the live cart.
     */
    function krepling_drawer_checkout_ajax_render()
    {
        if (!check_ajax_referer('krepling_drawer_render', 'nonce', false)) {
            wp_send_json_error(['message' => 'invalid_nonce'], 403);
        }

        if (!function_exists('krepling_is_gateway_frontend_available') || !krepling_is_gateway_frontend_available()) {
            wp_send_json_error(['message' => 'unavailable'], 400);
        }

        if (!function_exists('krepling_get_payment_markup')) {
            wp_send_json_error(['message' => 'no_markup'], 400);
        }

        // A WooCommerce Subscriptions cart can only be placed through the WooCommerce
        // checkout form (that's where the subscription is created); the drawer's own
        // submission would take the money and create a plain order (MP-P-08). Send the
        // shopper to the checkout page, which renders the full-page subscription layout.
        if (function_exists('krepling_subscriptions_is_active') && krepling_subscriptions_is_active()
            && function_exists('krepling_subscriptions_cart_contains_subscription') && krepling_subscriptions_cart_contains_subscription()) {
            wp_send_json_success(['redirect' => wc_get_checkout_url()]);
        }

        // Recalculate cart totals so the order summary reflects current
        // shipping + tax. WooCommerce only produces a non-zero tax total when the
        // merchant has tax calculation enabled (and rates configured); otherwise
        // total_tax stays 0 and the summary simply omits the tax row.
        if (function_exists('WC') && WC()->cart && !WC()->cart->is_empty()) {
            WC()->cart->calculate_totals();
        }

        // Flag this as the drawer render so payment-shell.php emits the drawer-only
        // Apple Pay express block (the storefront classic checkout has its own
        // express surfaces, so the block must not appear there).
        $GLOBALS['krepling_drawer_render'] = true;
        $html = krepling_get_payment_markup();
        unset($GLOBALS['krepling_drawer_render']);

        wp_send_json_success(['html' => $html]);
    }

    add_action('wp_ajax_krepling_drawer_render', 'krepling_drawer_checkout_ajax_render');
    add_action('wp_ajax_nopriv_krepling_drawer_render', 'krepling_drawer_checkout_ajax_render');
}

if (!function_exists('krepling_drawer_checkout_should_show_buy_now')) {
    /**
     * Whether to render the "Buy now" button on the current single product page.
     */
    function krepling_drawer_checkout_should_show_buy_now()
    {
        if (is_admin()) {
            return false;
        }

        if (!function_exists('krepling_is_gateway_frontend_available') || !krepling_is_gateway_frontend_available()) {
            return false;
        }

        if (!function_exists('krepling_get_checkout_display_mode') || krepling_get_checkout_display_mode() !== 'drawer') {
            return false;
        }

        if (krepling_drawer_checkout_checkout_uses_blocks()) {
            return false;
        }

        if (!function_exists('is_product') || !is_product()) {
            return false;
        }

        $product = function_exists('wc_get_product') ? wc_get_product(get_the_ID()) : null;
        if (!($product instanceof WC_Product) || !$product->is_purchasable() || !$product->is_in_stock()) {
            return false;
        }

        return (bool) apply_filters('krepling_drawer_show_buy_now', true, $product);
    }
}

if (!function_exists('krepling_drawer_checkout_render_buy_now_button')) {
    /**
     * Render a "Buy now" button inside the single-product add-to-cart form.
     *
     * Placed after the Add-to-cart button so it shares the product form
     * (quantity + variation fields). The drawer controller adds the product via
     * WooCommerce's AJAX endpoint, then opens the checkout drawer.
     */
    function krepling_drawer_checkout_render_buy_now_button()
    {
        if (!krepling_drawer_checkout_should_show_buy_now()) {
            return;
        }

        $product = wc_get_product(get_the_ID());
        $label = apply_filters('krepling_drawer_buy_now_label', __('Buy now', 'krepling-pay-for-woocommerce'), $product);
        // Variable products: gate the button until a variation is chosen, the
        // same way WooCommerce gates its own add-to-cart button.
        $needsVariation = $product->is_type('variable');
        ?>
        <button
            type="button"
            class="button kp-buy-now"
            data-kp-buy-now
            data-product-id="<?php echo esc_attr((string) $product->get_id()); ?>"
            <?php if ($needsVariation) : ?>data-kp-needs-variation="1" disabled<?php endif; ?>
        ><?php echo esc_html($label); ?></button>
        <?php
    }

    add_action('woocommerce_after_add_to_cart_button', 'krepling_drawer_checkout_render_buy_now_button', 20);
}

if (!function_exists('krepling_drawer_checkout_shell_html')) {
    /**
     * Build the `.kp-drawer` shell (footer-mounted, empty mount the controller
     * fills with AJAX-rendered checkout markup, opened from a trigger or
     * auto-opened on the checkout page).
     *
     * @return string Shell HTML.
     */
    function krepling_drawer_checkout_shell_html()
    {
        ob_start();
        /* --kp-button-color also lives on the AJAX-mounted .kp-legacy-checkout
         * root deeper inside .kp-drawer__mount, but the drawer's own chrome
         * (the close button in .kp-drawer__bar) is a sibling branch of that
         * mount point, so it can't see a var set only there — redeclare it
         * here too so drawer-chrome elements can pick up the merchant's
         * configured accent color instead of falling back to the default. */
        $kpDrawerAccent = sanitize_hex_color((string) (get_option('woocommerce_krepling_settings', [])['plugin-btn-color'] ?? '')) ?: '#8e00e9';
        ?>
        <aside
            class="kp-drawer"
            data-kp-drawer
            role="dialog"
            aria-modal="true"
            aria-hidden="true"
            aria-label="<?php esc_attr_e('Checkout', 'krepling-pay-for-woocommerce'); ?>"
            style="--kp-button-color: <?php echo esc_attr($kpDrawerAccent); ?>;"
        >
            <div class="kp-drawer__bar">
                <span class="kp-drawer__handle" aria-hidden="true"></span>
                <button
                    type="button"
                    class="kp-drawer__close"
                    data-kp-drawer-close
                    aria-label="<?php esc_attr_e('Close checkout', 'krepling-pay-for-woocommerce'); ?>"
                >&#10005;</button>
            </div>
            <div class="kp-drawer__body">
                <div class="kp-drawer__loader" data-kp-drawer-loader aria-hidden="true">
                    <span class="kp-drawer__spinner"></span>
                </div>
                <div class="kp-drawer__mount" data-kp-drawer-mount></div>
            </div>
            <div class="kp-drawer__foot" data-kp-drawer-foot></div>

            <div class="kp-drawer__picker" data-kp-country-picker aria-hidden="true">
                <div class="kp-drawer__picker-top">
                    <button
                        type="button"
                        class="kp-drawer__picker-back"
                        data-kp-country-picker-close
                        aria-label="<?php esc_attr_e('Back', 'krepling-pay-for-woocommerce'); ?>"
                    >&#8592;</button>
                    <span class="kp-drawer__picker-title"><?php esc_html_e('Select country', 'krepling-pay-for-woocommerce'); ?></span>
                </div>
                <div class="kp-drawer__picker-search">
                    <input
                        type="text"
                        class="kp-drawer__picker-search-input"
                        data-kp-country-picker-search
                        autocomplete="off"
                        placeholder="<?php esc_attr_e('Search country or code', 'krepling-pay-for-woocommerce'); ?>"
                    >
                </div>
                <div class="kp-drawer__picker-list" data-kp-country-picker-list></div>
            </div>
        </aside>
        <?php
        return (string) ob_get_clean();
    }
}

if (!function_exists('krepling_drawer_checkout_reopen_button_html')) {
    /**
     * The "(re)open the drawer" button rendered in the payment section in place of
     * the suppressed inline panel. The drawer auto-opens on load; if the shopper
     * closes it they stay on the checkout page and this button reopens it (with
     * their entered data intact — the panel is hidden, not destroyed).
     */
    function krepling_drawer_checkout_reopen_button_html()
    {
        ob_start();
        ?>
        <button type="button" class="kp-drawer-reopen" data-kp-drawer-open>
            <span class="kp-drawer-reopen__lock" aria-hidden="true">&#128274;</span>
            <?php esc_html_e('Continue to secure checkout', 'krepling-pay-for-woocommerce'); ?>
        </button>
        <?php
        return (string) ob_get_clean();
    }
}

if (!function_exists('krepling_drawer_checkout_filter_inline_markup')) {
    /**
     * Filter the gateway's inline payment-panel markup on the checkout page
     * (drawer mode): replace the panel with a button that (re)opens the footer
     * drawer, so the auto-opened drawer is the single Krepling checkout surface
     * (avoids two booted `.kp-legacy-checkout`) while still giving the shopper a
     * way back in if they close it. Called from the gateway's payment_fields().
     *
     * @param string $markup Panel markup from krepling_get_payment_markup().
     * @return string The reopen button when suppressed, else the original markup.
     */
    function krepling_drawer_checkout_filter_inline_markup($markup)
    {
        return krepling_drawer_checkout_suppresses_inline()
            ? krepling_drawer_checkout_reopen_button_html()
            : $markup;
    }
}

if (!function_exists('krepling_drawer_checkout_render_markup')) {
    /**
     * Mount the drawer panel + scrim once in the footer. The panel body is an
     * empty mount the controller fills with AJAX-rendered checkout markup.
     */
    function krepling_drawer_checkout_render_markup()
    {
        if (!krepling_drawer_checkout_should_boot()) {
            return;
        }

        echo '<div class="kp-drawer-scrim" data-kp-drawer-scrim></div>';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Shell markup assembled by internal helper.
        echo krepling_drawer_checkout_shell_html();
    }

    add_action('wp_footer', 'krepling_drawer_checkout_render_markup', 20);
}
