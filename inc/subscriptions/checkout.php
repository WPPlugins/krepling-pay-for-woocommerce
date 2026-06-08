<?php

defined('ABSPATH') || exit;

if (!function_exists('krepling_subscriptions_process_renewal_payment_api')) {
    function krepling_subscriptions_process_renewal_payment_api(
        WC_Order $order,
        array $baseMeta,
        array $cardSnapshot = []
    ) {
        $sourceMeta = krepling_subscriptions_fill_missing_recurring_meta_from_sources($order, []);
        $baseMeta = krepling_subscriptions_merge_selected_payment_meta_with_sources(
            array_merge(
                krepling_subscriptions_get_recurring_meta($order),
                $baseMeta
            ),
            $sourceMeta,
            sanitize_key((string) ($baseMeta['payment_source'] ?? 'renewal'))
        );
        $baseMeta['customer_id'] = krepling_subscriptions_ensure_customer_id($baseMeta, $order);
        $baseMeta = krepling_subscriptions_normalize_payment_identifiers($baseMeta);

        if ((float) $order->get_total() <= 0) {
            return array_merge($baseMeta, [
                'payment_source' => sanitize_key((string) ($baseMeta['payment_source'] ?? '')),
            ]);
        }

        if (empty($baseMeta['customer_id'])) {
            throw new Exception(esc_html__('Krepling customer details are missing. Please update the subscription payment method and try again.', 'krepling-pay-for-woocommerce'));
        }

        $paymentMethodId = sanitize_text_field((string) ($baseMeta['payment_method_id'] ?? ''));

        if (!krepling_subscriptions_is_payment_method_id($paymentMethodId)) {
            throw new Exception(esc_html__('This subscription is still linked to a legacy saved card. Enter the card details again once to reconnect it for subscription renewals.', 'krepling-pay-for-woocommerce'));
        }

        $payload = array_merge(krepling_subscriptions_build_payload_base($order), [
            'paymentSourceType' => sanitize_key((string) ($baseMeta['payment_source'] ?? '')) === 'apple_pay'
                ? 'apple_pay'
                : 'card',
            'customerId' => $baseMeta['customer_id'],
            'paymentMethodId' => $paymentMethodId,
            'amount' => [
                'currency' => $order->get_currency() ?: get_woocommerce_currency(),
                'value' => number_format((float) $order->get_total(), 2, '.', ''),
            ],
            'transactionContext' => [
                'type' => 'subscription_renewal',
                'initiator' => 'merchant',
                'offSession' => true,
                'initialTransactionId' => sanitize_text_field((string) ($baseMeta['initial_transaction_id'] ?? '')),
                'networkTransactionId' => sanitize_text_field((string) ($baseMeta['network_transaction_id'] ?? '')),
            ],
            'woo' => krepling_subscriptions_build_renewal_woo_context($order),
            'idempotencyKey' => krepling_subscriptions_build_idempotency_key(
                'subscription_manual_renewal_payment',
                $order,
                [$paymentMethodId]
            ),
        ]);

        // TODO: remove subscription checkout debug logging after the renewal checkout implementation is stable.
        krepling_subscriptions_debug_log('renewal_checkout.payment_request', [
            'order_id' => $order->get_id(),
            'customer_id' => sanitize_text_field((string) ($baseMeta['customer_id'] ?? '')),
            'payment_method_id' => $paymentMethodId,
            'payment_source' => sanitize_key((string) ($baseMeta['payment_source'] ?? '')),
            'payment_source_type' => sanitize_key((string) ($baseMeta['payment_source'] ?? '')) === 'apple_pay'
                ? 'apple_pay'
                : 'card',
        ]);

        $response = krepling_subscriptions_subscription_api_request(
            '/checkout/subscription/renewal-payment',
            $payload
        );

        krepling_subscriptions_assert_subscription_api_success(
            $response,
            esc_html__('Krepling renewal payment failed.', 'krepling-pay-for-woocommerce')
        );

        $transactionId = krepling_subscriptions_extract_transaction_id($response);
        if ($transactionId !== '') {
            $order->set_transaction_id($transactionId);
        }

        // TODO: remove subscription checkout debug logging after the renewal checkout implementation is stable.
        krepling_subscriptions_debug_log('renewal_checkout.payment_response', [
            'order_id' => $order->get_id(),
            'transaction_id' => $transactionId,
            'status' => krepling_subscriptions_extract_response_status($response),
            'payment_method_id' => $paymentMethodId,
        ]);

        return krepling_subscriptions_subscription_api_response_to_meta(
            $order,
            $response,
            $baseMeta,
            $cardSnapshot
        );
    }
}

