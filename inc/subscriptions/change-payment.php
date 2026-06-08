<?php

defined('ABSPATH') || exit;

if (!function_exists('krepling_subscriptions_get_gateway_instance')) {
    function krepling_subscriptions_get_gateway_instance()
    {
        if (!function_exists('WC')) {
            return null;
        }

        $wc = WC();
        if (!$wc || !method_exists($wc, 'payment_gateways')) {
            return null;
        }

        $paymentGateways = $wc->payment_gateways();
        if (!$paymentGateways || !method_exists($paymentGateways, 'payment_gateways')) {
            return null;
        }

        $gateways = $paymentGateways->payment_gateways();

        return isset($gateways['krepling']) && $gateways['krepling'] instanceof WC_Payment_Gateway
            ? $gateways['krepling']
            : null;
    }
}

if (!function_exists('krepling_subscriptions_normalize_store_api_payment_data')) {
    function krepling_subscriptions_normalize_store_api_payment_data(array $paymentData)
    {
        if ($paymentData === [] || !array_is_list($paymentData)) {
            return $paymentData;
        }

        $normalized = [];

        foreach ($paymentData as $entry) {
            if (!is_array($entry) || !isset($entry['key']) || !array_key_exists('value', $entry)) {
                return $paymentData;
            }

            $key = is_scalar($entry['key']) ? (string) $entry['key'] : '';
            if ($key === '') {
                continue;
            }

            $value = $entry['value'];
            $normalized[$key] = is_scalar($value) || $value === null
                ? (string) $value
                : $value;
        }

        return $normalized;
    }
}

if (!function_exists('krepling_subscriptions_normalize_block_payment_request')) {
    function krepling_subscriptions_normalize_block_payment_request(array $paymentData)
    {
        $paymentData = krepling_subscriptions_normalize_store_api_payment_data($paymentData);
        $cardId = sanitize_text_field((string) ($paymentData['cardIdNum'] ?? $paymentData['card_id'] ?? ''));
        $customerId = sanitize_text_field((string) (
            $paymentData['customerId'] ??
            $paymentData['customer_id'] ??
            $paymentData['krepling_customer_id'] ??
            ''
        ));
        $paymentMethodId = sanitize_text_field((string) (
            $paymentData['paymentMethodId'] ??
            $paymentData['payment_method_id'] ??
            $paymentData['krepling_payment_method_id'] ??
            ''
        ));
        $cardNumber = preg_replace(
            '/\D+/',
            '',
            (string) ($paymentData['krepling_customer_card_num'] ?? $paymentData['card_number'] ?? '')
        );
        $expiry = sanitize_text_field((string) ($paymentData['krepling_customer_card_expiry'] ?? $paymentData['card_validity_date'] ?? ''));
        $cvv = preg_replace(
            '/\D+/',
            '',
            (string) (
                $paymentData['krepling_customer_card_cvv'] ??
                $paymentData['card_cvv_number'] ??
                $paymentData['userCardCvv'] ??
                $paymentData['txtCVVNumberId'] ??
                ''
            )
        );
        $cardholder = sanitize_text_field((string) ($paymentData['krepling_customer_card_name'] ?? $paymentData['card_holder_name'] ?? ''));

        if ($cardId !== '') {
            return array_filter([
                'cardIdNum' => $cardId,
                'userCardCvv' => $cvv,
                'txtCVVNumberId' => $cvv,
            ], static function ($value) {
                return $value !== '';
            });
        }

        if ($customerId !== '' && $paymentMethodId !== '') {
            return array_filter([
                'customerId' => $customerId,
                'paymentMethodId' => $paymentMethodId,
                'card_holder_name' => $cardholder,
                'payment_card_type' => sanitize_key((string) ($paymentData['payment_card_type'] ?? $paymentData['card_brand'] ?? '')),
                'card_last4' => sanitize_text_field((string) ($paymentData['card_last4'] ?? '')),
                'card_expiry_month' => sanitize_text_field((string) ($paymentData['card_expiry_month'] ?? '')),
                'card_expiry_year' => sanitize_text_field((string) ($paymentData['card_expiry_year'] ?? '')),
            ], static function ($value) {
                return $value !== '';
            });
        }

        return array_filter([
            'krepling_customer_card_num' => $cardNumber,
            'krepling_customer_card_expiry' => $expiry,
            'krepling_customer_card_cvv' => $cvv,
            'krepling_customer_card_name' => $cardholder,
        ], static function ($value) {
            return $value !== '';
        });
    }
}

