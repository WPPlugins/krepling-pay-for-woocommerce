<?php
/**
 * Checkout Studio on the order: the delivery-instructions note and the thank-you copy.
 *
 * - The delivery-instructions field (components.php) is sent by payments.js as `kp_customer_note` with the Krepling
 *   payment request (nonce-checked by the dispatcher). When the order is prepared (krepling_checkout_order_prepared)
 *   it is saved as the WooCommerce customer note, the field WooCommerce's own "Order notes" fills, so it shows in
 *   the order screen and the emails. Only while the live publication has a visible delivery-instructions row.
 * - thankYou (heading, message, Continue shopping → the shop page) replaces the success copy of the plugin's own
 *   order-received page (inc/order-received, when the merchant has it on) while a publication is live.
 */

defined('ABSPATH') || exit;

if (!defined('KREPLING_CHECKOUT_STUDIO_NOTE_MAX')) {
    define('KREPLING_CHECKOUT_STUDIO_NOTE_MAX', 500);
}

if (!function_exists('krepling_checkout_studio_clean_note')) {
	/**
	 * Sanitize and limit the delivery note to 500 characters.
	 *
	 * @param string $raw Posted note.
	 */
    function krepling_checkout_studio_clean_note(string $raw): string
    {
        $note = trim(sanitize_textarea_field($raw));

        return function_exists('mb_substr')
            ? mb_substr($note, 0, KREPLING_CHECKOUT_STUDIO_NOTE_MAX, 'UTF-8')
            : substr($note, 0, KREPLING_CHECKOUT_STUDIO_NOTE_MAX);
    }
}

if (!function_exists('krepling_checkout_studio_save_customer_note')) {
    /** Action krepling_checkout_order_prepared: keep the shopper's delivery instructions as the customer note. */
    function krepling_checkout_studio_save_customer_note(mixed $order): void
    {
        if (!($order instanceof WC_Order) || !function_exists('krepling_request_raw_string')) {
            return;
        }
        $document = krepling_checkout_studio_stored_document();
        $row      = $document !== null ? krepling_checkout_studio_row($document, 'delivery-instructions') : null;
        if ($row === null || !$row['visible']) {
            return;
        }
        $note = krepling_checkout_studio_clean_note(krepling_request_raw_string('kp_customer_note'));
        if ($note === '' || $order->get_customer_note() === $note) {
            return;
        }
        $order->set_customer_note($note);
        $order->save();
    }
}

if (!function_exists('krepling_checkout_studio_order_received_copy')) {
    /**
     * Filter krepling_order_received_copy: on the success state, the publication's thank-you heading and message, and
     * the Continue shopping button (or none). Reads the stored copy (the order-received page never fetches).
     */
    function krepling_checkout_studio_order_received_copy(mixed $copy, string $state): mixed
    {
        if (!is_array($copy) || 'success' !== $state) {
            return $copy;
        }
        $document = krepling_checkout_studio_stored_document();
        if (null === $document) {
            return $copy;
        }
        $thankYou          = $document['thankYou'];
        $copy['title']     = $thankYou['heading'];
        $copy['subtitle']  = $thankYou['message'];
        $copy['show_cta']  = (bool) $thankYou['continueShopping'];
        $copy['cta_label'] = __('Continue shopping', 'krepling-pay-for-woocommerce');
        $shop              = function_exists('wc_get_page_permalink') ? wc_get_page_permalink('shop') : '';
        $copy['cta_url']   = $shop ? $shop : home_url('/');

        return $copy;
    }
}
