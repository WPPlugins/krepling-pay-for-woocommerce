<?php

defined('ABSPATH') || exit;

if (!function_exists('krepling_get_apple_pay_frontend_data')) {
    function krepling_get_apple_pay_frontend_data()
    {
        return [
            'enabled' => krepling_is_apple_pay_frontend_available(),
            'subscriptions_enabled' => krepling_apple_pay_subscriptions_enabled(),
            'subscription_cart_supported' => true,
            'subscription_management_url' => krepling_get_apple_pay_subscription_management_url(),
            'merchant_validation_ready' => krepling_is_apple_pay_merchant_validation_ready(),
            'rest_base' => esc_url_raw(rest_url('krepling-pay/v1/apple-pay')),
            'nonce' => wp_create_nonce('wp_rest'),
            'country_code' => krepling_get_apple_pay_country_code(),
            'currency_code' => function_exists('get_woocommerce_currency')
                ? get_woocommerce_currency()
                : 'CAD',
            'display_name' => krepling_get_apple_pay_display_name(),
            'supported_networks' => krepling_get_apple_pay_supported_networks(),
            'merchant_capabilities' => ['supports3DS'],
            'button_style' => 'black',
            'button_type' => 'plain',
            'locale' => krepling_get_apple_pay_locale(),
            'cart_total' => function_exists('WC') && WC()->cart
                ? krepling_format_apple_pay_amount(WC()->cart->total)
                : '0.00',
            'cart_summary' => krepling_get_apple_pay_cart_summary(),
            'cart_subscription' => (
                krepling_apple_pay_subscriptions_enabled() &&
                function_exists('krepling_subscriptions_cart_contains_subscription') &&
                krepling_subscriptions_cart_contains_subscription()
            )
                ? krepling_apple_pay_get_cart_subscription_request_data()
                : [],
            'merchant_validation_timeout_ms' => 15000,
            'payment_authorization_timeout_ms' => 30000,
            'merchant_session_minimum_remaining_ms' => 5000,
            'debug_force_payment_code_expired' => krepling_debug_force_apple_pay_payment_code_expired(),
            'button_label' => __('Apple Pay', 'krepling-pay-for-woocommerce'),
            'fallback_button_label' => __('Express Checkout', 'krepling-pay-for-woocommerce'),
            'processing_label' => __('Authorizing Apple Pay...', 'krepling-pay-for-woocommerce'),
            'line_item_subtotal_label' => __('Subtotal', 'krepling-pay-for-woocommerce'),
            'line_item_discount_label' => __('Discount', 'krepling-pay-for-woocommerce'),
            'line_item_shipping_label' => __('Shipping', 'krepling-pay-for-woocommerce'),
            'line_item_tax_label' => __('Tax', 'krepling-pay-for-woocommerce'),
            'product_selection_required' => __(
                'Select product options before using Apple Pay.',
                'krepling-pay-for-woocommerce'
            ),
            'product_page_required' => __(
                'Open the product page to choose options before using Apple Pay.',
                'krepling-pay-for-woocommerce'
            ),
            'generic_error' => __(
                'Apple Pay could not be started. Please try again or use another payment method.',
                'krepling-pay-for-woocommerce'
            ),
        ];
    }
}

if (!function_exists('krepling_register_apple_pay_frontend_assets')) {
    function krepling_register_apple_pay_frontend_assets()
    {
        static $registered = false;

        if ($registered) {
            return;
        }

        $registered = true;

        wp_register_script(
            'krepling-apple-pay-sdk',
            'https://applepay.cdn-apple.com/jsapi/1.latest/apple-pay-sdk.js',
            [],
            KREPLING_PLUGIN_VERSION,
            true
        );

        if (function_exists('wp_script_add_data')) {
            wp_script_add_data('krepling-apple-pay-sdk', 'crossorigin', 'anonymous');
        }

        $relative_path = 'assets/js/krepling-apple-pay.js';
        $script_path = KREPLING_PLUGIN_DIR . $relative_path;

        wp_register_script(
            'krepling-apple-pay',
            KREPLING_PLUGIN_URL . $relative_path,
            ['krepling-apple-pay-sdk'],
            file_exists($script_path) ? filemtime($script_path) : KREPLING_PLUGIN_VERSION,
            true
        );

        wp_add_inline_script(
            'krepling-apple-pay',
            'window.kreplingApplePay = ' . wp_json_encode(krepling_get_apple_pay_frontend_data()) . ';',
            'before'
        );
    }
}