if (!function_exists('krepling_subscriptions_get_block_payment_source')) {
    function krepling_subscriptions_get_block_payment_source(array $paymentData)
    {
        $paymentData = krepling_subscriptions_normalize_store_api_payment_data($paymentData);
        $source = sanitize_key((string) ($paymentData['payment_source'] ?? ''));

        if (in_array($source, ['saved_card', 'new_card'], true)) {
            return $source;
        }

        if (function_exists('krepling_subscriptions_block_payment_token_id') && krepling_subscriptions_block_payment_token_id($paymentData) > 0) {
            return 'saved_card';
        }

        $cardId = sanitize_text_field((string) ($paymentData['cardIdNum'] ?? $paymentData['card_id'] ?? ''));
        if ($cardId !== '') {
            return 'saved_card';
        }

        if (
            !empty($paymentData['customerId'] ?? '') &&
            !empty($paymentData['paymentMethodId'] ?? '')
        ) {
            return 'new_card';
        }

        $cardNumber = preg_replace(
            '/\D+/',
            '',
            (string) ($paymentData['krepling_customer_card_num'] ?? $paymentData['card_number'] ?? '')
        );

        return $cardNumber !== '' ? 'new_card' : '';
    }
}

if (!function_exists('krepling_subscriptions_block_payment_token_id')) {
    function krepling_subscriptions_block_payment_token_id(array $paymentData, $gatewayId = 'krepling')
    {
        $paymentData = krepling_subscriptions_normalize_store_api_payment_data($paymentData);
        $gatewayId = sanitize_key((string) $gatewayId);
        $candidateKeys = [
            'wc-' . $gatewayId . '-payment-token',
            'payment_token',
            'wc_payment_token',
            'token',
        ];

        foreach ($candidateKeys as $key) {
            if (!isset($paymentData[$key]) || is_array($paymentData[$key])) {
                continue;
            }

            $tokenId = absint($paymentData[$key]);
            if ($tokenId > 0) {
                return $tokenId;
            }
        }

        return 0;
    }
}

if (!function_exists('krepling_subscriptions_cart_contains_subscription')) {
    function krepling_subscriptions_cart_contains_subscription()
    {
        if (!function_exists('WC')) {
            return false;
        }

        if (function_exists('wcs_cart_contains_subscription')) {
            return (bool) wcs_cart_contains_subscription();
        }

        if (!class_exists('WC_Subscriptions_Product')) {
            return false;
        }

        $wc = WC();
        if (!$wc || !isset($wc->cart) || !$wc->cart) {
            return false;
        }

        foreach ($wc->cart->get_cart() as $cartItem) {
            $product = isset($cartItem['data']) ? $cartItem['data'] : null;

            if ($product && WC_Subscriptions_Product::is_subscription($product)) {
                return true;
            }
        }

        return false;
    }
}

if (!function_exists('krepling_subscriptions_is_subscription_order')) {
    function krepling_subscriptions_is_subscription_order($order)
    {
        if ($order instanceof WC_Subscription) {
            return true;
        }

        $orderId = $order instanceof WC_Order ? $order->get_id() : absint($order);

        return $orderId > 0 &&
            function_exists('wcs_is_subscription') &&
            wcs_is_subscription($orderId);
    }
}