if (!function_exists('krepling_subscriptions_process_apple_pay_subscription_api')) {
    function krepling_subscriptions_process_apple_pay_subscription_api(
        WC_Order $order,
        array $payment,
        array $details = [],
        array $source = [],
        array $clientRecurringContext = [],
        array $baseMeta = []
    ) {
        if (!krepling_subscriptions_apple_pay_feature_enabled()) {
            throw new Exception(esc_html__('Apple Pay subscriptions are not enabled in this environment yet.', 'krepling-pay-for-woocommerce'));
        }

        $sourceMeta = krepling_subscriptions_fill_missing_recurring_meta_from_sources($order, []);
        $baseMeta = array_merge(
            krepling_subscriptions_get_recurring_meta($order),
            $baseMeta,
            [
                'payment_source' => 'apple_pay',
            ]
        );
        $baseMeta = krepling_subscriptions_merge_selected_payment_meta_with_sources(
            $baseMeta,
            $sourceMeta,
            'apple_pay'
        );
        $baseMeta['customer_id'] = krepling_subscriptions_ensure_customer_id($baseMeta, $order);
        $baseMeta = krepling_subscriptions_normalize_payment_identifiers($baseMeta);

        $customerPayload = krepling_subscriptions_build_customer_payload($order, $baseMeta);
        $payloadBase = krepling_subscriptions_build_payload_base($order);
        $applePayPayloadFields = krepling_subscriptions_build_apple_pay_payload_fields(
            $order,
            $payment,
            $details,
            $source,
            $clientRecurringContext
        );
        $cardSnapshot = krepling_subscriptions_build_apple_pay_card_snapshot($payment, $baseMeta);

        // TODO: remove Apple Pay subscription debug logging after the recurring Apple Pay rollout is stable.
        krepling_subscriptions_debug_log('apple_pay.resolution', [
            'order_id' => $order->get_id(),
            'source_meta' => krepling_subscriptions_debug_meta_summary($sourceMeta),
            'resolved_meta' => krepling_subscriptions_debug_meta_summary($baseMeta),
            'source' => $source,
            'has_details' => function_exists('krepling_has_apple_pay_details')
                ? krepling_has_apple_pay_details($details)
                : !empty($details),
            'recurring_context_keys' => array_keys(
                isset($applePayPayloadFields['applePayRecurringContext']) && is_array($applePayPayloadFields['applePayRecurringContext'])
                    ? $applePayPayloadFields['applePayRecurringContext']
                    : []
            ),
            'is_subscription_object' => krepling_subscriptions_is_subscription_order($order),
            'order_contains_subscription' => krepling_subscriptions_order_contains_subscription($order),
            'order_contains_renewal' => krepling_subscriptions_order_contains_renewal($order),
        ]);

        if (krepling_subscriptions_is_subscription_order($order)) {
            if ($baseMeta['customer_id'] === '') {
                $endpoint = '/checkout/subscription/payment-method/setup';
                $payload = array_merge($payloadBase, $applePayPayloadFields, [
                    'customer' => $customerPayload,
                    'transactionContext' => [
                        'type' => 'subscription_payment_method_setup',
                        'initiator' => 'customer',
                        'offSession' => false,
                    ],
                    'idempotencyKey' => krepling_subscriptions_build_idempotency_key(
                        'subscription_setup_apple_pay_for_existing_subscription',
                        $order
                    ),
                ]);
            } else {
                $currentPaymentMethodId = sanitize_text_field((string) ($baseMeta['payment_method_id'] ?? ''));
                $endpoint = '/checkout/subscription/payment-method/change';
                $payload = array_merge($payloadBase, $applePayPayloadFields, [
                    'customerId' => $baseMeta['customer_id'],
                    'billingAddress' => krepling_subscriptions_build_billing_address_payload($order, false),
                    'transactionContext' => [
                        'type' => 'subscription_payment_method_change',
                        'initiator' => 'customer',
                        'offSession' => false,
                    ],
                    'idempotencyKey' => krepling_subscriptions_build_idempotency_key(
                        'subscription_change_payment_method_apple_pay',
                        $order
                    ),
                ]);

                if (krepling_subscriptions_is_payment_method_id($currentPaymentMethodId)) {
                    $payload['paymentMethodId'] = $currentPaymentMethodId;
                }

                // TODO: remove Apple Pay change-payment preflight logging after the recurring Apple Pay rollout is stable.
                krepling_subscriptions_debug_log('apple_pay.payment_method_change.preflight', [
                    'order_id' => $order->get_id(),
                    'endpoint' => $endpoint,
                    'customer_id' => sanitize_text_field((string) ($baseMeta['customer_id'] ?? '')),
                    'payment_method_id' => krepling_subscriptions_debug_identifier_summary($currentPaymentMethodId),
                    'is_subscription_object' => true,
                    'order_contains_renewal' => false,
                ]);
            }

            $response = krepling_subscriptions_subscription_api_request($endpoint, $payload);
            krepling_subscriptions_assert_subscription_api_success(
                $response,
                __('Unable to update the Apple Pay subscription payment method.', 'krepling-pay-for-woocommerce')
            );

            return krepling_subscriptions_subscription_api_response_to_meta(
                $order,
                $response,
                $baseMeta,
                $cardSnapshot
            );
        }

        if (krepling_subscriptions_order_contains_renewal($order)) {
            $renewalPayloadBase = array_merge($payloadBase, [
                'woo' => krepling_subscriptions_build_renewal_woo_context($order),
            ]);

            if ($baseMeta['customer_id'] === '') {
                $setupEndpoint = '/checkout/subscription/payment-method/setup';
                $setupPayload = array_merge($renewalPayloadBase, $applePayPayloadFields, [
                    'customer' => $customerPayload,
                    'transactionContext' => [
                        'type' => 'subscription_payment_method_setup',
                        'initiator' => 'customer',
                        'offSession' => false,
                    ],
                    'idempotencyKey' => krepling_subscriptions_build_idempotency_key(
                        'subscription_setup_apple_pay_for_manual_renewal',
                        $order
                    ),
                ]);
            } else {
                $currentPaymentMethodId = sanitize_text_field((string) ($baseMeta['payment_method_id'] ?? ''));
                $setupEndpoint = '/checkout/subscription/payment-method/change';
                $setupPayload = array_merge($renewalPayloadBase, $applePayPayloadFields, [
                    'customerId' => $baseMeta['customer_id'],
                    'billingAddress' => krepling_subscriptions_build_billing_address_payload($order, false),
                    'transactionContext' => [
                        'type' => 'subscription_payment_method_change',
                        'initiator' => 'customer',
                        'offSession' => false,
                    ],
                    'idempotencyKey' => krepling_subscriptions_build_idempotency_key(
                        'subscription_change_payment_method_apple_pay_for_manual_renewal',
                        $order
                    ),
                ]);

                if (krepling_subscriptions_is_payment_method_id($currentPaymentMethodId)) {
                    $setupPayload['paymentMethodId'] = $currentPaymentMethodId;
                }

                // TODO: remove Apple Pay change-payment preflight logging after the recurring Apple Pay rollout is stable.
                krepling_subscriptions_debug_log('apple_pay.payment_method_change.preflight', [
                    'order_id' => $order->get_id(),
                    'endpoint' => $setupEndpoint,
                    'customer_id' => sanitize_text_field((string) ($baseMeta['customer_id'] ?? '')),
                    'payment_method_id' => krepling_subscriptions_debug_identifier_summary($currentPaymentMethodId),
                    'is_subscription_object' => false,
                    'order_contains_renewal' => true,
                ]);
            }

            $setupResponse = krepling_subscriptions_subscription_api_request(
                $setupEndpoint,
                $setupPayload
            );
            krepling_subscriptions_assert_subscription_api_success(
                $setupResponse,
                __('Unable to save the Apple Pay payment method for the renewal payment.', 'krepling-pay-for-woocommerce')
            );

            $baseMeta = krepling_subscriptions_subscription_api_response_to_meta(
                $order,
                $setupResponse,
                $baseMeta,
                $cardSnapshot
            );

            if ((float) $order->get_total() <= 0) {
                return $baseMeta;
            }

            return krepling_subscriptions_process_renewal_payment_api(
                $order,
                $baseMeta,
                $cardSnapshot
            );
        }

        if ((float) $order->get_total() <= 0) {
            $endpoint = '/checkout/subscription/setup-only';
            $payload = array_merge($payloadBase, $applePayPayloadFields, [
                'customer' => $customerPayload,
                'transactionContext' => [
                    'type' => 'subscription_setup_only',
                    'initiator' => 'customer',
                    'offSession' => false,
                ],
                'idempotencyKey' => krepling_subscriptions_build_idempotency_key(
                    'subscription_setup_only_apple_pay',
                    $order
                ),
            ]);
            $response = krepling_subscriptions_subscription_api_request($endpoint, $payload);
            krepling_subscriptions_assert_subscription_api_success(
                $response,
                __('Unable to save the Apple Pay payment method for future subscription renewals.', 'krepling-pay-for-woocommerce')
            );
        } else {
            $endpoint = '/checkout/subscription/initial-payment';
            $payload = array_merge($payloadBase, $applePayPayloadFields, [
                'amount' => [
                    'currency' => $order->get_currency() ?: get_woocommerce_currency(),
                    'value' => number_format((float) $order->get_total(), 2, '.', ''),
                ],
                'customer' => $customerPayload,
                'saveForFuture' => true,
                'transactionContext' => [
                    'type' => 'subscription_signup',
                    'initiator' => 'customer',
                    'offSession' => false,
                ],
                'idempotencyKey' => krepling_subscriptions_build_idempotency_key(
                    'subscription_initial_payment_apple_pay',
                    $order
                ),
            ]);
            $response = krepling_subscriptions_subscription_api_request($endpoint, $payload);
            krepling_subscriptions_assert_subscription_api_success(
                $response,
                __('Apple Pay payment failed. Please try again.', 'krepling-pay-for-woocommerce')
            );

            $transactionId = krepling_subscriptions_extract_transaction_id($response);
            if ($transactionId !== '') {
                $order->set_transaction_id($transactionId);
            }
        }

        return krepling_subscriptions_subscription_api_response_to_meta(
            $order,
            $response,
            $baseMeta,
            $cardSnapshot
        );
    }
}