if (!function_exists('krepling_format_apple_pay_amount')) {
    function krepling_format_apple_pay_amount($amount)
    {
        return number_format((float) $amount, 2, '.', '');
    }
}

if (!function_exists('krepling_apple_pay_get_product_initial_total')) {
    function krepling_apple_pay_get_product_initial_total($product)
    {
        if (!($product instanceof WC_Product)) {
            return 0.0;
        }

        $amount = (float) $product->get_price();

        if (
            krepling_apple_pay_subscriptions_enabled() &&
            function_exists('krepling_apple_pay_is_subscription_product') &&
            krepling_apple_pay_is_subscription_product($product) &&
            class_exists('WC_Subscriptions_Product')
        ) {
            $trialLength = max(0, absint(WC_Subscriptions_Product::get_trial_length($product)));
            $signUpFee = (float) WC_Subscriptions_Product::get_sign_up_fee($product);

            $amount = $trialLength > 0
                ? $signUpFee
                : ((float) $product->get_price() + $signUpFee);
        }

        if (function_exists('wc_get_price_to_display')) {
            $amount = (float) wc_get_price_to_display($product, ['price' => $amount]);
        }

        return max(0.0, $amount);
    }
}

if (!function_exists('krepling_get_apple_pay_cart_summary')) {
    function krepling_get_apple_pay_cart_summary()
    {
        $summary = [
            'subtotal' => '0.00',
            'discount' => '0.00',
            'shipping' => '0.00',
            'tax' => '0.00',
            'total' => '0.00',
            'currency_code' => function_exists('get_woocommerce_currency')
                ? get_woocommerce_currency()
                : 'CAD',
        ];

        if (!function_exists('WC') || !WC() || !WC()->cart) {
            return $summary;
        }

        $summary['subtotal'] = krepling_format_apple_pay_amount(WC()->cart->subtotal);
        $summary['discount'] = krepling_format_apple_pay_amount(WC()->cart->get_cart_discount_total());
        $summary['shipping'] = krepling_format_apple_pay_amount(WC()->cart->shipping_total);
        $summary['tax'] = krepling_format_apple_pay_amount(WC()->cart->total_tax);
        $summary['total'] = krepling_format_apple_pay_amount(WC()->cart->total);

        return $summary;
    }
}

if (!function_exists('krepling_product_supports_apple_pay')) {
    function krepling_product_supports_apple_pay($product, $context = 'product')
    {
        if (!($product instanceof WC_Product)) {
            return false;
        }

        if (!$product->is_purchasable() || !$product->is_in_stock()) {
            return false;
        }

        $subscriptionEnabled = krepling_apple_pay_subscriptions_enabled();
        $isSubscriptionProduct = function_exists('krepling_apple_pay_is_subscription_product')
            ? krepling_apple_pay_is_subscription_product($product)
            : false;

        if ($subscriptionEnabled && $isSubscriptionProduct) {
            if ($context === 'shop') {
                return !$product->is_type('variable-subscription') &&
                    !$product->is_type('variable') &&
                    !$product->is_type('grouped') &&
                    !$product->is_type('external');
            }

            return !$product->is_type('variable-subscription');
        }

        if ($context === 'shop') {
            return $product->is_type('simple') || $product->is_type('variation');
        }

        return $product->is_type('simple') ||
            $product->is_type('variation') ||
            $product->is_type('variable');
    }
}

if (!function_exists('krepling_render_html_attributes')) {
    function krepling_render_html_attributes(array $attributes)
    {
        $rendered = [];

        foreach ($attributes as $name => $value) {
            if ($value === null || $value === '') {
                continue;
            }

            $rendered[] = sprintf(
                '%1$s="%2$s"',
                esc_attr((string) $name),
                esc_attr((string) $value)
            );
        }

        return implode(' ', $rendered);
    }
}

