<?php

defined('ABSPATH') || exit;

if (!function_exists('krepling_apple_pay_is_subscription_product')) {
    function krepling_apple_pay_is_subscription_product($product)
    {
        if (!($product instanceof WC_Product) || !class_exists('WC_Subscriptions_Product')) {
            return false;
        }

        return (bool) WC_Subscriptions_Product::is_subscription($product);
    }
}

if (!function_exists('krepling_apple_pay_get_product_subscription_request_data')) {
    function krepling_apple_pay_get_product_subscription_request_data($product)
    {
        if (
            !krepling_apple_pay_subscriptions_enabled() ||
            !krepling_apple_pay_is_subscription_product($product) ||
            !class_exists('WC_Subscriptions_Product')
        ) {
            return [];
        }

        $period = sanitize_key((string) WC_Subscriptions_Product::get_period($product));
        $interval = max(1, absint(WC_Subscriptions_Product::get_interval($product)));
        $trialLength = max(0, absint(WC_Subscriptions_Product::get_trial_length($product)));
        $firstRenewalDate = is_callable(['WC_Subscriptions_Product', 'get_first_renewal_payment_date'])
            ? (string) WC_Subscriptions_Product::get_first_renewal_payment_date($product)
            : '';
        $recurringStartDate = krepling_apple_pay_format_recurring_date($firstRenewalDate);
        $recurringStartDateLabel = $firstRenewalDate !== ''
            ? wp_date(get_option('date_format'), strtotime($firstRenewalDate))
            : '';
        $notificationUrl = krepling_get_apple_pay_token_notification_url();
        $productLabel = sanitize_text_field((string) $product->get_name());
        $displayAmount = trim(
            wp_strip_all_tags(
                html_entity_decode(
                    (string) wc_price((float) $product->get_price()),
                    ENT_QUOTES,
                    get_bloginfo('charset')
                )
            )
        );
        $intervalPhrase = krepling_apple_pay_get_subscription_interval_phrase($period, $interval);
        $requestData = [
            'is_subscription' => true,
            'can_authorize_from_listing' => !$product->is_type('variable-subscription') && !$product->is_type('variable'),
            'paymentDescription' => $productLabel,
            'managementURL' => krepling_get_apple_pay_subscription_management_url(),
            'billingAgreement' => krepling_apple_pay_build_subscription_billing_agreement(
                $productLabel,
                $displayAmount,
                $intervalPhrase,
                $recurringStartDateLabel,
                $trialLength > 0
            ),
            'regularBilling' => [
                'label' => $productLabel,
                'amount' => krepling_format_apple_pay_amount($product->get_price()),
                'recurringPaymentIntervalUnit' => $period !== '' ? $period : 'month',
                'recurringPaymentIntervalCount' => $interval,
            ],
        ];

        if ($recurringStartDate !== '') {
            $requestData['regularBilling']['recurringPaymentStartDate'] = $recurringStartDate;
        }

        if ($trialLength > 0) {
            $requestData['trialBilling'] = [
                'label' => $productLabel,
                'amount' => '0.00',
            ];
        }

        if ($notificationUrl !== '') {
            $requestData['tokenNotificationURL'] = $notificationUrl;
        }

        return $requestData;
    }
}