if (!function_exists('krepling_subscriptions_process_apple_pay_order_or_throw')) {
    function krepling_subscriptions_process_apple_pay_order_or_throw(
        WC_Order $order,
        array $payment,
        array $details = [],
        array $source = [],
        array $clientRecurringContext = []
    ) {
        $gateway = krepling_subscriptions_get_gateway_instance();

        if (!($gateway instanceof WC_Payment_Gateway)) {
            throw new Exception(esc_html__('Krepling payment gateway is unavailable. Please contact the store administrator.', 'krepling-pay-for-woocommerce'));
        }

        $recurringMeta = krepling_subscriptions_process_apple_pay_subscription_api(
            $order,
            $payment,
            $details,
            $source,
            $clientRecurringContext
        );

        // TODO: remove Apple Pay subscription debug logging after the recurring Apple Pay rollout is stable.
        krepling_subscriptions_debug_log('apple_pay.order_dispatch', [
            'order_id' => $order->get_id(),
            'is_subscription_object' => krepling_subscriptions_is_subscription_order($order),
            'order_contains_subscription' => krepling_subscriptions_order_contains_subscription($order),
            'order_contains_renewal' => krepling_subscriptions_order_contains_renewal($order),
            'recurring_meta' => krepling_subscriptions_debug_meta_summary($recurringMeta),
        ]);

        if (krepling_subscriptions_is_subscription_order($order)) {
            krepling_subscriptions_store_meta_on_targets(
                [$order],
                $recurringMeta,
                $gateway,
                'Krepling Apple Pay recurring payment details updated on the subscription.'
            );

            return [
                'result' => 'success',
                'redirect' => krepling_subscriptions_get_change_payment_redirect_url($order),
                'transaction_id' => (string) $order->get_transaction_id(),
                'result_type' => 'subscription_payment_method_change',
            ];
        }

        $targets = krepling_subscriptions_get_targets_for_order($order);
        if (krepling_subscriptions_order_contains_subscription($order)) {
            $orderTypeNote = 'Krepling Apple Pay subscription sign-up payment confirmed.';
            $resultType = 'subscription_signup';
        } elseif (krepling_subscriptions_order_contains_renewal($order)) {
            $orderTypeNote = 'Krepling Apple Pay renewal payment confirmed.';
            $resultType = 'subscription_renewal';
        } else {
            $orderTypeNote = 'Krepling Apple Pay payment confirmed.';
            $resultType = 'subscription_payment';
        }

        if (!$order->is_paid()) {
            $order->payment_complete((string) $order->get_transaction_id());
        }

        krepling_subscriptions_store_meta_on_targets(
            $targets,
            $recurringMeta,
            $gateway,
            $orderTypeNote
        );
        krepling_subscriptions_schedule_debug_next_payment_for_targets(
            $targets,
            'checkout_success'
        );

        return [
            'result' => 'success',
            'redirect' => $gateway->get_return_url($order),
            'transaction_id' => (string) $order->get_transaction_id(),
            'result_type' => $resultType,
        ];
    }
}

if (!function_exists('krepling_subscriptions_process_new_card_subscription_api')) {
    function krepling_subscriptions_process_new_card_subscription_api(WC_Order $order, array $validatedCard, array $baseMeta = [])
    {
        $sourceMeta = krepling_subscriptions_fill_missing_recurring_meta_from_sources($order, []);
        $baseMeta = array_merge(
            krepling_subscriptions_get_recurring_meta($order),
            $baseMeta
        );
        $baseMeta = krepling_subscriptions_new_card_meta($validatedCard, '', $baseMeta);
        $baseMeta = krepling_subscriptions_merge_selected_payment_meta_with_sources(
            $baseMeta,
            $sourceMeta,
            'new_card'
        );
        $baseMeta['customer_id'] = krepling_subscriptions_ensure_customer_id($baseMeta, $order);
        $baseMeta = krepling_subscriptions_normalize_payment_identifiers($baseMeta);

        // Try to reuse an existing local Woo token for the typed card before falling back to setup.
        $baseMeta = krepling_subscriptions_enrich_recurring_meta_from_customer_tokens($baseMeta);

        // TODO: remove new-card subscription debug logging after the renewal card-change flow is stable.
        krepling_subscriptions_debug_log('new_card.resolution', [
            'order_id' => $order->get_id(),
            'source_meta' => krepling_subscriptions_debug_meta_summary($sourceMeta),
            'resolved_meta' => krepling_subscriptions_debug_meta_summary($baseMeta),
            'order_contains_renewal' => krepling_subscriptions_order_contains_renewal($order),
            'is_subscription_object' => krepling_subscriptions_is_subscription_order($order),
        ]);

        $customerPayload = krepling_subscriptions_build_customer_payload($order, $baseMeta);
        $paymentMethodInput = krepling_subscriptions_build_payment_method_input_from_validated_card($validatedCard);
        $payloadBase = krepling_subscriptions_build_payload_base($order);
        $cardSnapshot = krepling_subscriptions_card_snapshot_from_validated_card($validatedCard);

        if (krepling_subscriptions_is_subscription_order($order)) {
            if ($baseMeta['customer_id'] === '') {
                $endpoint = '/checkout/subscription/payment-method/setup';
                $payload = array_merge($payloadBase, [
                    'customer' => $customerPayload,
                    'paymentMethod' => $paymentMethodInput,
                    'transactionContext' => [
                        'type' => 'subscription_payment_method_setup',
                        'initiator' => 'customer',
                        'offSession' => false,
                    ],
                    'idempotencyKey' => krepling_subscriptions_build_idempotency_key(
                        'subscription_setup_payment_method_for_existing_subscription',
                        $order
                    ),
                ]);
            } else {
                $currentPaymentMethodId = sanitize_text_field((string) ($baseMeta['payment_method_id'] ?? ''));
                $endpoint = '/checkout/subscription/payment-method/change';
                $payload = array_merge($payloadBase, [
                    'customerId' => $baseMeta['customer_id'],
                    'newPaymentMethod' => $paymentMethodInput,
                    'billingAddress' => krepling_subscriptions_build_billing_address_payload($order, false),
                    'transactionContext' => [
                        'type' => 'subscription_payment_method_change',
                        'initiator' => 'customer',
                        'offSession' => false,
                    ],
                    'idempotencyKey' => krepling_subscriptions_build_idempotency_key(
                        'subscription_change_payment_method',
                        $order
                    ),
                ]);

                if (krepling_subscriptions_is_payment_method_id($currentPaymentMethodId)) {
                    $payload['paymentMethodId'] = $currentPaymentMethodId;
                }

                // TODO: remove change-payment-method preflight logging after the subscription integration is stable.
                krepling_subscriptions_debug_log('payment_method_change.preflight', [
                    'order_id' => $order->get_id(),
                    'endpoint' => $endpoint,
                    'customer_id' => sanitize_text_field((string) ($baseMeta['customer_id'] ?? '')),
                    'payment_method_id' => krepling_subscriptions_debug_identifier_summary($currentPaymentMethodId),
                    'is_subscription_object' => true,
                    'order_contains_renewal' => false,
                ]);
            }

            $response = krepling_subscriptions_subscription_api_request($endpoint, $payload);
            krepling_subscriptions_assert_subscription_api_success(
                $response,
                esc_html__('Unable to update the subscription payment method.', 'krepling-pay-for-woocommerce')
            );

            return krepling_subscriptions_subscription_api_response_to_meta(
                $order,
                $response,
                $baseMeta,
                $cardSnapshot
            );
        }

        if (krepling_subscriptions_order_contains_renewal($order)) {
            $renewalPayloadBase = array_merge($payloadBase, [
                'woo' => krepling_subscriptions_build_renewal_woo_context($order),
            ]);

            if ($baseMeta['customer_id'] === '') {
                $setupEndpoint = '/checkout/subscription/payment-method/setup';
                $setupPayload = array_merge($renewalPayloadBase, [
                    'customer' => $customerPayload,
                    'paymentMethod' => $paymentMethodInput,
                    'transactionContext' => [
                        'type' => 'subscription_payment_method_setup',
                        'initiator' => 'customer',
                        'offSession' => false,
                    ],
                    'idempotencyKey' => krepling_subscriptions_build_idempotency_key(
                        'subscription_setup_payment_method_for_manual_renewal',
                        $order
                    ),
                ]);
            } else {
                $currentPaymentMethodId = sanitize_text_field((string) ($baseMeta['payment_method_id'] ?? ''));
                $setupEndpoint = '/checkout/subscription/payment-method/change';
                $setupPayload = array_merge($renewalPayloadBase, [
                    'customerId' => $baseMeta['customer_id'],
                    'newPaymentMethod' => $paymentMethodInput,
                    'billingAddress' => krepling_subscriptions_build_billing_address_payload($order, false),
                    'transactionContext' => [
                        'type' => 'subscription_payment_method_change',
                        'initiator' => 'customer',
                        'offSession' => false,
                    ],
                    'idempotencyKey' => krepling_subscriptions_build_idempotency_key(
                        'subscription_change_payment_method_for_manual_renewal',
                        $order
                    ),
                ]);

                if (krepling_subscriptions_is_payment_method_id($currentPaymentMethodId)) {
                    $setupPayload['paymentMethodId'] = $currentPaymentMethodId;
                }

                // TODO: remove change-payment-method preflight logging after the subscription integration is stable.
                krepling_subscriptions_debug_log('payment_method_change.preflight', [
                    'order_id' => $order->get_id(),
                    'endpoint' => $setupEndpoint,
                    'customer_id' => sanitize_text_field((string) ($baseMeta['customer_id'] ?? '')),
                    'payment_method_id' => krepling_subscriptions_debug_identifier_summary($currentPaymentMethodId),
                    'is_subscription_object' => false,
                    'order_contains_renewal' => true,
                ]);
            }

            $setupResponse = krepling_subscriptions_subscription_api_request(
                $setupEndpoint,
                $setupPayload
            );
            krepling_subscriptions_assert_subscription_api_success(
                $setupResponse,
                esc_html__('Unable to save the payment method for the renewal payment.', 'krepling-pay-for-woocommerce')
            );

            $baseMeta = krepling_subscriptions_subscription_api_response_to_meta(
                $order,
                $setupResponse,
                $baseMeta,
                $cardSnapshot
            );

            if ((float) $order->get_total() <= 0) {
                return $baseMeta;
            }

            return krepling_subscriptions_process_renewal_payment_api(
                $order,
                $baseMeta,
                $cardSnapshot
            );
        }

        if ((float) $order->get_total() <= 0) {
            $endpoint = '/checkout/subscription/setup-only';
            $payload = array_merge($payloadBase, [
                'customer' => $customerPayload,
                'paymentMethod' => $paymentMethodInput,
                'transactionContext' => [
                    'type' => 'subscription_setup_only',
                    'initiator' => 'customer',
                    'offSession' => false,
                ],
                'idempotencyKey' => krepling_subscriptions_build_idempotency_key(
                    'subscription_setup_only',
                    $order
                ),
            ]);
            $response = krepling_subscriptions_subscription_api_request($endpoint, $payload);
            krepling_subscriptions_assert_subscription_api_success(
                $response,
                esc_html__('Unable to save the payment method for future subscription renewals.', 'krepling-pay-for-woocommerce')
            );
        } else {
            $endpoint = '/checkout/subscription/initial-payment';
            $payload = array_merge($payloadBase, [
                'amount' => [
                    'currency' => $order->get_currency() ?: get_woocommerce_currency(),
                    'value' => number_format((float) $order->get_total(), 2, '.', ''),
                ],
                'customer' => $customerPayload,
                'paymentMethod' => $paymentMethodInput,
                'saveForFuture' => true,
                'transactionContext' => [
                    'type' => 'subscription_signup',
                    'initiator' => 'customer',
                    'offSession' => false,
                ],
                'idempotencyKey' => krepling_subscriptions_build_idempotency_key(
                    'subscription_initial_payment',
                    $order
                ),
            ]);
            $response = krepling_subscriptions_subscription_api_request($endpoint, $payload);
            krepling_subscriptions_assert_subscription_api_success(
                $response,
                esc_html__('Payment failed. Please try again.', 'krepling-pay-for-woocommerce')
            );

            $transactionId = krepling_subscriptions_extract_transaction_id($response);
            if ($transactionId !== '') {
                $order->set_transaction_id($transactionId);
            }
        }

        return krepling_subscriptions_subscription_api_response_to_meta(
            $order,
            $response,
            $baseMeta,
            $cardSnapshot
        );
    }
}

