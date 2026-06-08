<?php

defined('ABSPATH') || exit;

if (!function_exists('krepling_create_apple_pay_order')) {
    function krepling_create_apple_pay_order(array $source, array $payment)
    {
        if (($source['mode'] ?? 'cart') === 'subscription_change_payment') {
            return krepling_create_apple_pay_change_payment_order($source);
        }

        if (($source['mode'] ?? 'cart') === 'single_product') {
            return krepling_create_apple_pay_single_product_order($source, $payment);
        }

        return krepling_create_apple_pay_cart_order($payment);
    }
}

if (!function_exists('krepling_create_apple_pay_change_payment_order')) {
    function krepling_create_apple_pay_change_payment_order(array $source)
    {
        $orderId = absint($source['order_id'] ?? 0);
        if ($orderId < 1) {
            return new WP_Error(
                'krepling_apple_pay_missing_change_payment_order',
                __('Apple Pay could not determine which subscription should be updated.', 'krepling-pay-for-woocommerce'),
                ['status' => 400]
            );
        }

        $order = wc_get_order($orderId);
        if (!($order instanceof WC_Order)) {
            return new WP_Error(
                'krepling_apple_pay_invalid_change_payment_order',
                __('The selected subscription could not be loaded for Apple Pay.', 'krepling-pay-for-woocommerce'),
                ['status' => 404]
            );
        }

        $orderKey = sanitize_text_field((string) ($source['order_key'] ?? ''));
        if ($orderKey !== '' && !hash_equals((string) $order->get_order_key(), $orderKey)) {
            return new WP_Error(
                'krepling_apple_pay_change_payment_order_key_mismatch',
                __('Apple Pay could not verify the selected subscription. Refresh the page and try again.', 'krepling-pay-for-woocommerce'),
                ['status' => 403]
            );
        }

        if (
            !function_exists('krepling_subscriptions_is_subscription_order') ||
            !krepling_subscriptions_is_subscription_order($order)
        ) {
            return new WP_Error(
                'krepling_apple_pay_change_payment_requires_subscription',
                __('Apple Pay payment-method changes are only supported for active subscriptions.', 'krepling-pay-for-woocommerce'),
                ['status' => 422]
            );
        }

        $currentUserId = get_current_user_id();
        $ownsOrder = $currentUserId > 0 && absint($order->get_customer_id()) === $currentUserId;
        if (!$ownsOrder && !current_user_can('manage_woocommerce')) {
            return new WP_Error(
                'krepling_apple_pay_change_payment_forbidden',
                __('You are not allowed to update this subscription with Apple Pay.', 'krepling-pay-for-woocommerce'),
                ['status' => 403]
            );
        }

        return $order;
    }
}