if (!function_exists('krepling_apple_pay_get_cart_subscription_request_data')) {
    function krepling_apple_pay_get_cart_subscription_request_data()
    {
        if (
            !krepling_apple_pay_subscriptions_enabled() ||
            !class_exists('WC_Subscriptions_Product')
        ) {
            return [];
        }

        $cart = krepling_get_loaded_apple_pay_cart();
        if (!$cart || !is_object($cart)) {
            return [];
        }

        $subscriptionItems = [];

        foreach ($cart->get_cart() as $cartItem) {
            $product = $cartItem['data'] ?? null;

            if ($product instanceof WC_Product && krepling_apple_pay_is_subscription_product($product)) {
                $subscriptionItems[] = $cartItem;
            }
        }

        if (count($subscriptionItems) !== 1) {
            if (!empty($subscriptionItems)) {
                krepling_apple_pay_debug_log('cart_subscription_request.unsupported_shape', [
                    'subscription_line_count' => count($subscriptionItems),
                ]);
            }

            return [];
        }

        $cartItem = $subscriptionItems[0];
        $product = $cartItem['data'] ?? null;

        if (!($product instanceof WC_Product)) {
            return [];
        }

        $requestData = krepling_apple_pay_get_product_subscription_request_data($product);
        if (empty($requestData)) {
            return [];
        }

        $quantity = max(1, absint($cartItem['quantity'] ?? 1));
        $productLabel = sanitize_text_field((string) $product->get_name());
        $recurringLabel = $quantity > 1
            /* translators: 1: product label, 2: quantity. */
            ? sanitize_text_field(sprintf(__('%1$s x %2$d', 'krepling-pay-for-woocommerce'), $productLabel, $quantity))
            : $productLabel;
        $period = sanitize_key((string) WC_Subscriptions_Product::get_period($product));
        $interval = max(1, absint(WC_Subscriptions_Product::get_interval($product)));
        $trialLength = max(0, absint(WC_Subscriptions_Product::get_trial_length($product)));
        $firstRenewalDate = is_callable(['WC_Subscriptions_Product', 'get_first_renewal_payment_date'])
            ? (string) WC_Subscriptions_Product::get_first_renewal_payment_date($product)
            : '';
        $recurringStartDate = krepling_apple_pay_format_recurring_date($firstRenewalDate);
        $recurringStartDateLabel = $firstRenewalDate !== ''
            ? wp_date(get_option('date_format'), strtotime($firstRenewalDate))
            : '';
        $recurringAmount = (float) $product->get_price() * $quantity;
        $displayAmount = trim(
            wp_strip_all_tags(
                html_entity_decode(
                    (string) wc_price($recurringAmount),
                    ENT_QUOTES,
                    get_bloginfo('charset')
                )
            )
        );
        $intervalPhrase = krepling_apple_pay_get_subscription_interval_phrase($period, $interval);

        $requestData['paymentDescription'] = $recurringLabel;
        $requestData['billingAgreement'] = krepling_apple_pay_build_subscription_billing_agreement(
            $recurringLabel,
            $displayAmount,
            $intervalPhrase,
            $recurringStartDateLabel,
            $trialLength > 0
        );

        if (!isset($requestData['regularBilling']) || !is_array($requestData['regularBilling'])) {
            $requestData['regularBilling'] = [];
        }

        $requestData['regularBilling']['label'] = $recurringLabel;
        $requestData['regularBilling']['amount'] = krepling_format_apple_pay_amount($recurringAmount);

        if ($recurringStartDate !== '') {
            $requestData['regularBilling']['recurringPaymentStartDate'] = $recurringStartDate;
        }

        if ($trialLength > 0) {
            $requestData['trialBilling'] = [
                'label' => $recurringLabel,
                'amount' => '0.00',
            ];
        }

        return $requestData;
    }
}

if (!function_exists('krepling_apple_pay_get_source_product')) {
    function krepling_apple_pay_get_source_product(array $source)
    {
        $productId = absint($source['variation_id'] ?? 0);
        if ($productId < 1) {
            $productId = absint($source['product_id'] ?? 0);
        }

        return $productId > 0 ? wc_get_product($productId) : null;
    }
}

if (!function_exists('krepling_apple_pay_source_is_subscription')) {
    function krepling_apple_pay_source_is_subscription(array $source)
    {
        if (!krepling_apple_pay_subscriptions_enabled()) {
            return false;
        }

        if (($source['mode'] ?? 'cart') === 'cart') {
            return function_exists('krepling_subscriptions_cart_contains_subscription') &&
                krepling_subscriptions_cart_contains_subscription();
        }

        $product = krepling_apple_pay_get_source_product($source);
        if ($product instanceof WC_Product) {
            return krepling_apple_pay_is_subscription_product($product);
        }

        return in_array(
            sanitize_key((string) ($source['product_type'] ?? '')),
            ['subscription', 'subscription_variation', 'variable-subscription'],
            true
        );
    }
}

if (!function_exists('krepling_apple_pay_get_order_subscription_product')) {
    function krepling_apple_pay_get_order_subscription_product(WC_Order $order, array $source = [])
    {
        $sourceProduct = krepling_apple_pay_get_source_product($source);
        if ($sourceProduct instanceof WC_Product && krepling_apple_pay_is_subscription_product($sourceProduct)) {
            return $sourceProduct;
        }

        foreach ($order->get_items('line_item') as $item) {
            if (!($item instanceof WC_Order_Item_Product)) {
                continue;
            }

            $product = $item->get_product();
            if ($product instanceof WC_Product && krepling_apple_pay_is_subscription_product($product)) {
                return $product;
            }
        }

        return null;
    }
}