if (!function_exists('krepling_subscriptions_process_saved_payment_method_subscription_api')) {
    function krepling_subscriptions_process_saved_payment_method_subscription_api($order, $paymentMethod, array $baseMeta = [], $cvv = '')
    {
        if (!($order instanceof WC_Order) || !is_object($paymentMethod)) {
            throw new Exception(esc_html__('Invalid saved payment method selected.', 'krepling-pay-for-woocommerce'));
        }

        $selectedMeta = array_merge(
            krepling_subscriptions_get_recurring_meta($order),
            $baseMeta
        );
        $selectedMeta = krepling_subscriptions_payment_method_to_meta($paymentMethod, $selectedMeta);
        $sourceMeta = krepling_subscriptions_fill_missing_recurring_meta_from_sources($order, []);
        $baseMeta = krepling_subscriptions_merge_selected_payment_meta_with_sources(
            $selectedMeta,
            $sourceMeta,
            'saved_card'
        );
        $baseMeta['customer_id'] = krepling_subscriptions_ensure_customer_id($baseMeta, $order);
        $baseMeta = krepling_subscriptions_enrich_recurring_meta_from_customer_tokens($baseMeta);
        $baseMeta = krepling_subscriptions_normalize_payment_identifiers($baseMeta);
        $cardSnapshot = krepling_subscriptions_card_snapshot_from_payment_method($paymentMethod);

        // TODO: remove saved-card subscription debug logging after the UUID token migration is stable.
        krepling_subscriptions_debug_log('saved_card.resolution', [
            'order_id' => $order->get_id(),
            'selected_meta' => krepling_subscriptions_debug_meta_summary($selectedMeta),
            'source_meta' => krepling_subscriptions_debug_meta_summary($sourceMeta),
            'resolved_meta' => krepling_subscriptions_debug_meta_summary($baseMeta),
            'card_snapshot' => [
                'payment_method_id' => krepling_subscriptions_debug_identifier_summary($cardSnapshot['paymentMethodId'] ?? ''),
                'brand' => sanitize_key((string) ($cardSnapshot['brand'] ?? '')),
                'last4' => sanitize_text_field((string) ($cardSnapshot['last4'] ?? '')),
                'expiry_month' => sanitize_text_field((string) ($cardSnapshot['expiryMonth'] ?? '')),
                'expiry_year' => sanitize_text_field((string) ($cardSnapshot['expiryYear'] ?? '')),
            ],
        ]);

        if (krepling_subscriptions_is_subscription_order($order)) {
            if ($baseMeta['customer_id'] === '') {
                throw new Exception(esc_html__('This subscription is missing its Krepling customer record. Enter the card details again to reconnect the subscription.', 'krepling-pay-for-woocommerce'));
            }

            if (empty($baseMeta['payment_method_id'])) {
                throw new Exception(esc_html__('This saved card is still using Krepling legacy identifiers. Enter the card details again once to reconnect the subscription payment method.', 'krepling-pay-for-woocommerce'));
            }

            return $baseMeta;
        }

        if (krepling_subscriptions_order_contains_renewal($order)) {
            if ((float) $order->get_total() <= 0) {
                return $baseMeta;
            }

            if ($baseMeta['customer_id'] === '' || empty($baseMeta['payment_method_id'])) {
                $failureMessage = esc_html__('This saved card is still linked through Krepling legacy identifiers. Enter the card details again once to reconnect the subscription before renewing.', 'krepling-pay-for-woocommerce');
                $debugContext = [
                    'order_id' => $order->get_id(),
                    'selected_token_id' => absint($selectedMeta['wc_payment_token_id'] ?? 0),
                    'resolved_token_id' => absint($baseMeta['wc_payment_token_id'] ?? 0),
                    'selected' => krepling_subscriptions_debug_meta_summary($selectedMeta),
                    'source' => krepling_subscriptions_debug_meta_summary($sourceMeta),
                    'resolved' => krepling_subscriptions_debug_meta_summary($baseMeta),
                ];

                krepling_subscriptions_set_last_api_failure([
                    'message' => $failureMessage,
                    'detail' => 'Saved-card renewal preflight did not resolve a reusable Krepling paymentMethodId.',
                    'error_code' => 'krepling_subscription_saved_card_legacy',
                    'debug_context' => $debugContext,
                ]);

                // TODO: remove saved-card subscription debug logging after the UUID token migration is stable.
                krepling_subscriptions_debug_log('saved_card.legacy_identifier_blocked', $debugContext);

                throw new Exception(esc_html(wp_strip_all_tags((string) $failureMessage)));
            }

            return krepling_subscriptions_process_renewal_payment_api(
                $order,
                $baseMeta,
                $cardSnapshot
            );
        }

        if ((float) $order->get_total() <= 0) {
            if ($baseMeta['customer_id'] === '' || empty($baseMeta['payment_method_id'])) {
                throw new Exception(esc_html__('This saved card is missing the reusable Krepling identifiers required to connect the subscription. Enter the card details again once to reconnect it.', 'krepling-pay-for-woocommerce'));
            }

            return $baseMeta;
        }

        $paymentMethodId = sanitize_text_field((string) ($baseMeta['payment_method_id'] ?? ''));

        if ($baseMeta['customer_id'] === '' || !krepling_subscriptions_is_payment_method_id($paymentMethodId)) {
            throw new Exception(esc_html__('This saved card is missing the reusable Krepling identifiers required for the first subscription payment. Enter the card details again once to reconnect it.', 'krepling-pay-for-woocommerce'));
        }

        $payload = array_merge(krepling_subscriptions_build_payload_base($order), [
            'amount' => [
                'currency' => $order->get_currency() ?: get_woocommerce_currency(),
                'value' => number_format((float) $order->get_total(), 2, '.', ''),
            ],
            'customerId' => $baseMeta['customer_id'],
            'paymentMethodId' => $paymentMethodId,
            'saveForFuture' => true,
            'transactionContext' => [
                'type' => 'subscription_signup',
                'initiator' => 'customer',
                'offSession' => false,
            ],
            'idempotencyKey' => krepling_subscriptions_build_idempotency_key(
                'subscription_initial_payment_saved_method',
                $order,
                [$paymentMethodId]
            ),
        ]);

        $response = krepling_subscriptions_subscription_api_request('/checkout/subscription/initial-payment', $payload);
        krepling_subscriptions_assert_subscription_api_success(
            $response,
            esc_html__('Payment failed. Please try again.', 'krepling-pay-for-woocommerce')
        );

        $transactionId = krepling_subscriptions_extract_transaction_id($response);
        if ($transactionId !== '') {
            $order->set_transaction_id($transactionId);
        }

        return krepling_subscriptions_subscription_api_response_to_meta(
            $order,
            $response,
            $baseMeta,
            $cardSnapshot
        );
    }
}