if (!function_exists('krepling_subscriptions_order_contains_subscription')) {
    function krepling_subscriptions_order_contains_subscription($order)
    {
        if (!($order instanceof WC_Order)) {
            return false;
        }

        if (krepling_subscriptions_is_subscription_order($order)) {
            return true;
        }

        if (function_exists('wcs_order_contains_subscription')) {
            return (bool) wcs_order_contains_subscription($order);
        }

        if (!class_exists('WC_Subscriptions_Product')) {
            return false;
        }

        foreach ($order->get_items('line_item') as $item) {
            if (!($item instanceof WC_Order_Item_Product)) {
                continue;
            }

            $product = $item->get_product();
            if ($product && WC_Subscriptions_Product::is_subscription($product)) {
                return true;
            }
        }

        return false;
    }
}

if (!function_exists('krepling_subscriptions_order_contains_renewal')) {
    function krepling_subscriptions_order_contains_renewal($order)
    {
        if (!($order instanceof WC_Order)) {
            return false;
        }

        if (function_exists('wcs_order_contains_renewal') && wcs_order_contains_renewal($order)) {
            return true;
        }

        if (function_exists('wcs_get_subscriptions_for_renewal_order')) {
            foreach ((array) wcs_get_subscriptions_for_renewal_order($order) as $subscription) {
                if ($subscription instanceof WC_Order) {
                    return true;
                }
            }
        }

        return false;
    }
}