if (!function_exists('krepling_apple_pay_build_order_subscription_request_data')) {
    function krepling_apple_pay_build_order_subscription_request_data(WC_Order $order, array $source = [])
    {
        if (
            !krepling_apple_pay_subscriptions_enabled() ||
            !function_exists('krepling_subscriptions_should_process_order') ||
            !krepling_subscriptions_should_process_order($order)
        ) {
            return [];
        }

        $product = krepling_apple_pay_get_order_subscription_product($order, $source);
        if ($product instanceof WC_Product) {
            return krepling_apple_pay_get_product_subscription_request_data($product);
        }

        $notificationUrl = krepling_get_apple_pay_token_notification_url();
        $requestData = [
            'is_subscription' => true,
            'paymentDescription' => sanitize_text_field((string) sprintf(
                /* translators: %s: WooCommerce order number. */
                __('Subscription Order %s', 'krepling-pay-for-woocommerce'),
                $order->get_order_number()
            )),
            'managementURL' => krepling_get_apple_pay_subscription_management_url(),
            'regularBilling' => [
                'label' => sanitize_text_field((string) krepling_get_apple_pay_display_name()),
                'amount' => krepling_format_apple_pay_amount($order->get_total()),
                'recurringPaymentIntervalUnit' => 'month',
                'recurringPaymentIntervalCount' => 1,
            ],
        ];

        if ($notificationUrl !== '') {
            $requestData['tokenNotificationURL'] = $notificationUrl;
        }

        return $requestData;
    }
}

if (!function_exists('krepling_sanitize_apple_pay_recurring_context')) {
    function krepling_sanitize_apple_pay_recurring_context($context)
    {
        $context = is_array($context) ? $context : [];

        $sanitizeBilling = static function ($billing) {
            $billing = is_array($billing) ? $billing : [];

            return array_filter([
                'label' => sanitize_text_field((string) ($billing['label'] ?? '')),
                'amount' => krepling_format_apple_pay_amount($billing['amount'] ?? 0),
                'recurringPaymentStartDate' => sanitize_text_field((string) ($billing['recurringPaymentStartDate'] ?? '')),
                'recurringPaymentIntervalUnit' => sanitize_key((string) ($billing['recurringPaymentIntervalUnit'] ?? '')),
                'recurringPaymentIntervalCount' => max(0, absint($billing['recurringPaymentIntervalCount'] ?? 0)),
            ], static function ($value) {
                return $value !== '' && $value !== null && $value !== 0;
            });
        };

        return array_filter([
            'paymentDescription' => sanitize_text_field((string) ($context['paymentDescription'] ?? '')),
            'managementURL' => esc_url_raw((string) ($context['managementURL'] ?? '')),
            'billingAgreement' => sanitize_text_field((string) ($context['billingAgreement'] ?? '')),
            'regularBilling' => $sanitizeBilling($context['regularBilling'] ?? []),
            'trialBilling' => $sanitizeBilling($context['trialBilling'] ?? []),
            'tokenNotificationURL' => esc_url_raw((string) ($context['tokenNotificationURL'] ?? '')),
        ], static function ($value) {
            if (is_array($value)) {
                return !empty($value);
            }

            return $value !== '' && $value !== null;
        });
    }
}

if (!function_exists('krepling_apple_pay_merge_recurring_context')) {
    function krepling_apple_pay_merge_recurring_context(array $serverContext, array $clientContext = [])
    {
        $serverContext = krepling_sanitize_apple_pay_recurring_context($serverContext);
        $clientContext = krepling_sanitize_apple_pay_recurring_context($clientContext);

        $merged = array_merge($clientContext, $serverContext);
        $merged['regularBilling'] = array_merge(
            isset($clientContext['regularBilling']) && is_array($clientContext['regularBilling']) ? $clientContext['regularBilling'] : [],
            isset($serverContext['regularBilling']) && is_array($serverContext['regularBilling']) ? $serverContext['regularBilling'] : []
        );

        if (!empty($clientContext['trialBilling']) || !empty($serverContext['trialBilling'])) {
            $merged['trialBilling'] = array_merge(
                isset($clientContext['trialBilling']) && is_array($clientContext['trialBilling']) ? $clientContext['trialBilling'] : [],
                isset($serverContext['trialBilling']) && is_array($serverContext['trialBilling']) ? $serverContext['trialBilling'] : []
            );
        }

        return array_filter($merged, static function ($value) {
            if (is_array($value)) {
                return !empty($value);
            }

            return $value !== '' && $value !== null;
        });
    }
}

if (!function_exists('krepling_apple_pay_order_requires_subscription_flow')) {
    function krepling_apple_pay_order_requires_subscription_flow(WC_Order $order, array $source = [])
    {
        if (
            !krepling_apple_pay_subscriptions_enabled() ||
            !function_exists('krepling_subscriptions_should_process_order')
        ) {
            return false;
        }

        if (krepling_subscriptions_should_process_order($order)) {
            return true;
        }

        return krepling_apple_pay_source_is_subscription($source);
    }
}