if (!function_exists('krepling_build_apple_pay_service_payload')) {
    function krepling_build_apple_pay_service_payload(WC_Order $order, array $payment, array $details = [])
    {
        $payment = json_decode(wp_json_encode($payment), true);
        $payment = is_array($payment) ? $payment : [];
        $details = krepling_sanitize_apple_pay_details($details);

        $payment_data = $payment['token']['paymentData'] ?? null;
        if (!is_array($payment_data) || empty($payment_data['data']) || empty($payment_data['signature'])) {
            return new WP_Error(
                'krepling_apple_pay_missing_payment_token',
                __('Apple Pay did not return a usable payment token. Please try again.', 'krepling-pay-for-woocommerce'),
                ['status' => 422]
            );
        }

        $billing_address = function_exists('krepling_wc_block_payment_order_address')
            ? krepling_wc_block_payment_order_address($order, 'billing')
            : [
                'address1' => trim((string) $order->get_billing_address_1()),
                'address2' => trim((string) $order->get_billing_address_2()),
                'city' => trim((string) $order->get_billing_city()),
                'state' => trim((string) $order->get_billing_state()),
                'postcode' => trim((string) $order->get_billing_postcode()),
                'country' => strtoupper(trim((string) $order->get_billing_country())),
            ];
        $totals = function_exists('krepling_wc_block_payment_order_totals')
            ? krepling_wc_block_payment_order_totals($order)
            : ['total' => number_format((float) $order->get_total(), 2, '.', '')];
        $customer_email = sanitize_email((string) $order->get_billing_email());
        $customer_phone = preg_replace('/\D+/', '', (string) $order->get_billing_phone());
        $card_holder_name = trim(
            sanitize_text_field((string) ($payment['billingContact']['givenName'] ?? '')) . ' ' .
            sanitize_text_field((string) ($payment['billingContact']['familyName'] ?? ''))
        );
        $customer_name = function_exists('krepling_wc_block_payment_order_full_name')
            ? krepling_wc_block_payment_order_full_name($order, ['card_holder_name' => $card_holder_name])
            : trim((string) $order->get_formatted_billing_full_name());
        $order_reference = (string) ($order->get_order_key() ?: $order->get_id());

        if (!is_email($customer_email)) {
            return new WP_Error(
                'krepling_apple_pay_missing_email',
                __('Apple Pay requires a valid billing email address.', 'krepling-pay-for-woocommerce'),
                ['status' => 422]
            );
        }

        if ($customer_name === '') {
            return new WP_Error(
                'krepling_apple_pay_missing_name',
                __('Apple Pay requires a customer name.', 'krepling-pay-for-woocommerce'),
                ['status' => 422]
            );
        }

        if (
            $billing_address['address1'] === '' ||
            $billing_address['city'] === '' ||
            $billing_address['state'] === '' ||
            $billing_address['postcode'] === '' ||
            $billing_address['country'] === ''
        ) {
            return new WP_Error(
                'krepling_apple_pay_missing_billing_address',
                __('Apple Pay requires a complete billing address.', 'krepling-pay-for-woocommerce'),
                ['status' => 422]
            );
        }

        $payload = [
            'payment_method_type' => 'apple_pay',
            'order_reference' => $order_reference,
            'order_id' => (string) $order->get_id(),
            'amount' => (string) ($totals['total'] ?? number_format((float) $order->get_total(), 2, '.', '')),
            'currency' => (string) ($order->get_currency() ?: get_woocommerce_currency()),
            'customer_email' => $customer_email,
            'customer_name' => $customer_name,
            'customer_phone' => $customer_phone,
            'billing_address_line1' => (string) $billing_address['address1'],
            'billing_address_line2' => (string) ($billing_address['address2'] ?? ''),
            'billing_city' => (string) $billing_address['city'],
            'billing_state' => (string) $billing_address['state'],
            'billing_postcode' => (string) $billing_address['postcode'],
            'billing_country' => (string) $billing_address['country'],
            'apple_pay_payment' => $payment,
        ];

        if (krepling_has_apple_pay_details($details)) {
            $payload['apple_pay_details'] = $details;
        }

        return $payload;
    }
}

if (!function_exists('krepling_create_apple_pay_cart_order')) {
    function krepling_create_apple_pay_cart_order($payment)
    {
        $cart = krepling_get_loaded_apple_pay_cart();

        if (!$cart || $cart->is_empty()) {
            return new WP_Error(
                'krepling_apple_pay_empty_cart',
                __('Your cart is empty.', 'krepling-pay-for-woocommerce'),
                ['status' => 400]
            );
        }

        $checkout = WC()->checkout();

        if (!$checkout) {
            return new WP_Error(
                'krepling_apple_pay_checkout_unavailable',
                __('WooCommerce checkout is unavailable.', 'krepling-pay-for-woocommerce'),
                ['status' => 500]
            );
        }

        $order_id = $checkout->create_order(krepling_build_apple_pay_checkout_data($payment));

        if (is_wp_error($order_id)) {
            return $order_id;
        }

        $order = wc_get_order($order_id);

        if (!($order instanceof WC_Order)) {
            return new WP_Error(
                'krepling_apple_pay_order_not_created',
                __('Unable to create the Apple Pay order.', 'krepling-pay-for-woocommerce'),
                ['status' => 500]
            );
        }

        $order->set_payment_method('krepling');
        $order->set_payment_method_title('Apple Pay');
        $order->set_created_via('krepling_apple_pay');
        $order->save();

        if (
            krepling_apple_pay_subscriptions_enabled() &&
            function_exists('krepling_subscriptions_cart_contains_subscription') &&
            krepling_subscriptions_cart_contains_subscription()
        ) {
            $subscriptionItems = [];

            foreach ($cart->get_cart() as $cartItem) {
                $cartProduct = $cartItem['data'] ?? null;

                if ($cartProduct instanceof WC_Product && krepling_apple_pay_is_subscription_product($cartProduct)) {
                    $subscriptionItems[] = $cartItem;
                }
            }

            if (count($subscriptionItems) === 1) {
                $subscriptionItem = $subscriptionItems[0];
                $subscriptionProduct = $subscriptionItem['data'] ?? null;
                $subscriptionQuantity = max(1, absint($subscriptionItem['quantity'] ?? 1));
                $subscriptionArgs = [];

                if (!empty($subscriptionItem['variation']) && is_array($subscriptionItem['variation'])) {
                    $subscriptionArgs['variation'] = $subscriptionItem['variation'];
                }

                if ($subscriptionProduct instanceof WC_Product) {
                    $subscription = krepling_apple_pay_create_linked_subscription_for_order(
                        $order,
                        $subscriptionProduct,
                        $subscriptionQuantity,
                        $subscriptionArgs
                    );

                    if (is_wp_error($subscription)) {
                        $order->add_order_note(
                            'Krepling Apple Pay subscription preflight failed: ' .
                            sanitize_text_field($subscription->get_error_message())
                        );
                        $order->save();

                        return $subscription;
                    }
                }
            }
        }

        return $order;
    }
}