if (!function_exists('krepling_subscriptions_process_tokenized_new_card_subscription_api')) {
    function krepling_subscriptions_process_tokenized_new_card_subscription_api(
        WC_Order $order,
        array $tokenizedMeta,
        array $baseMeta = []
    ) {
        $sourceMeta = krepling_subscriptions_fill_missing_recurring_meta_from_sources($order, []);
        $baseMeta = krepling_subscriptions_merge_selected_payment_meta_with_sources(
            array_merge($baseMeta, $tokenizedMeta),
            $sourceMeta,
            'new_card'
        );
        $baseMeta['customer_id'] = sanitize_text_field((string) ($tokenizedMeta['customer_id'] ?? $baseMeta['customer_id'] ?? ''));
        $baseMeta['payment_method_id'] = sanitize_text_field((string) ($tokenizedMeta['payment_method_id'] ?? $baseMeta['payment_method_id'] ?? ''));
        $baseMeta['payment_source'] = 'new_card';
        $baseMeta = krepling_subscriptions_normalize_payment_identifiers($baseMeta);

        if ($baseMeta['customer_id'] === '' || !krepling_subscriptions_is_payment_method_id($baseMeta['payment_method_id'])) {
            throw new Exception(esc_html__('Secure card tokenization did not return reusable payment identifiers.', 'krepling-pay-for-woocommerce'));
        }

        $payloadBase = krepling_subscriptions_build_payload_base($order);
        $cardSnapshot = krepling_subscriptions_card_snapshot_from_tokenized_meta($tokenizedMeta);
        $existingCustomerId = sanitize_text_field((string) ($sourceMeta['customer_id'] ?? ''));
        if ($existingCustomerId === '') {
            $existingCustomerId = krepling_subscriptions_ensure_customer_id($sourceMeta, $order);
        }
        $currentPaymentMethodId = sanitize_text_field((string) ($sourceMeta['payment_method_id'] ?? ''));
        $replacementPaymentMethodId = sanitize_text_field((string) $baseMeta['payment_method_id']);

        if (krepling_subscriptions_is_subscription_order($order)) {
            $changeMeta = $baseMeta;
            if ($existingCustomerId !== '') {
                $changeMeta['customer_id'] = $existingCustomerId;
            }

            $payload = array_merge($payloadBase, [
                'customerId' => $changeMeta['customer_id'],
                'newPaymentMethodId' => $replacementPaymentMethodId,
                'billingAddress' => krepling_subscriptions_build_billing_address_payload($order, false),
                'transactionContext' => [
                    'type' => 'subscription_payment_method_change',
                    'initiator' => 'customer',
                    'offSession' => false,
                ],
                'idempotencyKey' => krepling_subscriptions_build_idempotency_key(
                    'subscription_change_payment_method_tokenized',
                    $order,
                    ['newpm', $replacementPaymentMethodId]
                ),
            ]);

            if (
                krepling_subscriptions_is_payment_method_id($currentPaymentMethodId) &&
                !hash_equals($currentPaymentMethodId, $replacementPaymentMethodId)
            ) {
                $payload['paymentMethodId'] = $currentPaymentMethodId;
            }

            $response = krepling_subscriptions_subscription_api_request(
                '/checkout/subscription/payment-method/change',
                $payload
            );
            krepling_subscriptions_assert_subscription_api_success(
                $response,
                esc_html__('Unable to update the subscription payment method.', 'krepling-pay-for-woocommerce')
            );
            krepling_subscriptions_assert_tokenized_change_payment_response_matches_request(
                $order,
                $response,
                $changeMeta,
                $cardSnapshot,
                $sourceMeta
            );

            return krepling_subscriptions_subscription_api_response_to_meta(
                $order,
                $response,
                $changeMeta,
                $cardSnapshot
            );
        }

        if (krepling_subscriptions_order_contains_renewal($order)) {
            $changeMeta = $baseMeta;
            if ($existingCustomerId !== '') {
                $changeMeta['customer_id'] = $existingCustomerId;
            }

            $setupPayload = array_merge($payloadBase, [
                'woo' => krepling_subscriptions_build_renewal_woo_context($order),
                'customerId' => $changeMeta['customer_id'],
                'newPaymentMethodId' => $replacementPaymentMethodId,
                'billingAddress' => krepling_subscriptions_build_billing_address_payload($order, false),
                'transactionContext' => [
                    'type' => 'subscription_payment_method_change',
                    'initiator' => 'customer',
                    'offSession' => false,
                ],
                'idempotencyKey' => krepling_subscriptions_build_idempotency_key(
                    'subscription_change_payment_method_tokenized_for_manual_renewal',
                    $order,
                    ['newpm', $replacementPaymentMethodId]
                ),
            ]);

            if (
                krepling_subscriptions_is_payment_method_id($currentPaymentMethodId) &&
                !hash_equals($currentPaymentMethodId, $replacementPaymentMethodId)
            ) {
                $setupPayload['paymentMethodId'] = $currentPaymentMethodId;
            }

            $setupResponse = krepling_subscriptions_subscription_api_request(
                '/checkout/subscription/payment-method/change',
                $setupPayload
            );
            krepling_subscriptions_assert_subscription_api_success(
                $setupResponse,
                esc_html__('Unable to save the payment method for the renewal payment.', 'krepling-pay-for-woocommerce')
            );
            krepling_subscriptions_assert_tokenized_change_payment_response_matches_request(
                $order,
                $setupResponse,
                $changeMeta,
                $cardSnapshot,
                $sourceMeta
            );

            $baseMeta = krepling_subscriptions_subscription_api_response_to_meta(
                $order,
                $setupResponse,
                $changeMeta,
                $cardSnapshot
            );

            if ((float) $order->get_total() <= 0) {
                return $baseMeta;
            }

            return krepling_subscriptions_process_renewal_payment_api(
                $order,
                $baseMeta,
                $cardSnapshot
            );
        }

        if ((float) $order->get_total() <= 0) {
            $customerPayload = krepling_subscriptions_build_customer_payload($order, $baseMeta);
            $payload = array_merge($payloadBase, [
                'customer' => $customerPayload,
                'customerId' => $baseMeta['customer_id'],
                'paymentMethodId' => $baseMeta['payment_method_id'],
                'transactionContext' => [
                    'type' => 'subscription_setup_only',
                    'initiator' => 'customer',
                    'offSession' => false,
                ],
                'idempotencyKey' => krepling_subscriptions_build_idempotency_key(
                    'subscription_setup_only_tokenized',
                    $order,
                    [$baseMeta['payment_method_id']]
                ),
            ]);
            $response = krepling_subscriptions_subscription_api_request('/checkout/subscription/setup-only', $payload);
            krepling_subscriptions_assert_subscription_api_success(
                $response,
                esc_html__('Unable to save the payment method for future subscription renewals.', 'krepling-pay-for-woocommerce')
            );

            return krepling_subscriptions_subscription_api_response_to_meta(
                $order,
                $response,
                $baseMeta,
                $cardSnapshot
            );
        }

        $payload = array_merge($payloadBase, [
            'amount' => [
                'currency' => $order->get_currency() ?: get_woocommerce_currency(),
                'value' => number_format((float) $order->get_total(), 2, '.', ''),
            ],
            'customerId' => $baseMeta['customer_id'],
            'paymentMethodId' => $baseMeta['payment_method_id'],
            'saveForFuture' => true,
            'transactionContext' => [
                'type' => 'subscription_signup',
                'initiator' => 'customer',
                'offSession' => false,
            ],
            'idempotencyKey' => krepling_subscriptions_build_idempotency_key(
                'subscription_initial_payment_tokenized',
                $order
            ),
        ]);

        $response = krepling_subscriptions_subscription_api_request(
            '/checkout/subscription/initial-payment',
            $payload
        );
        krepling_subscriptions_assert_subscription_api_success(
            $response,
            esc_html__('Payment failed. Please try again.', 'krepling-pay-for-woocommerce')
        );

        $transactionId = krepling_subscriptions_extract_transaction_id($response);
        if ($transactionId !== '') {
            $order->set_transaction_id($transactionId);
        }

        return krepling_subscriptions_subscription_api_response_to_meta(
            $order,
            $response,
            $baseMeta,
            $cardSnapshot
        );
    }
}