if (!function_exists('krepling_subscriptions_get_current_pay_order')) {
    function krepling_subscriptions_get_current_pay_order()
    {
        if (!function_exists('is_checkout_pay_page') || !is_checkout_pay_page()) {
            return null;
        }

        $orderId = 0;

        if (function_exists('get_query_var')) {
            $orderId = absint(get_query_var('order-pay'));
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only route context from checkout pay URL.
        if ($orderId < 1 && isset($_GET['order-pay'])) {
            $orderId = absint(wp_unslash($_GET['order-pay']));
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ($orderId < 1) {
            return null;
        }

        $order = wc_get_order($orderId);

        return $order instanceof WC_Order ? $order : null;
    }
}

if (!function_exists('krepling_subscriptions_checkout_ui_mode')) {
    function krepling_subscriptions_checkout_ui_mode()
    {
        $mode = 'classic';
        $checkoutPageId = function_exists('wc_get_page_id')
            ? absint(wc_get_page_id('checkout'))
            : 0;

        if ($checkoutPageId > 0) {
            $checkoutContent = (string) get_post_field('post_content', $checkoutPageId);

            if (
                (
                    function_exists('has_block') &&
                    has_block('woocommerce/checkout', $checkoutContent)
                ) ||
                strpos($checkoutContent, '<!-- wp:woocommerce/checkout') !== false
            ) {
                $mode = 'block';
            }
        }

        /**
         * Filter the subscription checkout UI mode.
         *
         * @param string $mode Current mode: block or classic.
         * @param int    $checkoutPageId WooCommerce checkout page ID.
         */
        return apply_filters('krepling_subscriptions_checkout_ui_mode', $mode, $checkoutPageId);
    }
}

if (!function_exists('krepling_subscriptions_is_change_payment_page')) {
    function krepling_subscriptions_get_change_payment_target_order()
    {
        if (!krepling_subscriptions_is_active()) {
            return null;
        }

        $targetId = 0;

        if (function_exists('get_query_var')) {
            $targetId = absint(get_query_var('change_payment_method'));
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only route context from checkout pay URL.
        if ($targetId < 1 && isset($_GET['change_payment_method'])) {
            $targetId = absint(wp_unslash($_GET['change_payment_method']));
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Submission handler validates nonce before processing change-payment requests.
        if ($targetId < 1 && isset($_POST['woocommerce_change_payment'])) {
            $targetId = absint(wp_unslash($_POST['woocommerce_change_payment']));
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        if ($targetId < 1) {
            return null;
        }

        $targetOrder = wc_get_order($targetId);

        if (!($targetOrder instanceof WC_Order)) {
            return null;
        }

        return krepling_subscriptions_should_process_order($targetOrder)
            ? $targetOrder
            : null;
    }
}

if (!function_exists('krepling_subscriptions_is_change_payment_page')) {
    function krepling_subscriptions_is_change_payment_page($order = null)
    {
        if (!krepling_subscriptions_is_active()) {
            return false;
        }

        if (!function_exists('is_checkout_pay_page') || !is_checkout_pay_page()) {
            return false;
        }

        $changePaymentTarget = '';

        if (function_exists('get_query_var')) {
            $changePaymentTarget = sanitize_text_field((string) get_query_var('change_payment_method'));
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only route context from checkout pay URL.
        if ($changePaymentTarget === '' && isset($_GET['change_payment_method'])) {
            $changePaymentTarget = sanitize_text_field(
                wp_unslash((string) $_GET['change_payment_method'])
            );
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ($changePaymentTarget === '') {
            return false;
        }

        $targetOrder = krepling_subscriptions_get_change_payment_target_order();
        if ($targetOrder instanceof WC_Order) {
            return true;
        }

        $payOrder = $order instanceof WC_Order
            ? $order
            : krepling_subscriptions_get_current_pay_order();

        return $payOrder instanceof WC_Order &&
            krepling_subscriptions_should_process_order($payOrder);
    }
}

if (!function_exists('krepling_subscriptions_should_render_block_style_change_payment_ui')) {
    function krepling_subscriptions_should_render_block_style_change_payment_ui($order = null)
    {
        if (!krepling_subscriptions_is_change_payment_page($order)) {
            return false;
        }

        return krepling_subscriptions_checkout_ui_mode() === 'block';
    }
}

if (!function_exists('krepling_subscriptions_requires_standard_checkout_ui')) {
    function krepling_subscriptions_requires_standard_checkout_ui()
    {
        if (!krepling_subscriptions_is_active()) {
            return false;
        }

        if (krepling_subscriptions_is_change_payment_page()) {
            return true;
        }

        if (function_exists('is_checkout_pay_page') && is_checkout_pay_page()) {
            $payOrder = krepling_subscriptions_get_current_pay_order();
            if ($payOrder instanceof WC_Order) {
                return krepling_subscriptions_should_process_order($payOrder);
            }
        }

        if (function_exists('is_checkout') && is_checkout() && !is_wc_endpoint_url()) {
            return krepling_subscriptions_cart_contains_subscription();
        }

        return false;
    }
}

if (!function_exists('krepling_subscriptions_should_process_order')) {
    function krepling_subscriptions_should_process_order($order)
    {
        if (!krepling_subscriptions_is_active() || !($order instanceof WC_Order)) {
            return false;
        }

        return krepling_subscriptions_is_subscription_order($order) ||
            krepling_subscriptions_order_contains_subscription($order) ||
            krepling_subscriptions_order_contains_renewal($order);
    }
}

if (!function_exists('krepling_subscriptions_should_process_block_checkout_order')) {
    function krepling_subscriptions_should_process_block_checkout_order($order)
    {
        if (!krepling_subscriptions_is_active()) {
            return false;
        }

        if ($order instanceof WC_Order && krepling_subscriptions_should_process_order($order)) {
            return true;
        }

        // Store API draft orders can exist before subscription relationships are fully attached.
        // Fall back to the live cart during checkout/Store API block payment requests so
        // subscription carts stay on the subscription path before the subscription links exist.
        $isCheckoutContext = (
            function_exists('is_checkout') &&
            is_checkout() &&
            !is_wc_endpoint_url()
        ) || (
            function_exists('krepling_is_store_api_request') &&
            krepling_is_store_api_request()
        );

        if ($isCheckoutContext && krepling_subscriptions_cart_contains_subscription()) {
            return true;
        }

        return false;
    }
}

if (!function_exists('krepling_subscriptions_legacy_saved_card_selection_message')) {
    function krepling_subscriptions_legacy_saved_card_selection_message()
    {
        return esc_html__('WooCommerce Subscriptions with Krepling supports WooCommerce saved payment methods or a newly entered card only. Legacy Krepling saved-card selections are not supported for subscription checkout.', 'krepling-pay-for-woocommerce');
    }
}

if (!function_exists('krepling_subscriptions_wc_payment_token_checkout_message')) {
    function krepling_subscriptions_wc_payment_token_checkout_message()
    {
        return esc_html__('WooCommerce saved payment methods with Krepling are not supported in this checkout flow. Enter a new card for this order.', 'krepling-pay-for-woocommerce');
    }
}

if (!function_exists('krepling_subscriptions_should_offer_wc_payment_tokens_for_request')) {
    function krepling_subscriptions_should_offer_wc_payment_tokens_for_request($gatewayId = 'krepling')
    {
        $gatewayId = sanitize_key((string) $gatewayId);

        if ($gatewayId !== '' && $gatewayId !== 'krepling') {
            return true;
        }

        if (krepling_subscriptions_is_change_payment_page()) {
            return true;
        }

        if (function_exists('is_checkout_pay_page') && is_checkout_pay_page()) {
            $payOrder = krepling_subscriptions_get_current_pay_order();

            return $payOrder instanceof WC_Order
                ? krepling_subscriptions_should_process_order($payOrder)
                : false;
        }

        $isStoreApiCheckoutContext = function_exists('krepling_is_store_api_request') &&
            krepling_is_store_api_request();

        if ($isStoreApiCheckoutContext) {
            return true;
        }

        $isCheckoutContext = (
            function_exists('is_checkout') &&
            is_checkout() &&
            !is_wc_endpoint_url()
        ) || wp_doing_ajax();

        if ($isCheckoutContext) {
            if (
                function_exists('krepling_subscriptions_checkout_ui_mode') &&
                krepling_subscriptions_checkout_ui_mode() === 'block'
            ) {
                return true;
            }

            return krepling_subscriptions_cart_contains_subscription();
        }

        return true;
    }
}

if (!function_exists('krepling_subscriptions_log_change_payment_page_submission')) {
    function krepling_subscriptions_log_change_payment_page_submission(
        WC_Order $order,
        $auth,
        $postedPaymentToken,
        $legacySavedCardSelection
    ) {
        if (!krepling_subscriptions_is_change_payment_page($order)) {
            return;
        }

        $postedTokenSelector = krepling_subscriptions_post_value('wc-krepling-payment-token');
        $postedLegacyTokenSelector = $postedTokenSelector;

        if ($postedLegacyTokenSelector === '') {
            $postedLegacyTokenSelector = krepling_subscriptions_post_value('payment_token');
        }

        $hasNewCardInput = krepling_subscriptions_post_value('krepling_customer_card_num') !== '';
        $resolvedTokenId = $postedPaymentToken instanceof WC_Payment_Token
            ? absint($postedPaymentToken->get_id())
            : 0;
        $selectionMode = 'unknown';

        if ($legacySavedCardSelection) {
            $selectionMode = 'legacy_saved_card';
        } elseif ($postedPaymentToken instanceof WC_Payment_Token) {
            $selectionMode = 'saved_wc_token';
        } elseif ($hasNewCardInput) {
            $selectionMode = $auth ? 'new_card_authenticated' : 'new_card_guest';
        } elseif ($postedTokenSelector === 'new') {
            $selectionMode = 'new_card_empty';
        }

        krepling_subscriptions_debug_log('change_payment.page_submission', [
            'order_id' => $order->get_id(),
            'ui_mode' => krepling_subscriptions_checkout_ui_mode(),
            'is_block_style_change_payment_ui' => krepling_subscriptions_should_render_block_style_change_payment_ui($order),
            'posted_wc_token_selector' => $postedTokenSelector,
            'posted_token_fallback' => $postedLegacyTokenSelector,
            'resolved_wc_payment_token_id' => $resolvedTokenId,
            'has_resolved_wc_payment_token' => $postedPaymentToken instanceof WC_Payment_Token,
            'legacy_saved_card_selection' => (bool) $legacySavedCardSelection,
            'has_new_card_input' => $hasNewCardInput,
            'has_auth_context' => !empty($auth),
            'selection_mode' => $selectionMode,
        ]);
    }
}