if (!function_exists('krepling_apple_pay_build_subscription_dates')) {
    function krepling_apple_pay_build_subscription_dates($product)
    {
        if (!class_exists('WC_Subscriptions_Product')) {
            return [];
        }

        $dates = [];
        $trialEnd = WC_Subscriptions_Product::get_trial_expiration_date($product);
        $nextPayment = WC_Subscriptions_Product::get_first_renewal_payment_date($product);
        $end = WC_Subscriptions_Product::get_expiration_date($product);

        if (is_string($trialEnd) && $trialEnd !== '') {
            $dates['trial_end'] = $trialEnd;
        }

        if (is_string($nextPayment) && $nextPayment !== '') {
            $dates['next_payment'] = $nextPayment;
        }

        if (is_string($end) && $end !== '') {
            $dates['end'] = $end;
        }

        return $dates;
    }
}

if (!function_exists('krepling_apple_pay_get_existing_linked_subscription')) {
    function krepling_apple_pay_get_existing_linked_subscription(WC_Order $order)
    {
        if (!function_exists('wcs_get_subscriptions_for_order')) {
            return null;
        }

        $subscriptions = wcs_get_subscriptions_for_order($order, ['order_type' => 'parent']);
        if (empty($subscriptions)) {
            $subscriptions = wcs_get_subscriptions_for_order($order);
        }

        $subscription = reset($subscriptions);

        return $subscription instanceof WC_Subscription ? $subscription : null;
    }
}

if (!function_exists('krepling_apple_pay_create_linked_subscription_for_order')) {
    function krepling_apple_pay_create_linked_subscription_for_order(
        WC_Order $order,
        WC_Product $product,
        $quantity = 1,
        array $addProductArgs = []
    ) {
        $existingSubscription = krepling_apple_pay_get_existing_linked_subscription($order);
        if ($existingSubscription instanceof WC_Subscription) {
            return $existingSubscription;
        }

        if (
            !function_exists('wcs_create_subscription') ||
            !class_exists('WC_Subscription') ||
            !class_exists('WC_Subscriptions_Product')
        ) {
            return new WP_Error(
                'krepling_apple_pay_subscription_unavailable',
                __('WooCommerce Subscriptions is required to create Apple Pay subscription records.', 'krepling-pay-for-woocommerce'),
                ['status' => 501]
            );
        }

        $subscription = wcs_create_subscription([
            'order_id' => $order->get_id(),
            'status' => 'pending',
            'billing_period' => WC_Subscriptions_Product::get_period($product),
            'billing_interval' => max(1, absint(WC_Subscriptions_Product::get_interval($product))),
            'customer_id' => $order->get_customer_id(),
        ]);

        if (is_wp_error($subscription)) {
            return $subscription;
        }

        if (!($subscription instanceof WC_Subscription)) {
            return new WP_Error(
                'krepling_apple_pay_subscription_invalid',
                __('Apple Pay could not create the linked subscription record.', 'krepling-pay-for-woocommerce'),
                ['status' => 500]
            );
        }

        try {
            $subscription->set_created_via('krepling_apple_pay');
            $subscription->set_currency($order->get_currency());
            $subscription->set_prices_include_tax($order->get_prices_include_tax());
            $subscription->set_payment_method('krepling');
            $subscription->set_payment_method_title('Apple Pay');
            $subscription->set_customer_ip_address($order->get_customer_ip_address());
            $subscription->set_customer_user_agent($order->get_customer_user_agent());
            $subscription->set_address($order->get_address('billing'), 'billing');
            $subscription->set_address($order->get_address('shipping'), 'shipping');
            $subscription->add_product($product, max(1, absint($quantity)), $addProductArgs);

            $dates = krepling_apple_pay_build_subscription_dates($product);
            if (!empty($dates) && is_callable([$subscription, 'update_dates'])) {
                $subscription->update_dates($dates);
            }

            $subscription->calculate_totals();
            $subscription->save();

            $order->update_meta_data('_krepling_apple_pay_subscription_id', $subscription->get_id());
            $order->save();

            if (function_exists('krepling_subscriptions_handle_checkout_created_subscription')) {
                krepling_subscriptions_handle_checkout_created_subscription($subscription);
            }

            // TODO: remove Apple Pay linked-subscription creation debug logging after the recurring subscription rollout is stable.
            krepling_apple_pay_debug_log('subscription_record.created', [
                'order_id' => $order->get_id(),
                'subscription_id' => $subscription->get_id(),
                'product_id' => $product->get_id(),
                'quantity' => max(1, absint($quantity)),
                'dates' => $dates,
            ]);

            return $subscription;
        } catch (Throwable $throwable) {
            $order->add_order_note(
                'Krepling Apple Pay could not create the linked subscription record: ' .
                sanitize_text_field($throwable->getMessage())
            );
            $order->save();

            // TODO: remove Apple Pay linked-subscription failure logging after the recurring subscription rollout is stable.
            krepling_apple_pay_debug_log('subscription_record.create_failed', [
                'order_id' => $order->get_id(),
                'subscription_id' => $subscription->get_id(),
                'product_id' => $product->get_id(),
                'message' => $throwable->getMessage(),
            ]);

            return new WP_Error(
                'krepling_apple_pay_subscription_create_failed',
                __('Apple Pay could not create the linked subscription record. Please try again.', 'krepling-pay-for-woocommerce'),
                ['status' => 500]
            );
        }
    }
}