if (!function_exists('krepling_subscriptions_process_posted_wc_payment_token')) {
    function krepling_subscriptions_process_posted_wc_payment_token(WC_Order $order, $paymentToken)
    {
        $paymentToken = krepling_subscriptions_get_payment_token_object($paymentToken);

        if (!($paymentToken instanceof WC_Payment_Token)) {
            throw new Exception(esc_html__('The selected saved payment method is invalid.', 'krepling-pay-for-woocommerce'));
        }

        // TODO: remove saved-card subscription debug logging after the UUID token migration is stable.
        krepling_subscriptions_debug_log('saved_token.selected', [
            'order_id' => $order->get_id(),
            'token_id' => absint($paymentToken->get_id()),
            'token_summary' => krepling_subscriptions_debug_meta_summary(
                krepling_subscriptions_payment_token_to_meta($paymentToken, [
                    'user_id' => method_exists($paymentToken, 'get_user_id') ? absint($paymentToken->get_user_id()) : 0,
                ])
            ),
        ]);

        $sourceMeta = krepling_subscriptions_fill_missing_recurring_meta_from_sources($order, []);
        $baseMeta = krepling_subscriptions_payment_token_to_meta($paymentToken, [
            'email' => krepling_subscriptions_order_email($order),
            'payment_source' => 'wc_token',
        ]);
        $baseMeta = krepling_subscriptions_merge_selected_payment_meta_with_sources(
            $baseMeta,
            $sourceMeta,
            'wc_token'
        );
        $baseMeta = krepling_subscriptions_enrich_recurring_meta_from_customer_tokens($baseMeta);

        // TODO: remove saved-card subscription debug logging after the UUID token migration is stable.
        krepling_subscriptions_debug_log('saved_token.resolved', [
            'order_id' => $order->get_id(),
            'selected_token_id' => absint($paymentToken->get_id()),
            'source_meta' => krepling_subscriptions_debug_meta_summary($sourceMeta),
            'resolved_meta' => krepling_subscriptions_debug_meta_summary($baseMeta),
        ]);

        $paymentMethod = krepling_subscriptions_payment_token_to_saved_method($paymentToken, $baseMeta);
        if (!is_object($paymentMethod)) {
            throw new Exception(esc_html__('The selected saved payment method is invalid.', 'krepling-pay-for-woocommerce'));
        }

        return krepling_subscriptions_process_saved_payment_method_subscription_api(
            $order,
            $paymentMethod,
            $baseMeta
        );
    }
}