if (!function_exists('krepling_get_apple_pay_markup')) {
    function krepling_get_apple_pay_markup($context = 'default', $product = null, $order = null)
    {
        $context_class = sanitize_html_class((string) $context);
        $currency = function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : 'CAD';
        $total = '0.00';
        $button_type = krepling_get_apple_pay_button_type($context_class);
        $subscriptionData = [];
        $attributes = [
            'data-krepling-apple-pay' => '1',
            'data-krepling-context' => $context_class,
            'data-krepling-currency-code' => $currency,
            'data-krepling-button-type' => $button_type,
        ];

        if ($context === 'cart' && function_exists('WC') && WC()->cart) {
            if (
                krepling_apple_pay_subscriptions_enabled() &&
                function_exists('krepling_subscriptions_cart_contains_subscription') &&
                krepling_subscriptions_cart_contains_subscription()
            ) {
                $subscriptionData = krepling_apple_pay_get_cart_subscription_request_data();

                if (empty($subscriptionData)) {
                    krepling_apple_pay_debug_log('cart_markup.skipped_subscription_guard', [
                        'context' => $context_class,
                        'reason' => 'subscription_cart_context_unavailable',
                    ]);

                    return '';
                }

                $attributes['data-krepling-subscription'] = wp_json_encode($subscriptionData);
            }

            $cart_summary = krepling_get_apple_pay_cart_summary();
            $total = $cart_summary['total'];
            $attributes['data-krepling-subtotal'] = $cart_summary['subtotal'];
            $attributes['data-krepling-discount'] = $cart_summary['discount'];
            $attributes['data-krepling-shipping'] = $cart_summary['shipping'];
            $attributes['data-krepling-tax'] = $cart_summary['tax'];
        }

        if ($product instanceof WC_Product) {
            $total = krepling_format_apple_pay_amount(
                krepling_apple_pay_get_product_initial_total($product)
            );
            $attributes['data-krepling-product-id'] = $product->get_id();
            $attributes['data-krepling-product-type'] = $product->get_type();
            $attributes['data-krepling-product-name'] = $product->get_name();
            $attributes['data-krepling-product-url'] = $product->get_permalink();

            if (krepling_apple_pay_subscriptions_enabled()) {
                $subscriptionData = krepling_apple_pay_get_product_subscription_request_data($product);
                if (!empty($subscriptionData)) {
                    $attributes['data-krepling-subscription'] = wp_json_encode($subscriptionData);
                }
            }
        }

        if ($order instanceof WC_Order) {
            $total = krepling_format_apple_pay_amount($order->get_total());
            $attributes['data-krepling-order-id'] = $order->get_id();
            $attributes['data-krepling-order-key'] = $order->get_order_key();

            if (krepling_apple_pay_subscriptions_enabled()) {
                $subscriptionData = krepling_apple_pay_build_order_subscription_request_data($order);
                if (!empty($subscriptionData)) {
                    $attributes['data-krepling-subscription'] = wp_json_encode($subscriptionData);
                }
            }
        }

        $attributes['data-krepling-display-total'] = $total;

        return sprintf(
            '<div class="krepling-apple-pay krepling-apple-pay--classic krepling-apple-pay--%1$s" %2$s><div class="krepling-apple-pay__native"><apple-pay-button class="krepling-apple-pay__element" buttonstyle="black" type="%3$s" locale="%4$s" aria-hidden="true" tabindex="-1"></apple-pay-button><button type="button" class="krepling-apple-pay__trigger" aria-label="%5$s"></button></div><div class="krepling-apple-pay__status" aria-live="polite"></div></div>',
            esc_attr($context_class),
            krepling_render_html_attributes($attributes),
            esc_attr($button_type),
            esc_attr(krepling_get_apple_pay_locale()),
            esc_attr__('Apple Pay', 'krepling-pay-for-woocommerce')
        );
    }
}