if (!function_exists('krepling_create_apple_pay_single_product_order')) {
    function krepling_create_apple_pay_single_product_order(array $source, $payment)
    {
        $product_id = absint($source['product_id'] ?? 0);
        $variation_id = absint($source['variation_id'] ?? 0);
        $quantity = max(1, absint($source['quantity'] ?? 1));
        $product = wc_get_product($variation_id ?: $product_id);

        if (!($product instanceof WC_Product)) {
            return new WP_Error(
                'krepling_apple_pay_invalid_product',
                __('The selected product is unavailable for Apple Pay.', 'krepling-pay-for-woocommerce'),
                ['status' => 400]
            );
        }

        if (!$product->is_purchasable() || !$product->is_in_stock()) {
            return new WP_Error(
                'krepling_apple_pay_product_unavailable',
                __('The selected product cannot be purchased with Apple Pay right now.', 'krepling-pay-for-woocommerce'),
                ['status' => 400]
            );
        }

        if ($product->is_type('variable')) {
            return new WP_Error(
                'krepling_apple_pay_variation_required',
                __('Select product options before using Apple Pay.', 'krepling-pay-for-woocommerce'),
                ['status' => 400]
            );
        }

        $order = wc_create_order(['customer_id' => get_current_user_id()]);

        if (is_wp_error($order)) {
            return $order;
        }

        $checkout_data = krepling_build_apple_pay_checkout_data($payment);
        $billing_fields = [
            'first_name', 'last_name', 'address_1', 'address_2', 'city',
            'state', 'postcode', 'country', 'email', 'phone',
        ];
        $shipping_fields = [
            'first_name', 'last_name', 'address_1', 'address_2', 'city',
            'state', 'postcode', 'country',
        ];

        $billing_address = [];
        $shipping_address = [];

        foreach ($billing_fields as $field) {
            $key = 'billing_' . $field;
            $billing_address[$field] = $checkout_data[$key] ?? '';
        }

        foreach ($shipping_fields as $field) {
            $key = 'shipping_' . $field;
            $shipping_address[$field] = $checkout_data[$key] ?? '';
        }

        $order->set_address($billing_address, 'billing');
        $order->set_address($shipping_address, 'shipping');

        $order->set_created_via('krepling_apple_pay');
        $order->set_currency(function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : 'CAD');
        $order->set_prices_include_tax('yes' === get_option('woocommerce_prices_include_tax'));
        $order->set_customer_ip_address(class_exists('WC_Geolocation') ? WC_Geolocation::get_ip_address() : '');
        $order->set_customer_user_agent(function_exists('wc_get_user_agent') ? wc_get_user_agent() : '');
        $order->set_payment_method('krepling');
        $order->set_payment_method_title('Apple Pay');

        $add_product_args = [];
        if (!empty($source['variation'])) {
            $add_product_args['variation'] = $source['variation'];
        }

        $order->add_product($product, $quantity, $add_product_args);
        $order->calculate_totals();
        $order->save();

        if (
            krepling_apple_pay_subscriptions_enabled() &&
            function_exists('krepling_apple_pay_is_subscription_product') &&
            krepling_apple_pay_is_subscription_product($product)
        ) {
            $subscription = krepling_apple_pay_create_linked_subscription_for_order(
                $order,
                $product,
                $quantity,
                $add_product_args
            );

            if (is_wp_error($subscription)) {
                $order->add_order_note(
                    'Krepling Apple Pay subscription preflight failed: ' .
                    sanitize_text_field($subscription->get_error_message())
                );
                $order->save();

                return $subscription;
            }
        }

        return $order;
    }
}

