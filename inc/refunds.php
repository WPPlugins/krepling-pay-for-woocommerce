<?php
/**
 * WooCommerce → Refund via Krepling.
 *
 * WooCommerce saves the refund row, then asks the gateway (WC_Krepling_Gateway::process_refund).
 * The refund goes to krepling-services POST /checkout/refund, which refunds the order's payment
 * in the PCI gateway (the same refund the merchant portal makes), so it is recorded on the
 * payment and shows in the portal. Returning a WP_Error makes WooCommerce delete the refund row
 * and show the message: nothing is marked refunded unless Krepling refunded it.
 */

defined('ABSPATH') || exit;

if (!function_exists('krepling_refund_amount_minor')) {
    function krepling_refund_amount_minor($amount)
    {
        if ($amount === null || $amount === '' || !is_numeric($amount)) {
            return 0;
        }

        return (int) round(((float) $amount) * 100);
    }
}

if (!function_exists('krepling_refund_latest_refund_id')) {
    /** The refund row WooCommerce just saved for this order (newest first). */
    function krepling_refund_latest_refund_id($orderId)
    {
        if (!function_exists('wc_get_orders')) {
            return 0;
        }

        $ids = wc_get_orders([
            'type' => 'shop_order_refund',
            'parent' => absint($orderId),
            'limit' => 1,
            'orderby' => 'ID',
            'order' => 'DESC',
            'return' => 'ids',
        ]);

        return !empty($ids) ? absint(is_object($ids[0]) ? $ids[0]->get_id() : $ids[0]) : 0;
    }
}

if (!function_exists('krepling_refund_idempotency_key')) {
    /**
     * One key per WooCommerce refund row: a repeat of the same request can't refund twice,
     * and a new refund (new row) is a new refund. The site hash keeps two stores of one
     * merchant apart.
     */
    function krepling_refund_idempotency_key($order, $refundId = 0)
    {
        $site = substr(md5((string) home_url('/')), 0, 10);
        $orderId = absint($order->get_id());
        $refundId = absint($refundId);

        if ($refundId > 0) {
            return sprintf('woo-%s-%d-r%d', $site, $orderId, $refundId);
        }

        return sprintf('woo-%s-%d-%s', $site, $orderId, function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : uniqid('', true));
    }
}

if (!function_exists('krepling_refund_payment_id_from_order')) {
    /** The order's transaction id when it is a Krepling payment id (a UUID). */
    function krepling_refund_payment_id_from_order($order)
    {
        $transactionId = trim((string) $order->get_transaction_id());

        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $transactionId)
            ? strtolower($transactionId)
            : '';
    }
}

if (!function_exists('krepling_refund_card_label')) {
    function krepling_refund_card_label($brand, $last4)
    {
        $brand = trim((string) $brand);
        $last4 = preg_replace('/\D/', '', (string) $last4);
        $names = [
            'visa' => 'Visa',
            'mastercard' => 'Mastercard',
            'mc' => 'Mastercard',
            'amex' => 'American Express',
            'americanexpress' => 'American Express',
            'discover' => 'Discover',
            'jcb' => 'JCB',
            'dinersclub' => 'Diners Club',
            'diners' => 'Diners Club',
        ];
        $key = strtolower(preg_replace('/[^a-z]/i', '', $brand));
        $label = $names[$key] ?? ($brand !== '' ? ucwords(strtolower($brand)) : 'card');

        return strlen($last4) === 4 ? $label . ' ending in ' . $last4 : $label;
    }
}

if (!function_exists('krepling_refund_build_payload')) {
    function krepling_refund_build_payload($order, $amount, $reason, $refundId = 0)
    {
        $user = function_exists('wp_get_current_user') ? wp_get_current_user() : null;

        return [
            'orderKey' => (string) $order->get_order_key(),
            'orderId' => (string) $order->get_id(),
            'paymentId' => krepling_refund_payment_id_from_order($order),
            'siteUrl' => (string) home_url('/'),
            'amountMinor' => krepling_refund_amount_minor($amount),
            'currency' => (string) $order->get_currency(),
            'idempotencyKey' => krepling_refund_idempotency_key($order, $refundId),
            'reason' => function_exists('mb_substr') ? mb_substr((string) $reason, 0, 255) : substr((string) $reason, 0, 255),
            'requestedBy' => ($user && !empty($user->user_login)) ? 'wp-admin:' . $user->user_login : 'woocommerce',
        ];
    }
}