if (!function_exists('krepling_subscriptions_process_authenticated_saved_card')) {
    function krepling_subscriptions_process_authenticated_saved_card(WC_Order $order, array $auth)
    {
        $cardId = krepling_subscriptions_post_value('cardIdNum');
        if ($cardId === '') {
            throw new Exception(esc_html__('Select a saved Krepling card before placing the order.', 'krepling-pay-for-woocommerce'));
        }

        $paymentMethod = krepling_find_payment_method($auth['user_detail'], $cardId);
        if (!is_object($paymentMethod)) {
            throw new Exception(esc_html__('Invalid saved payment card selected.', 'krepling-pay-for-woocommerce'));
        }

        $cvv = krepling_subscriptions_post_digits('userCardCvv');
        if ((float) $order->get_total() > 0 && !preg_match('/^\d{3,4}$/', $cvv)) {
            throw new Exception(esc_html__('Fill in your security code.', 'krepling-pay-for-woocommerce'));
        }

        $selectedAddress = krepling_subscriptions_auth_selected_address($auth);
        if ($selectedAddress) {
            krepling_subscriptions_apply_selected_address_to_order($order, $selectedAddress);
        }

        return krepling_subscriptions_process_saved_payment_method_subscription_api(
            $order,
            $paymentMethod,
            [
                'email' => $auth['login_email'],
                'user_id' => $auth['user_id'],
                'address_id' => $selectedAddress && isset($selectedAddress->id) ? absint($selectedAddress->id) : 0,
                'payment_source' => 'saved_card',
            ],
            $cvv
        );
    }
}

if (!function_exists('krepling_subscriptions_process_authenticated_new_card')) {
    function krepling_subscriptions_process_authenticated_new_card(WC_Order $order, array $auth)
    {
        $tokenizedMeta = krepling_subscriptions_build_tokenized_request_meta();
        $cardNumber = krepling_subscriptions_post_value('krepling_customer_card_num');
        $expiry = krepling_subscriptions_post_value('krepling_customer_card_expiry');
        $cvv = krepling_subscriptions_post_digits('krepling_customer_card_cvv');
        $cardholder = krepling_subscriptions_post_value('krepling_customer_card_name');

        $selectedAddress = krepling_subscriptions_auth_selected_address($auth);
        if ($selectedAddress) {
            krepling_subscriptions_apply_selected_address_to_order($order, $selectedAddress);
        }

        if (is_array($tokenizedMeta)) {
            return krepling_subscriptions_process_tokenized_new_card_subscription_api(
                $order,
                $tokenizedMeta,
                [
                    'email' => $auth['login_email'],
                    'user_id' => $auth['user_id'],
                    'address_id' => $selectedAddress && isset($selectedAddress->id) ? absint($selectedAddress->id) : 0,
                    'payment_source' => 'new_card',
                ]
            );
        }

        $validatedCard = krepling_validate_card_payload(
            $cardNumber,
            $expiry,
            $cvv,
            $cardholder
        );

        if (function_exists('krepling_subscriptions_refresh_user_detail')) {
            $latestUserDetail = krepling_subscriptions_refresh_user_detail($auth);
            if (is_object($latestUserDetail)) {
                $auth['user_detail'] = $latestUserDetail;
                if (isset($latestUserDetail->userVM) && is_object($latestUserDetail->userVM) && !empty($latestUserDetail->userVM->userId)) {
                    $auth['user_id'] = absint($latestUserDetail->userVM->userId);
                }
            }
        }

        $existingPaymentMethod = function_exists('krepling_subscriptions_find_matching_payment_method')
            ? krepling_subscriptions_find_matching_payment_method($auth['user_detail'] ?? null, $validatedCard)
            : null;

        if (is_object($existingPaymentMethod)) {
            // Avoid duplicate enrollment when the typed card is already saved for the authenticated customer.
            krepling_subscriptions_debug_log('authenticated_new_card.duplicate_payment_method_reused', [
                'order_id' => $order->get_id(),
                'user_id' => absint($auth['user_id'] ?? 0),
                'payment_method' => function_exists('krepling_saved_payment_method_summary')
                    ? krepling_saved_payment_method_summary($existingPaymentMethod)
                    : [
                        'card_id' => sanitize_text_field((string) ($existingPaymentMethod->cardId ?? '')),
                        'masked' => sanitize_text_field((string) ($existingPaymentMethod->maskedCardNumber ?? '')),
                    ],
            ]);

            return krepling_subscriptions_process_saved_payment_method_subscription_api(
                $order,
                $existingPaymentMethod,
                [
                    'email' => $auth['login_email'],
                    'user_id' => $auth['user_id'],
                    'address_id' => $selectedAddress && isset($selectedAddress->id) ? absint($selectedAddress->id) : 0,
                    'payment_source' => 'saved_card',
                ],
                $cvv
            );
        }

        $newCardBaseMeta = [
            'email' => $auth['login_email'],
            'user_id' => $auth['user_id'],
            'address_id' => $selectedAddress && isset($selectedAddress->id) ? absint($selectedAddress->id) : 0,
            'payment_source' => 'new_card',
        ];

        try {
            return krepling_subscriptions_process_new_card_subscription_api(
                $order,
                $validatedCard,
                $newCardBaseMeta
            );
        } catch (Exception $exception) {
            $lastFailure = krepling_subscriptions_get_last_api_failure();
            $failureMessage = strtolower(trim((string) ($lastFailure['message'] ?? $exception->getMessage())));
            $failureRawBody = strtolower(trim((string) ($lastFailure['raw_body'] ?? '')));
            $isDuplicateEnrollment = strpos($failureMessage, 'duplicate enrollment') !== false ||
                strpos($failureRawBody, 'duplicate enrollment') !== false ||
                strpos($failureRawBody, 'e6050') !== false;

            if (!$isDuplicateEnrollment) {
                throw $exception;
            }

            $latestUserDetail = function_exists('krepling_subscriptions_refresh_user_detail')
                ? krepling_subscriptions_refresh_user_detail($auth)
                : null;
            if (is_object($latestUserDetail)) {
                $auth['user_detail'] = $latestUserDetail;
                if (isset($latestUserDetail->userVM) && is_object($latestUserDetail->userVM) && !empty($latestUserDetail->userVM->userId)) {
                    $auth['user_id'] = absint($latestUserDetail->userVM->userId);
                }
                $newCardBaseMeta['user_id'] = $auth['user_id'];
            }

            $existingPaymentMethod = function_exists('krepling_subscriptions_find_matching_payment_method')
                ? krepling_subscriptions_find_matching_payment_method($auth['user_detail'] ?? null, $validatedCard)
                : null;

            if (!is_object($existingPaymentMethod)) {
                krepling_subscriptions_debug_log('authenticated_new_card.duplicate_enrollment_unresolved', [
                    'order_id' => $order->get_id(),
                    'user_id' => absint($auth['user_id'] ?? 0),
                    'failure' => $lastFailure,
                ]);
                throw $exception;
            }

            krepling_subscriptions_debug_log('authenticated_new_card.duplicate_enrollment_recovered', [
                'order_id' => $order->get_id(),
                'user_id' => absint($auth['user_id'] ?? 0),
                'payment_method' => function_exists('krepling_saved_payment_method_summary')
                    ? krepling_saved_payment_method_summary($existingPaymentMethod)
                    : [
                        'card_id' => sanitize_text_field((string) ($existingPaymentMethod->cardId ?? '')),
                        'masked' => sanitize_text_field((string) ($existingPaymentMethod->maskedCardNumber ?? '')),
                    ],
            ]);

            return krepling_subscriptions_process_saved_payment_method_subscription_api(
                $order,
                $existingPaymentMethod,
                array_merge($newCardBaseMeta, [
                    'payment_source' => 'saved_card',
                ]),
                $cvv
            );
        }
    }
}