if (!function_exists('krepling_apple_pay_transaction_identifier')) {
    function krepling_apple_pay_transaction_identifier($payment)
    {
        $payment = is_array($payment) ? $payment : [];
        $identifier = sanitize_text_field((string) ($payment['transactionIdentifier'] ?? ''));

        if ($identifier !== '') {
            return $identifier;
        }

        $header_transaction_id = sanitize_text_field((string) ($payment['token']['paymentData']['header']['transactionId'] ?? ''));

        if ($header_transaction_id !== '') {
            return $header_transaction_id;
        }

        return 'applepay-' . gmdate('YmdHis') . '-' . wp_generate_password(6, false, false);
    }
}

if (!function_exists('krepling_process_apple_pay_subscription_checkout')) {
    function krepling_process_apple_pay_subscription_checkout(
        WC_Order $order,
        array $source,
        array $payment,
        array $details = [],
        array $clientRecurringContext = []
    ) {
        if (!function_exists('krepling_subscriptions_process_apple_pay_order_or_throw')) {
            return new WP_Error(
                'krepling_apple_pay_subscription_processor_missing',
                __('Apple Pay subscription processing is not available in this build.', 'krepling-pay-for-woocommerce'),
                ['status' => 501]
            );
        }

        try {
            // TODO: remove Apple Pay subscription routing debug logging after the recurring subscription rollout is stable.
            krepling_apple_pay_debug_log('authorize.subscription_route.start', [
                'order_id' => $order->get_id(),
                'source' => $source,
                'client_recurring_context' => $clientRecurringContext,
            ]);

            $result = krepling_subscriptions_process_apple_pay_order_or_throw(
                $order,
                $payment,
                $details,
                $source,
                $clientRecurringContext
            );

            if (
                ($source['mode'] ?? 'cart') === 'cart' &&
                function_exists('WC') &&
                WC()->cart
            ) {
                WC()->cart->empty_cart();
            }

            return rest_ensure_response([
                'success' => true,
                'message' => __('Apple Pay subscription checkout completed successfully.', 'krepling-pay-for-woocommerce'),
                'order_id' => $order->get_id(),
                'redirect_url' => !empty($result['redirect']) ? (string) $result['redirect'] : $order->get_checkout_order_received_url(),
                'transaction_id' => !empty($result['transaction_id']) ? (string) $result['transaction_id'] : (string) $order->get_transaction_id(),
                'result_type' => !empty($result['result_type']) ? (string) $result['result_type'] : 'subscription_signup',
            ]);
        } catch (Throwable $throwable) {
            $failureContext = function_exists('krepling_subscriptions_get_last_api_failure')
                ? krepling_subscriptions_get_last_api_failure()
                : [];
            $status = absint($failureContext['http_status'] ?? 0);

            if (function_exists('krepling_subscriptions_build_api_failure_order_note')) {
                $order->add_order_note(
                    krepling_subscriptions_build_api_failure_order_note(
                        'Krepling Apple Pay subscription checkout failed:',
                        $throwable->getMessage()
                    )
                );
            } else {
                $order->add_order_note(
                    'Krepling Apple Pay subscription checkout failed: ' .
                    sanitize_text_field($throwable->getMessage())
                );
            }

            $order->save();

            // TODO: remove Apple Pay subscription failure debug logging after the recurring subscription rollout is stable.
            krepling_apple_pay_debug_log('authorize.subscription_route.failed', [
                'order_id' => $order->get_id(),
                'message' => $throwable->getMessage(),
                'failure_context' => $failureContext,
            ]);

            return new WP_Error(
                'krepling_apple_pay_subscription_checkout_failed',
                $throwable->getMessage(),
                ['status' => $status > 0 ? $status : 422]
            );
        }
    }
}