if (!function_exists('krepling_refund_error_message')) {
    function krepling_refund_error_message(array $body, $statusCode)
    {
        $detail = $body['detail'] ?? ($body['message'] ?? '');

        if (is_array($detail)) {
            $parts = [];
            foreach ($detail as $entry) {
                if (is_string($entry)) {
                    $parts[] = $entry;
                } elseif (is_array($entry) && !empty($entry['msg'])) {
                    $parts[] = (string) $entry['msg'];
                }
            }
            $detail = implode(' ', $parts);
        }

        $detail = trim(wp_strip_all_tags((string) $detail));

        if ($detail === '') {
            $detail = $statusCode >= 500 || $statusCode === 0
                ? 'Krepling could not be reached. No refund was made. Please try again.'
                : 'Krepling could not refund this payment. No refund was made.';
        }

        return $detail;
    }
}

if (!function_exists('krepling_process_wc_refund')) {
    /**
     * @return true|WP_Error
     */
    function krepling_process_wc_refund($orderId, $amount = null, $reason = '')
    {
        $order = wc_get_order($orderId);

        if (!($order instanceof WC_Order)) {
            return new WP_Error('krepling_refund_no_order', __('Order not found.', 'krepling-pay-for-woocommerce'));
        }

        $amountMinor = krepling_refund_amount_minor($amount);
        if ($amountMinor <= 0) {
            return new WP_Error('krepling_refund_amount', __('Enter a refund amount greater than 0.', 'krepling-pay-for-woocommerce'));
        }

        if (!function_exists('krepling_services_json_request')) {
            return new WP_Error('krepling_refund_unavailable', __('Krepling refunds are not available. No refund was made.', 'krepling-pay-for-woocommerce'));
        }

        $refundId = krepling_refund_latest_refund_id($order->get_id());
        $payload = krepling_refund_build_payload($order, $amount, $reason, $refundId);
        $response = krepling_services_json_request('POST', '/checkout/refund', $payload, true);

        $statusCode = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        $body = is_wp_error($response) ? [] : json_decode((string) wp_remote_retrieve_body($response), true);
        $body = is_array($body) ? $body : [];
        $refund = isset($body['refund']) && is_array($body['refund']) ? $body['refund'] : [];
        $payment = isset($body['payment']) && is_array($body['payment']) ? $body['payment'] : [];
        $amountText = html_entity_decode(
            wp_strip_all_tags(wc_price($amountMinor / 100, ['currency' => $order->get_currency()])),
            ENT_QUOTES,
            'UTF-8'
        );

        if ($statusCode !== 200 || ($refund['status'] ?? '') !== 'succeeded') {
            $message = is_wp_error($response)
                ? __('Krepling could not be reached. No refund was made. Please try again.', 'krepling-pay-for-woocommerce')
                : krepling_refund_error_message($body, $statusCode);
            $order->add_order_note(sprintf(
                /* translators: 1: amount, 2: reason it failed */
                __('Krepling refund of %1$s failed: %2$s', 'krepling-pay-for-woocommerce'),
                $amountText,
                $message
            ));

            return new WP_Error('krepling_refund_failed', $message);
        }

        $voided = ($refund['operation'] ?? '') === 'void';
        $card = krepling_refund_card_label($payment['cardBrand'] ?? '', $payment['cardLast4'] ?? '');
        $note = sprintf(
            /* translators: 1: amount, 2: card (e.g. "Visa ending in 5439"), 3: how it was refunded, 4: Krepling refund id */
            __('Refunded %1$s to %2$s via Krepling (%3$s). Krepling refund ID: %4$s.', 'krepling-pay-for-woocommerce'),
            $amountText,
            $card,
            $voided
                ? __('payment voided before it settled', 'krepling-pay-for-woocommerce')
                : __('refund sent to the card', 'krepling-pay-for-woocommerce'),
            sanitize_text_field((string) ($refund['id'] ?? ''))
        );
        if (trim((string) $reason) !== '') {
            $note .= ' ' . sprintf(__('Reason: %s', 'krepling-pay-for-woocommerce'), sanitize_text_field((string) $reason));
        }
        $order->add_order_note($note);

        if ($refundId > 0) {
            $refundOrder = wc_get_order($refundId);
            if ($refundOrder instanceof WC_Order_Refund) {
                $refundOrder->update_meta_data('_krepling_refund_id', sanitize_text_field((string) ($refund['id'] ?? '')));
                $refundOrder->update_meta_data('_krepling_refund_operation', sanitize_key((string) ($refund['operation'] ?? '')));
                $refundOrder->update_meta_data('_krepling_payment_id', sanitize_text_field((string) ($refund['paymentId'] ?? '')));
                $refundOrder->save_meta_data();
            }
        }

        if ($order->get_transaction_id() === '' && !empty($refund['paymentId'])) {
            $order->set_transaction_id(sanitize_text_field((string) $refund['paymentId']));
            $order->save();
        }

        return true;
    }
}