if (!function_exists('krepling_subscriptions_guest_checkout_payload')) {
    function krepling_subscriptions_guest_checkout_payload(WC_Order $order, array $validatedCard)
    {
        $settings = get_option('woocommerce_krepling_settings', []);
        $merchantId = trim((string) ($settings['merchant_id'] ?? ''));
        $secretId = trim((string) ($settings['secret_id'] ?? ''));

        if ($merchantId === '' || $secretId === '') {
            throw new Exception(esc_html__('Krepling payment is not configured correctly. Please contact the store administrator.', 'krepling-pay-for-woocommerce'));
        }

        $totals = function_exists('krepling_wc_block_payment_order_totals')
            ? krepling_wc_block_payment_order_totals($order)
            : [
                'total' => number_format((float) $order->get_total(), 2, '.', ''),
                'shipping' => number_format((float) $order->get_shipping_total(), 2, '.', ''),
                'subtotal' => number_format((float) $order->get_subtotal(), 2, '.', ''),
                'quantity' => 1,
            ];
        $shippingAddress = function_exists('krepling_wc_block_payment_order_address')
            ? krepling_wc_block_payment_order_address($order, 'shipping')
            : [
                'address1' => trim((string) $order->get_shipping_address_1()),
                'address2' => trim((string) $order->get_shipping_address_2()),
                'city' => trim((string) $order->get_shipping_city()),
                'state' => trim((string) $order->get_shipping_state()),
                'postcode' => trim((string) $order->get_shipping_postcode()),
                'country' => trim((string) $order->get_shipping_country()),
                'region' => trim((string) $order->get_shipping_state()),
            ];
        $billingAddress = function_exists('krepling_wc_block_payment_order_address')
            ? krepling_wc_block_payment_order_address($order, 'billing')
            : [
                'address1' => trim((string) $order->get_billing_address_1()),
                'address2' => trim((string) $order->get_billing_address_2()),
                'city' => trim((string) $order->get_billing_city()),
                'state' => trim((string) $order->get_billing_state()),
                'postcode' => trim((string) $order->get_billing_postcode()),
                'country' => trim((string) $order->get_billing_country()),
                'region' => trim((string) $order->get_billing_state()),
            ];
        $email = krepling_subscriptions_order_email($order);
        $phone = krepling_subscriptions_order_phone($order);
        $countryCode = krepling_subscriptions_order_country_code($order);
        $fullName = function_exists('krepling_wc_block_payment_order_full_name')
            ? krepling_wc_block_payment_order_full_name($order, $validatedCard)
            : trim((string) $order->get_formatted_billing_full_name());
        $productName = function_exists('krepling_wc_block_payment_first_product_name')
            ? krepling_wc_block_payment_first_product_name($order)
            : '';
        $currency = $order->get_currency() ?: get_woocommerce_currency();
        $currencySymbol = get_woocommerce_currency_symbol($currency);
        $identifierState = krepling_resolve_account_identifier_state($email, $phone, $countryCode);

        if ($email === '') {
            throw new Exception(esc_html__('Enter a valid email address before placing the order.', 'krepling-pay-for-woocommerce'));
        }

        if ($fullName === '') {
            throw new Exception(esc_html__('Enter your full name before placing the order.', 'krepling-pay-for-woocommerce'));
        }

        return array_merge([
            'Id' => 0,
            'EmailId' => null,
            'Phone' => null,
            'CountryCode' => null,
            'FullName' => $fullName,
            'CompanyFullName' => '',
            'CardHolderName' => $validatedCard['card_holder_name'],
            'CardNumber' => krepling_wc_block_payment_encrypt_value($validatedCard['number'], $merchantId),
            'CardValidityDate' => krepling_wc_block_payment_encrypt_value($validatedCard['expiry'], $merchantId),
            'CardCVVNumber' => krepling_wc_block_payment_encrypt_value($validatedCard['cvv'], $merchantId),
            'Password' => null,
            'MerchantId' => $merchantId,
            'SecretKey' => $secretId,
            'SwitchStatus' => false,
            'UserName' => null,
            'Address' => '',
            'Address2' => '',
            'Email' => null,
            'Currency' => $currency,
            'Amount' => (string) $totals['total'],
            'IsDefault' => false,
            'AddressId' => null,
            'CardType' => $validatedCard['card_type'],
            'Price' => (float) $totals['total'],
            'Size' => 0,
            'ProductName' => $productName,
            'Quantity' => (int) $totals['quantity'],
            'CheckoutAddress' => null,
            'StreetAddress1' => '',
            'SecondAddress1' => '',
            'Country1' => '',
            'StreetAddress2' => '',
            'SecondAddress2' => '',
            'Country2' => '',
            'StreetAddress3' => '',
            'SecondAddress3' => '',
            'Country3' => '',
            'CardHolderFullName' => $validatedCard['card_holder_name'],
            'SubTotal' => (float) $totals['subtotal'],
            'Shipping' => (float) $totals['shipping'],
            'Total' => (float) $totals['total'],
            'FromLogin' => 'No',
            'DeliveryAddress1' => (string) ($shippingAddress['address1'] ?? ''),
            'DeliveryAddress2' => (string) ($shippingAddress['address2'] ?? ''),
            'City' => (string) ($shippingAddress['city'] ?? ''),
            'State' => (string) ($shippingAddress['region'] ?? ''),
            'ZipCode' => (string) ($shippingAddress['postcode'] ?? ''),
            'Country' => (string) ($shippingAddress['country'] ?? ''),
            'BillingAddress' => false,
            'BillingAddress1' => (string) ($billingAddress['address1'] ?? ''),
            'BillingAddress2' => (string) ($billingAddress['address2'] ?? ''),
            'BillingZip' => (string) ($billingAddress['postcode'] ?? ''),
            'BillingCity' => (string) ($billingAddress['city'] ?? ''),
            'BillingState' => (string) ($billingAddress['region'] ?? ''),
            'BillingCountry' => (string) ($billingAddress['country'] ?? ''),
            'IsPhoneVerified' => false,
            'IsEmailVerified' => true,
            'PhoneSetDefault' => false,
            'EmailSetDefault' => false,
            'CurrencySymbol' => $currencySymbol,
        ], krepling_account_identifier_payload_fields($identifierState));
    }
}

// TODO: Confirm if the guest checkout needed
if (!function_exists('krepling_subscriptions_process_guest_checkout')) {
    function krepling_subscriptions_process_guest_checkout(WC_Order $order, array $options = [])
    {
        $deferSignupCreateUntilAfterPayment = !empty($options['defer_signup_create_until_after_payment']);

        if (function_exists('krepling_new_legacy_checkout_maybe_create_signup_user')) {
            $signupCreateResult = krepling_new_legacy_checkout_maybe_create_signup_user([
                'defer_until_after_payment' => $deferSignupCreateUntilAfterPayment,
                'context' => 'subscription_guest_checkout',
            ]);

            if (is_wp_error($signupCreateResult)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is sanitized and propagated to checkout handling, not rendered directly here.
                throw new Exception(sanitize_text_field((string) $signupCreateResult->get_error_message()));
            }
        }

        $tokenizedMeta = krepling_subscriptions_build_tokenized_request_meta();

        if (is_array($tokenizedMeta)) {
            return krepling_subscriptions_process_tokenized_new_card_subscription_api(
                $order,
                $tokenizedMeta,
                [
                    'email' => krepling_subscriptions_order_email($order),
                    'user_id' => absint($order->get_customer_id()),
                    'address_id' => 0,
                    'payment_source' => 'new_card',
                ]
            );
        }

        $validatedCard = krepling_validate_card_payload(
            krepling_subscriptions_post_value('krepling_customer_card_num'),
            krepling_subscriptions_post_value('krepling_customer_card_expiry'),
            krepling_subscriptions_post_digits('krepling_customer_card_cvv'),
            krepling_subscriptions_post_value('krepling_customer_card_name')
        );

        return krepling_subscriptions_process_new_card_subscription_api(
            $order,
            $validatedCard,
            [
                'email' => krepling_subscriptions_order_email($order),
                'user_id' => absint($order->get_customer_id()),
                'address_id' => 0,
                'payment_source' => 'new_card',
            ]
        );
    }
}
