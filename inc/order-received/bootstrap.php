<?php
/**
 * Krepling Pay styled order-received (order confirmation) page.
 *
 * When the merchant opts in (gateway setting `order_received_page`) and an order
 * was paid with the Krepling gateway, the WooCommerce order-received page is
 * replaced with a self-contained, Krepling-branded "Payment complete" page that
 * reuses the checkout design language. Every other page — and every order paid
 * with another gateway — renders exactly as before: the takeover is gated and
 * defaults off, so it never affects the merchant's site otherwise.
 *
 * Mechanism: a late `template_include` filter. The order is resolved from the
 * endpoint query var and authorised the way WooCommerce authorises its own
 * order-received page: the order key must match, a registered customer's order
 * is only shown to that customer, and WooCommerce's email challenge is honoured
 * (when it applies, the native page renders and asks for the email).
 */

use Automattic\WooCommerce\Internal\Utilities\Users;

defined('ABSPATH') || exit;

if (!function_exists('krepling_order_received_can_view')) {
    /**
     * Whether the current visitor may see the branded page for this order.
     *
     * True only when the key matches, the order's customer (if any) is the
     * logged-in user (unless the store turns that check off with WooCommerce's
     * `woocommerce_order_received_verify_known_shoppers` filter), and
     * WooCommerce would not ask this visitor to confirm the order email.
     *
     * @param WC_Order $order     Order requested by the shopper.
     * @param string   $order_key Key supplied with the confirmation link.
     * @return bool
     */
    function krepling_order_received_can_view($order, $order_key)
    {
        $order_key = (string) $order_key;
        if ($order_key === '' || !hash_equals((string) $order->get_order_key(), $order_key)) {
            return false;
        }

        $customer_id = (int) $order->get_customer_id();
        $is_owner = $customer_id > 0 && get_current_user_id() === $customer_id;
        if ($customer_id > 0 && !$is_owner && apply_filters('woocommerce_order_received_verify_known_shoppers', true)) {
            return false;
        }

        // WooCommerce versions without the email challenge: only the logged-in owner
        // gets the branded page; guests fall back to the native template.
        if (!is_callable([Users::class, 'should_user_verify_order_email'])) {
            return $is_owner;
        }

        return !Users::should_user_verify_order_email($order->get_id(), null, 'order-received');
    }
}

if (!function_exists('krepling_order_received_resolve_order')) {
    /**
     * Resolve + authorise the order behind the current order-received request.
     *
     * Mirrors WooCommerce's own authorisation (see
     * krepling_order_received_can_view()). Returns a WC_Order or null.
     */
    function krepling_order_received_resolve_order()
    {
        if (!function_exists('is_wc_endpoint_url') || !is_wc_endpoint_url('order-received')) {
            return null;
        }

        global $wp;
        $order_id = isset($wp->query_vars['order-received'])
            ? absint($wp->query_vars['order-received'])
            : 0;

        if ($order_id < 1 || !function_exists('wc_get_order')) {
            return null;
        }

        $order = wc_get_order($order_id);
        if (!($order instanceof WC_Order)) {
            return null;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Order-received is a GET landing page; security is the order key, exactly as core WooCommerce does it.
        $order_key = isset($_GET['key'])
            ? sanitize_text_field(wp_unslash($_GET['key']))
            : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        return krepling_order_received_can_view($order, $order_key) ? $order : null;
    }
}

if (!function_exists('krepling_order_received_takeover_order')) {
    /**
     * The order to take over for, or null when the standard WooCommerce page
     * should render. Memoised — the gate runs on both enqueue and template_include.
     *
     * Conditions: feature enabled + paid with the Krepling gateway + a paid
     * (success) status. Non-success statuses fall through to WooCommerce.
     */
    function krepling_order_received_takeover_order()
    {
        static $resolved = false;
        static $order = null;

        if ($resolved) {
            return $order;
        }

        $resolved = true;
        $order = null;

        if (is_admin()) {
            return $order;
        }

        if (!function_exists('krepling_is_custom_order_received_enabled') || !krepling_is_custom_order_received_enabled()) {
            return $order;
        }

        $candidate = krepling_order_received_resolve_order();
        if (!($candidate instanceof WC_Order)) {
            return $order;
        }

        if ($candidate->get_payment_method() !== 'krepling') {
            return $order;
        }

        // Take over for the statuses we render a styled state for: paid (success),
        // plus pending / on-hold (processing) and failed. Any other status
        // (e.g. cancelled, refunded) keeps the default WooCommerce page.
        $paidStatuses = function_exists('wc_get_is_paid_statuses')
            ? wc_get_is_paid_statuses()
            : ['processing', 'completed'];
        $takeoverStatuses = array_merge($paidStatuses, ['pending', 'on-hold', 'failed']);

        if (!$candidate->has_status($takeoverStatuses)) {
            return $order;
        }

        if (!(bool) apply_filters('krepling_order_received_takeover', true, $candidate)) {
            return $order;
        }

        $order = $candidate;

        return $order;
    }
}

if (!function_exists('krepling_order_received_asset_version')) {
    /**
     * Cache-busting version for an order-received asset (filemtime, plugin fallback).
     */
    function krepling_order_received_asset_version($relativePath)
    {
        $fullPath = KREPLING_PLUGIN_DIR . ltrim((string) $relativePath, '/');

        return file_exists($fullPath)
            ? filemtime($fullPath)
            : KREPLING_PLUGIN_VERSION;
    }
}

if (!function_exists('krepling_order_received_enqueue_assets')) {
    /**
     * Register + enqueue the page stylesheet (with merchant colour vars) when the
     * takeover applies. Runs at wp_enqueue_scripts so the styles are printed by
     * the wp_head() call inside our template.
     */
    function krepling_order_received_enqueue_assets()
    {
        if (!krepling_order_received_takeover_order()) {
            return;
        }

        $stylePath = 'assets/css/order-received/order-received.css';
        wp_enqueue_style(
            'krepling-order-received',
            KREPLING_PLUGIN_URL . $stylePath,
            [],
            krepling_order_received_asset_version($stylePath)
        );

        // Merchant-configured colours (button/text/etc.) so the page honours the
        // same palette as the checkout.
        if (function_exists('krepling_get_dynamic_css_vars')) {
            wp_add_inline_style('krepling-order-received', krepling_get_dynamic_css_vars());
        }
    }

    add_action('wp_enqueue_scripts', 'krepling_order_received_enqueue_assets', 50);
}

if (!function_exists('krepling_order_received_template_include')) {
    /**
     * Swap in the standalone confirmation template when the takeover applies.
     */
    function krepling_order_received_template_include($template)
    {
        $order = krepling_order_received_takeover_order();
        if (!$order) {
            return $template;
        }

        $custom = KREPLING_PLUGIN_DIR . 'inc/order-received/templates/order-received.php';

        return file_exists($custom) ? $custom : $template;
    }

    add_filter('template_include', 'krepling_order_received_template_include', 99);
}
