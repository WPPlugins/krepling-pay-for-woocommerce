<?php

defined('ABSPATH') || exit;

if (!function_exists('krepling_subscriptions_get_targets_for_order')) {
    function krepling_subscriptions_get_targets_for_order(WC_Order $order)
    {
        $targets = [$order];

        if (function_exists('wcs_get_subscriptions_for_order')) {
            $subscriptions = wcs_get_subscriptions_for_order($order, ['order_type' => 'parent']);
            if (empty($subscriptions)) {
                // Not a sign-up order: a renewal the shopper is paying (e.g. after a
                // failed renewal), a switch or a resubscribe. The card they pay with
                // becomes the subscription's card for future renewals (KRPL-455);
                // wcs_get_subscriptions_for_order()'s default only matches parent
                // orders, so this used to update the renewal order alone.
                $subscriptions = wcs_get_subscriptions_for_order($order, ['order_type' => ['renewal', 'switch', 'resubscribe']]);
            }

            foreach ((array) $subscriptions as $subscription) {
                if ($subscription instanceof WC_Order) {
                    $targets[] = $subscription;
                }
            }
        }

        return $targets;
    }
}

if (!function_exists('krepling_subscriptions_store_meta_on_targets')) {
    function krepling_subscriptions_store_meta_on_targets(array $targets, array $recurringMeta, WC_Payment_Gateway $gateway, $note = '')
    {
        $paymentTokenId = 0;
        foreach ($targets as $target) {
            if (!($target instanceof WC_Order)) {
                continue;
            }

            $paymentTokenId = krepling_subscriptions_upsert_payment_token($target, $recurringMeta);
            if ($paymentTokenId > 0) {
                $recurringMeta['wc_payment_token_id'] = $paymentTokenId;
                break;
            }
        }

        // TODO: remove subscription meta persistence debug logging after the UUID token migration is stable.
        krepling_subscriptions_debug_log('recurring_meta.store_prepare', [
            'target_ids' => array_map(
                static function ($target) {
                    return $target instanceof WC_Order ? $target->get_id() : 0;
                },
                $targets
            ),
            'payment_token_id' => $paymentTokenId,
            'recurring_meta' => krepling_subscriptions_debug_meta_summary($recurringMeta),
        ]);

        foreach ($targets as $target) {
            if (!($target instanceof WC_Order)) {
                continue;
            }

            $target->set_payment_method($gateway->id);
            $target->set_payment_method_title(
                krepling_subscriptions_build_payment_method_title($gateway, $recurringMeta)
            );
            krepling_subscriptions_save_recurring_meta($target, $recurringMeta);
            krepling_subscriptions_sync_card_display_meta($target);

            if ($paymentTokenId > 0) {
                krepling_subscriptions_attach_payment_token_to_order($target, $paymentTokenId);
            }

            if ($note !== '') {
                $target->add_order_note($note);
            }

            // A shopper paid a renewal (e.g. after it failed): the subscription now
            // renews on that card (KRPL-455). Say so where the merchant looks.
            $sourceOrder = reset($targets);
            if (
                $target !== $sourceOrder &&
                function_exists('wcs_is_subscription') && wcs_is_subscription($target) &&
                $sourceOrder instanceof WC_Order &&
                function_exists('wcs_order_contains_renewal') && wcs_order_contains_renewal($sourceOrder)
            ) {
                $last4 = (string) $target->get_meta('_krepling_card_last4');
                $brand = (string) $target->get_meta('_krepling_card_brand');
                $target->add_order_note(sprintf(
                    /* translators: 1: card brand, 2: last four digits, 3: renewal order number. */
                    __('Future renewals will use the %1$s card ending %2$s, paid on renewal order #%3$s.', 'krepling-pay-for-woocommerce'),
                    $brand !== '' ? ucfirst($brand) : __('new', 'krepling-pay-for-woocommerce'),
                    $last4 !== '' ? $last4 : '????',
                    $sourceOrder->get_order_number()
                ));
            }

            $target->save();
        }
    }
}

if (!function_exists('krepling_subscriptions_schedule_debug_next_payment_for_targets')) {
    function krepling_subscriptions_schedule_debug_next_payment_for_targets(array $targets, $context = '')
    {
        if (!function_exists('krepling_subscriptions_schedule_debug_next_payment')) {
            return;
        }

        foreach ($targets as $target) {
            if (!($target instanceof WC_Order) || !krepling_subscriptions_is_subscription_order($target)) {
                continue;
            }

            krepling_subscriptions_schedule_debug_next_payment($target, $context);
        }
    }
}

if (!function_exists('krepling_subscriptions_authenticate_for_renewal')) {
    function krepling_subscriptions_authenticate_for_renewal(array $recurringMeta)
    {
        $email = sanitize_email((string) ($recurringMeta['email'] ?? ''));
        $secret = trim((string) ($recurringMeta['secret'] ?? ''));
        $token = trim((string) ($recurringMeta['token'] ?? ''));

        if ($email !== '' && $secret !== '') {
            $upstream = krepling_service_private_upstream(
                '/account/login',
                [
                    'UserName' => $email,
                    'Password' => $secret,
                    'RememberMe' => false,
                    'Browser' => 'WordPress Renewal',
                    'Id' => 0,
                    'userAgent' => wp_json_encode([
                        'context' => 'woocommerce_subscription_renewal',
                    ]),
                ]
            );

            if (
                isset($upstream['status']) &&
                (int) $upstream['status'] === 1 &&
                !empty($upstream['token'])
            ) {
                return [
                    'token' => (string) $upstream['token'],
                    'email' => $email,
                ];
            }
        }

        if ($token !== '') {
            return [
                'token' => $token,
                'email' => $email,
            ];
        }

        return null;
    }
}

if (!function_exists('krepling_subscriptions_process_payment')) {
    function krepling_subscriptions_process_payment_or_throw(WC_Payment_Gateway $gateway, WC_Order $order)
    {
        $auth = krepling_subscriptions_get_auth_context();
        $postedPaymentToken = krepling_subscriptions_get_posted_wc_payment_token($order);
        $legacySavedCardSelection = krepling_subscriptions_post_value('cardIdNum') !== '';
        $recurringMeta = [];
        $orderTypeNote = '';

        krepling_subscriptions_log_change_payment_page_submission(
            $order,
            $auth,
            $postedPaymentToken,
            $legacySavedCardSelection
        );

        if (krepling_subscriptions_is_subscription_order($order)) {
            if ($legacySavedCardSelection && !($postedPaymentToken instanceof WC_Payment_Token)) {
                throw new Exception(esc_html(krepling_subscriptions_legacy_saved_card_selection_message()));
            }

            if ($postedPaymentToken instanceof WC_Payment_Token) {
                $recurringMeta = krepling_subscriptions_process_posted_wc_payment_token($order, $postedPaymentToken);
            } elseif ($auth && krepling_subscriptions_post_value('krepling_customer_card_num') !== '') {
                $recurringMeta = krepling_subscriptions_process_authenticated_new_card($order, $auth);
            } else {
                $recurringMeta = krepling_subscriptions_process_guest_checkout($order);
            }

            krepling_subscriptions_store_meta_on_targets(
                [$order],
                $recurringMeta,
                $gateway,
                'Krepling recurring payment details updated on the subscription.'
            );

            return [
                'result' => 'success',
                'redirect' => krepling_subscriptions_get_change_payment_redirect_url($order),
            ];
        }

        if ($legacySavedCardSelection && !($postedPaymentToken instanceof WC_Payment_Token)) {
            throw new Exception(esc_html(krepling_subscriptions_legacy_saved_card_selection_message()));
        }

        if ($postedPaymentToken instanceof WC_Payment_Token) {
            throw new Exception(esc_html(krepling_subscriptions_wc_payment_token_checkout_message()));
        } elseif ($auth && krepling_subscriptions_post_value('krepling_customer_card_num') !== '') {
            $recurringMeta = krepling_subscriptions_process_authenticated_new_card($order, $auth);
        } else {
            $recurringMeta = krepling_subscriptions_process_guest_checkout($order);
        }

        $targets = krepling_subscriptions_get_targets_for_order($order);
        if (krepling_subscriptions_order_contains_subscription($order)) {
            $orderTypeNote = 'Krepling subscription sign-up payment confirmed.';
        } elseif (krepling_subscriptions_order_contains_renewal($order)) {
            $orderTypeNote = 'Krepling renewal payment confirmed.';
        } else {
            $orderTypeNote = 'Krepling payment confirmed.';
        }

        if (!$order->is_paid()) {
            $order->payment_complete();
        }

        krepling_subscriptions_store_meta_on_targets(
            $targets,
            $recurringMeta,
            $gateway,
            $orderTypeNote
        );
        krepling_subscriptions_schedule_debug_next_payment_for_targets(
            $targets,
            'block_checkout_success'
        );

        return [
            'result' => 'success',
            'redirect' => $gateway->get_return_url($order),
        ];
    }

    function krepling_subscriptions_process_block_payment_or_throw(WC_Payment_Gateway $gateway, WC_Order $order, array $paymentData = [])
    {
        $paymentData = krepling_subscriptions_normalize_store_api_payment_data($paymentData);
        $auth = krepling_subscriptions_get_auth_context();
        $requestData = krepling_subscriptions_normalize_block_payment_request($paymentData);
        $paymentSource = krepling_subscriptions_get_block_payment_source($paymentData);
        $paymentTokenId = krepling_subscriptions_block_payment_token_id($paymentData);
        $paymentToken = krepling_subscriptions_resolve_wc_payment_token_for_order($order, $paymentTokenId);
        $legacySavedCardSelection = 'saved_card' === $paymentSource && !($paymentToken instanceof WC_Payment_Token);

        // TODO: remove subscription checkout debug logging after the subscription implementation is stable.
        krepling_subscriptions_debug_log('block_payment.dispatch', [
            'order_id' => $order->get_id(),
            'is_subscription_object' => krepling_subscriptions_is_subscription_order($order),
            'order_contains_subscription' => krepling_subscriptions_order_contains_subscription($order),
            'order_contains_renewal' => krepling_subscriptions_order_contains_renewal($order),
            'payment_source' => $paymentSource,
            'payment_token_id' => $paymentTokenId,
            'has_payment_token' => $paymentToken instanceof WC_Payment_Token,
            'has_auth_context' => is_array($auth),
            'request_data_keys' => array_keys($requestData),
        ]);

        if (krepling_subscriptions_is_subscription_order($order)) {
            if ($legacySavedCardSelection) {
                throw new Exception(esc_html(krepling_subscriptions_legacy_saved_card_selection_message()));
            }

            $recurringMeta = krepling_subscriptions_with_request_data(
                $requestData,
                static function () use ($order, $auth, $paymentSource, $paymentToken, $paymentData) {
                    if ($paymentToken instanceof WC_Payment_Token) {
                        return krepling_subscriptions_process_posted_wc_payment_token($order, $paymentToken);
                    }

                    if ($auth && 'new_card' === $paymentSource) {
                        return krepling_subscriptions_process_authenticated_new_card($order, $auth);
                    }

                    return krepling_subscriptions_process_guest_checkout($order, [
                        'defer_signup_create_until_after_payment' => !empty($paymentData['defer_signup_create_until_after_payment']),
                    ]);
                }
            );

            krepling_subscriptions_store_meta_on_targets(
                [$order],
                $recurringMeta,
                $gateway,
                'Krepling recurring payment details updated on the subscription.'
            );

            return [
                'result' => 'success',
                'redirect' => krepling_subscriptions_get_change_payment_redirect_url($order),
            ];
        }

        if ($legacySavedCardSelection) {
            throw new Exception(esc_html(krepling_subscriptions_legacy_saved_card_selection_message()));
        }

        $recurringMeta = krepling_subscriptions_with_request_data(
            $requestData,
            static function () use ($order, $auth, $paymentSource, $paymentToken, $paymentData) {
                if ($paymentToken instanceof WC_Payment_Token) {
                    return krepling_subscriptions_process_posted_wc_payment_token($order, $paymentToken);
                }

                if ($auth && 'new_card' === $paymentSource) {
                    return krepling_subscriptions_process_authenticated_new_card($order, $auth);
                }

                return krepling_subscriptions_process_guest_checkout($order, [
                    'defer_signup_create_until_after_payment' => !empty($paymentData['defer_signup_create_until_after_payment']),
                ]);
            }
        );

        $targets = krepling_subscriptions_get_targets_for_order($order);
        if (krepling_subscriptions_order_contains_subscription($order)) {
            $orderTypeNote = 'Krepling subscription sign-up payment confirmed.';
        } elseif (krepling_subscriptions_order_contains_renewal($order)) {
            $orderTypeNote = 'Krepling renewal payment confirmed.';
        } else {
            $orderTypeNote = 'Krepling payment confirmed.';
        }

        if (!$order->is_paid()) {
            $order->payment_complete();
        }

        krepling_subscriptions_store_meta_on_targets(
            $targets,
            $recurringMeta,
            $gateway,
            $orderTypeNote
        );
        krepling_subscriptions_schedule_debug_next_payment_for_targets(
            $targets,
            'apple_pay_checkout_success'
        );

        return [
            'result' => 'success',
            'redirect' => $gateway->get_return_url($order),
        ];
    }

    function krepling_subscriptions_process_payment(WC_Payment_Gateway $gateway, WC_Order $order)
    {
        try {
            return krepling_subscriptions_process_payment_or_throw($gateway, $order);
        } catch (Exception $exception) {
            $order->add_order_note(
                krepling_subscriptions_build_api_failure_order_note(
                    'Krepling subscription checkout failed:',
                    $exception->getMessage()
                )
            );
            $order->save();
            wc_add_notice($exception->getMessage(), 'error');

            return [
                'result' => 'failure',
            ];
        }
    }
}

if (!function_exists('krepling_subscriptions_process_block_payment')) {
    function krepling_subscriptions_process_block_payment(WC_Order $order, array $paymentData = [])
    {
        // A retry after a dropped connection must not start (and charge) a second subscription.
        if (function_exists('krepling_already_paid_response')) {
            $alreadyPaid = krepling_already_paid_response($order);
            if ($alreadyPaid !== null) {
                return $alreadyPaid;
            }
        }

        $gateway = krepling_subscriptions_get_gateway_instance();
        $isSubscriptionContext = krepling_subscriptions_should_process_block_checkout_order($order);

        if (!($gateway instanceof WC_Payment_Gateway)) {
            return [
                'status' => 500,
                'message' => __('Krepling payment gateway is unavailable. Please contact the store administrator.', 'krepling-pay-for-woocommerce'),
                'card_details_status' => 1,
                'thankyou_url' => null,
                'result_type' => 'gateway_unavailable',
                'retryable' => false,
                'error_code' => 'krepling_gateway_unavailable',
            ];
        }

        try {
            $paymentResult = krepling_subscriptions_process_block_payment_or_throw(
                $gateway,
                $order,
                $paymentData
            );

            return [
                'status' => 1,
                'message' => __('Payment Successful', 'krepling-pay-for-woocommerce'),
                'card_details_status' => 1,
                'thankyou_url' => !empty($paymentResult['redirect'])
                    ? (string) $paymentResult['redirect']
                    : $order->get_checkout_order_received_url(),
                'result_type' => $isSubscriptionContext
                    ? (
                        krepling_subscriptions_is_subscription_order($order)
                            ? 'subscription_payment_method_change'
                            : 'subscription_signup'
                    )
                    : 'payment_success',
                'retryable' => false,
                'error_code' => '',
            ];
        } catch (Exception $exception) {
            $order->add_order_note(
                krepling_subscriptions_build_api_failure_order_note(
                    $isSubscriptionContext
                        ? 'Krepling subscription block checkout failed:'
                        : 'Krepling block checkout failed:',
                    $exception->getMessage()
                )
            );
            $order->save();

            return [
                'status' => 422,
                'message' => $exception->getMessage(),
                'card_details_status' => 1,
                'thankyou_url' => null,
                'result_type' => $isSubscriptionContext
                    ? 'subscription_payment_error'
                    : 'payment_error',
                'retryable' => false,
                'error_code' => $isSubscriptionContext
                    ? 'krepling_subscription_payment_error'
                    : 'krepling_payment_error',
            ];
        }
    }
}

if (!function_exists('krepling_subscriptions_process_scheduled_payment')) {
    function krepling_subscriptions_process_scheduled_payment($amountToCharge, $renewalOrder)
    {
        if (!($renewalOrder instanceof WC_Order)) {
            return;
        }

        $sources = [$renewalOrder];

        if (function_exists('wcs_get_subscriptions_for_renewal_order')) {
            foreach ((array) wcs_get_subscriptions_for_renewal_order($renewalOrder) as $subscription) {
                if ($subscription instanceof WC_Order) {
                    $sources[] = $subscription;
                    $parentOrder = method_exists($subscription, 'get_parent') ? $subscription->get_parent() : null;
                    if ($parentOrder instanceof WC_Order) {
                        $sources[] = $parentOrder;
                    }
                }
            }
        }

        // Most specific first: the renewal order (WooCommerce Subscriptions copies the
        // subscription's current payment details onto it), then the subscription, then
        // its original order only to fill gaps. Merging the other way round let the
        // original order's card win, so a subscription whose card had been changed was
        // still charged on the sign-up card (KRPL-455).
        $recurringMeta = [];
        foreach ($sources as $source) {
            $recurringMeta = array_merge(array_filter(krepling_subscriptions_get_recurring_meta($source)), $recurringMeta);
            $recurringMeta = krepling_subscriptions_fill_recurring_meta_from_payment_token($recurringMeta, $source);
        }

        $recurringMeta['customer_id'] = krepling_subscriptions_ensure_customer_id($recurringMeta, $renewalOrder);
        $recurringMeta = krepling_subscriptions_normalize_payment_identifiers($recurringMeta);

        if (
            empty($recurringMeta['customer_id']) ||
            !krepling_subscriptions_is_payment_method_id((string) ($recurringMeta['payment_method_id'] ?? ''))
        ) {
            $renewalOrder->add_order_note('Krepling renewal payment could not start because the subscription is still linked to legacy stored payment details. Reconnect the payment method from My Account before the next automatic renewal.');
            $renewalOrder->save();

            krepling_subscriptions_fail_renewal_order($renewalOrder, 'Krepling renewal payment failed because the subscription is still linked to legacy stored payment details.');

            return;
        }

        try {
            $payload = array_merge(krepling_subscriptions_build_payload_base($renewalOrder), [
                'paymentSourceType' => sanitize_key((string) ($recurringMeta['payment_source'] ?? '')) === 'apple_pay'
                    ? 'apple_pay'
                    : 'card',
                'customerId' => $recurringMeta['customer_id'],
                'paymentMethodId' => $recurringMeta['payment_method_id'],
                'amount' => [
                    'currency' => $renewalOrder->get_currency() ?: get_woocommerce_currency(),
                    'value' => number_format((float) $amountToCharge, 2, '.', ''),
                ],
                'transactionContext' => [
                    'type' => 'subscription_renewal',
                    'initiator' => 'merchant',
                    'offSession' => true,
                    'initialTransactionId' => sanitize_text_field((string) ($recurringMeta['initial_transaction_id'] ?? '')),
                    'networkTransactionId' => sanitize_text_field((string) ($recurringMeta['network_transaction_id'] ?? '')),
                ],
                'woo' => krepling_subscriptions_build_renewal_woo_context($renewalOrder),
                'idempotencyKey' => krepling_subscriptions_build_idempotency_key(
                    'subscription_renewal_payment',
                    $renewalOrder,
                    [$recurringMeta['payment_method_id']]
                ),
            ]);
            $response = krepling_subscriptions_subscription_api_request(
                '/checkout/subscription/renewal-payment',
                $payload
            );
            krepling_subscriptions_assert_subscription_api_success($response, 'Krepling renewal payment failed.');

            $transactionId = krepling_subscriptions_extract_transaction_id($response);

            if ($transactionId !== '') {
                $renewalOrder->set_transaction_id($transactionId);
            }

            if (class_exists('WC_Subscriptions_Manager') && is_callable(['WC_Subscriptions_Manager', 'process_subscription_payments_on_order'])) {
                WC_Subscriptions_Manager::process_subscription_payments_on_order($renewalOrder);
            }

            if (!$renewalOrder->is_paid()) {
                $renewalOrder->payment_complete($transactionId);
            }

            $renewalOrder->add_order_note('Krepling scheduled subscription renewal payment completed successfully.');
            $renewalOrder->save();
        } catch (Throwable $throwable) {
            krepling_subscriptions_fail_renewal_order($renewalOrder, 'Krepling renewal payment failed: ' . $throwable->getMessage());
        }
    }
}

if (!function_exists('krepling_subscriptions_fail_renewal_order')) {
    /**
     * Mark a renewal order Failed the way WooCommerce Subscriptions expects from a
     * gateway (KRPL-455). Subscriptions listens for a renewal order moving to
     * failed: it records the failed payment and puts the subscription On hold, so
     * the shopper can pay the order or update their card. Calling
     * process_subscription_payment_failure_on_order() alone left the order
     * "Pending payment". That call stays as a fallback for a subscription that
     * is somehow still active afterwards.
     */
    function krepling_subscriptions_fail_renewal_order(WC_Order $renewalOrder, $message)
    {
        if (!$renewalOrder->has_status('failed')) {
            $renewalOrder->update_status('failed', $message);
        } else {
            $renewalOrder->add_order_note($message);
        }

        if (!function_exists('wcs_get_subscriptions_for_renewal_order')) {
            return;
        }

        $stillActive = false;
        foreach ((array) wcs_get_subscriptions_for_renewal_order($renewalOrder) as $subscription) {
            if (is_object($subscription) && method_exists($subscription, 'has_status') && $subscription->has_status('active')) {
                $stillActive = true;
            }
        }

        if ($stillActive && class_exists('WC_Subscriptions_Manager') && is_callable(['WC_Subscriptions_Manager', 'process_subscription_payment_failure_on_order'])) {
            WC_Subscriptions_Manager::process_subscription_payment_failure_on_order($renewalOrder);
        }
    }
}

if (!function_exists('krepling_subscriptions_payment_meta')) {
    function krepling_subscriptions_payment_meta($paymentMeta, $subscription)
    {
        if (!($subscription instanceof WC_Order)) {
            return $paymentMeta;
        }

        $keys = krepling_subscriptions_meta_keys();
        $recurringMeta = krepling_subscriptions_get_recurring_meta($subscription);

        $paymentMeta['krepling'] = [
            'post_meta' => [
                $keys['email'] => [
                    'value' => $recurringMeta['email'],
                    'label' => 'Krepling Login Email',
                ],
                $keys['customer_id'] => [
                    'value' => $recurringMeta['customer_id'],
                    'label' => 'Krepling Customer ID',
                ],
                $keys['payment_method_id'] => [
                    'value' => $recurringMeta['payment_method_id'],
                    'label' => 'Krepling Payment Method ID',
                ],
                $keys['user_id'] => [
                    'value' => (string) $recurringMeta['user_id'],
                    'label' => 'Krepling User ID',
                ],
                $keys['wc_payment_token_id'] => [
                    'value' => (string) $recurringMeta['wc_payment_token_id'],
                    'label' => 'WooCommerce Payment Token ID',
                ],
                $keys['card_brand'] => [
                    'value' => $recurringMeta['card_brand'],
                    'label' => 'Krepling Card Brand',
                ],
                $keys['card_last4'] => [
                    'value' => $recurringMeta['card_last4'],
                    'label' => 'Krepling Card Last 4',
                ],
                $keys['card_expiry_month'] => [
                    'value' => $recurringMeta['card_expiry_month'],
                    'label' => 'Krepling Card Expiry Month',
                ],
                $keys['card_expiry_year'] => [
                    'value' => $recurringMeta['card_expiry_year'],
                    'label' => 'Krepling Card Expiry Year',
                ],
                $keys['card_name'] => [
                    'value' => $recurringMeta['card_name'],
                    'label' => 'Krepling Cardholder Name',
                ],
                $keys['masked_card'] => [
                    'value' => $recurringMeta['masked_card'],
                    'label' => 'Krepling Masked Card',
                ],
                $keys['payment_source'] => [
                    'value' => $recurringMeta['payment_source'],
                    'label' => 'Krepling Payment Source',
                ],
                $keys['address_id'] => [
                    'value' => (string) $recurringMeta['address_id'],
                    'label' => 'Krepling Address ID',
                ],
                $keys['initial_transaction_id'] => [
                    'value' => $recurringMeta['initial_transaction_id'],
                    'label' => 'Krepling Initial Transaction ID',
                ],
                $keys['network_transaction_id'] => [
                    'value' => $recurringMeta['network_transaction_id'],
                    'label' => 'Krepling Network Transaction ID',
                ],
            ],
        ];

        return $paymentMeta;
    }
}

if (!function_exists('krepling_subscriptions_validate_payment_meta')) {
    function krepling_subscriptions_validate_payment_meta($paymentMethodId, $paymentMeta)
    {
        if ('krepling' !== $paymentMethodId) {
            return;
        }

        $keys = krepling_subscriptions_meta_keys();
        $gatewayMeta = isset($paymentMeta[$paymentMethodId]) && is_array($paymentMeta[$paymentMethodId])
            ? $paymentMeta[$paymentMethodId]
            : $paymentMeta;
        $postMeta = isset($gatewayMeta['post_meta']) && is_array($gatewayMeta['post_meta'])
            ? $gatewayMeta['post_meta']
            : [];
        $readMetaValue = static function (array $meta, $key) {
            if (!isset($meta[$key])) {
                return '';
            }

            $value = $meta[$key];

            if (is_array($value) && array_key_exists('value', $value)) {
                return $value['value'];
            }

            return is_scalar($value) ? (string) $value : '';
        };

        $email = sanitize_email((string) $readMetaValue($postMeta, $keys['email']));
        $customerId = sanitize_text_field((string) $readMetaValue($postMeta, $keys['customer_id']));
        $paymentMethodId = sanitize_text_field((string) $readMetaValue($postMeta, $keys['payment_method_id']));
        $paymentTokenId = absint($readMetaValue($postMeta, $keys['wc_payment_token_id']));

        if (!is_email($email) && $customerId === '') {
            throw new Exception('A valid Krepling Login Email or Krepling Customer ID is required.');
        }

        if ($paymentMethodId === '' && $paymentTokenId < 1) {
            throw new Exception('A Krepling Payment Method ID or WooCommerce Payment Token ID is required.');
        }

        if (
            $paymentTokenId > 0 &&
            class_exists('WC_Payment_Tokens')
        ) {
            $paymentToken = WC_Payment_Tokens::get($paymentTokenId);

            if (
                !($paymentToken instanceof WC_Payment_Token) ||
                !method_exists($paymentToken, 'get_gateway_id') ||
                'krepling' !== $paymentToken->get_gateway_id()
            ) {
                throw new Exception('The WooCommerce Payment Token ID must reference a valid Krepling payment method.');
            }
        }

        if ($customerId === '' && $paymentTokenId < 1) {
            throw new Exception('A Krepling Customer ID is required for automatic renewals.');
        }
    }
}

if (!function_exists('krepling_subscriptions_save_other_payment_meta')) {
    function krepling_subscriptions_save_other_payment_meta($subscription, $table, $metaKey, $metaValue)
    {
        return;
    }
}

if (!function_exists('krepling_subscriptions_changed_failing_payment_method')) {
    function krepling_subscriptions_changed_failing_payment_method($originalOrder, $renewalOrder)
    {
        if (!($renewalOrder instanceof WC_Order)) {
            return;
        }

        if ($originalOrder instanceof WC_Order) {
            krepling_subscriptions_copy_recurring_meta($renewalOrder, $originalOrder);
            $originalOrder->save();
        }

        if (function_exists('wcs_get_subscriptions_for_renewal_order')) {
            foreach ((array) wcs_get_subscriptions_for_renewal_order($renewalOrder) as $subscription) {
                if (!($subscription instanceof WC_Order)) {
                    continue;
                }

                krepling_subscriptions_copy_recurring_meta($renewalOrder, $subscription);
                $subscription->save();
            }
        }
    }
}

if (!function_exists('krepling_subscriptions_failing_payment_method_updated')) {
    /**
     * WooCommerce Subscriptions: a failed renewal was paid, so future renewals should
     * use the payment method on that renewal order. On Krepling's own checkout path
     * this fires from payment_complete(), before the new card is stored; that store
     * (krepling_subscriptions_store_meta_on_targets) then updates the subscription
     * too. This keeps any other path (e.g. a merchant marking it paid) in step.
     */
    function krepling_subscriptions_failing_payment_method_updated($subscription, $renewalOrder)
    {
        if (!($subscription instanceof WC_Order) || !($renewalOrder instanceof WC_Order)) {
            return;
        }

        krepling_subscriptions_copy_recurring_meta($renewalOrder, $subscription);
        krepling_subscriptions_sync_card_display_meta($subscription);
        $subscription->save();
    }
}

if (!function_exists('krepling_subscriptions_sync_card_display_meta')) {
    /**
     * Keep the display copy of the card (masked number, type, expiry) in step with
     * the _krepling_card_* fields of the card that last paid. Recurring meta without a
     * masked number used to leave the previous card's "**** 5439" in place.
     */
    function krepling_subscriptions_sync_card_display_meta(WC_Order $target)
    {
        $last4 = preg_replace('/\D+/', '', (string) $target->get_meta('_krepling_card_last4'));
        if (strlen($last4) !== 4) {
            return;
        }

        $target->update_meta_data('_krepling_recurring_masked_card', '**** **** **** ' . $last4);

        $brand = sanitize_key((string) $target->get_meta('_krepling_card_brand'));
        if ($brand !== '') {
            $target->update_meta_data('_krepling_recurring_card_type', $brand);
        }

        $month = absint($target->get_meta('_krepling_card_expiry_month'));
        $year = absint($target->get_meta('_krepling_card_expiry_year'));
        if ($month >= 1 && $month <= 12 && $year > 0) {
            $target->update_meta_data('_krepling_recurring_card_expiry', sprintf('%02d/%02d', $month, $year % 100));
        }
    }
}

if (!function_exists('krepling_subscriptions_get_debug_renewal_override_options')) {
    function krepling_subscriptions_get_debug_renewal_override_options()
    {
        return [
            '' => __('Standard billing schedule', 'krepling-pay-for-woocommerce'),
            '5_minutes' => __('Every 5 minutes (debug)', 'krepling-pay-for-woocommerce'),
        ];
    }
}

if (!function_exists('krepling_subscriptions_normalize_debug_renewal_override')) {
    function krepling_subscriptions_normalize_debug_renewal_override($value)
    {
        $value = sanitize_key((string) $value);
        $allowed = array_keys(krepling_subscriptions_get_debug_renewal_override_options());

        return in_array($value, $allowed, true) ? $value : '';
    }
}

if (!function_exists('krepling_subscriptions_debug_renewal_interval_minutes_from_override')) {
    function krepling_subscriptions_debug_renewal_interval_minutes_from_override($value)
    {
        return krepling_subscriptions_normalize_debug_renewal_override($value) === '5_minutes' ? 5 : 0;
    }
}

if (!function_exists('krepling_subscriptions_product_debug_renewal_override')) {
    function krepling_subscriptions_product_debug_renewal_override($product)
    {
        if (!is_object($product) || !is_callable([$product, 'get_meta'])) {
            return '';
        }

        $override = krepling_subscriptions_normalize_debug_renewal_override(
            $product->get_meta('_krepling_debug_renewal_override', true)
        );

        if ($override !== '') {
            return $override;
        }

        if (is_callable([$product, 'get_parent_id'])) {
            $parentId = absint($product->get_parent_id());
            if ($parentId > 0) {
                $parentProduct = wc_get_product($parentId);
                if (is_object($parentProduct) && is_callable([$parentProduct, 'get_meta'])) {
                    return krepling_subscriptions_normalize_debug_renewal_override(
                        $parentProduct->get_meta('_krepling_debug_renewal_override', true)
                    );
                }
            }
        }

        return '';
    }
}

if (!function_exists('krepling_subscriptions_subscription_debug_renewal_override')) {
    function krepling_subscriptions_subscription_debug_renewal_override($subscription)
    {
        if (!is_object($subscription) || !is_callable([$subscription, 'get_meta'])) {
            return '';
        }

        $override = krepling_subscriptions_normalize_debug_renewal_override(
            $subscription->get_meta('_krepling_debug_renewal_override', true)
        );

        if ($override !== '') {
            return $override;
        }

        if (!is_callable([$subscription, 'get_items'])) {
            return '';
        }

        foreach ($subscription->get_items() as $item) {
            if (!is_object($item) || !is_callable([$item, 'get_product'])) {
                continue;
            }

            $override = krepling_subscriptions_product_debug_renewal_override($item->get_product());
            if ($override !== '') {
                return $override;
            }
        }

        return '';
    }
}

if (!function_exists('krepling_subscriptions_debug_renewal_interval_minutes')) {
    function krepling_subscriptions_debug_renewal_interval_minutes($subscription)
    {
        $override = krepling_subscriptions_subscription_debug_renewal_override($subscription);
        $minutes = krepling_subscriptions_debug_renewal_interval_minutes_from_override($override);

        if ($minutes <= 0) {
            return 0;
        }

        $interval = 1;
        if (is_object($subscription) && is_callable([$subscription, 'get_billing_interval'])) {
            $interval = max(1, absint($subscription->get_billing_interval()));
        }

        return $minutes * $interval;
    }
}

if (!function_exists('krepling_subscriptions_render_debug_renewal_override_field')) {
    function krepling_subscriptions_render_debug_renewal_override_field()
    {
        if (
            !krepling_subscriptions_debug_renewal_override_enabled() ||
            !function_exists('woocommerce_wp_select')
        ) {
            return;
        }

        echo '<div class="options_group show_if_subscription show_if_variable-subscription">';
        woocommerce_wp_select([
            'id' => '_krepling_debug_renewal_override',
            'label' => __('Debug renewal cadence', 'krepling-pay-for-woocommerce'),
            'description' => __(
                'Development only. Overrides the normal subscription schedule and sets the next renewal 5 minutes after each successful payment.',
                'krepling-pay-for-woocommerce'
            ),
            'desc_tip' => true,
            'options' => krepling_subscriptions_get_debug_renewal_override_options(),
        ]);
        echo '</div>';
    }
}

if (!function_exists('krepling_subscriptions_save_debug_renewal_override_field')) {
    function krepling_subscriptions_save_debug_renewal_override_field($product)
    {
        if (
            !krepling_subscriptions_debug_renewal_override_enabled() ||
            !is_object($product) ||
            !is_callable([$product, 'update_meta_data'])
        ) {
            return;
        }

        $product->update_meta_data(
            '_krepling_debug_renewal_override',
            krepling_subscriptions_normalize_debug_renewal_override(
                krepling_subscriptions_post_value('_krepling_debug_renewal_override')
            )
        );
    }
}

if (!function_exists('krepling_subscriptions_apply_debug_override_to_subscription')) {
    function krepling_subscriptions_apply_debug_override_to_subscription($subscription)
    {
        if (
            !krepling_subscriptions_debug_renewal_override_enabled() ||
            !is_object($subscription) ||
            !is_callable([$subscription, 'update_meta_data'])
        ) {
            return;
        }

        $override = krepling_subscriptions_subscription_debug_renewal_override($subscription);

        if ($override === '') {
            if (is_callable([$subscription, 'delete_meta_data'])) {
                $subscription->delete_meta_data('_krepling_debug_renewal_override');
            }
        } else {
            $subscription->update_meta_data('_krepling_debug_renewal_override', $override);
        }

        if (is_callable([$subscription, 'save'])) {
            $subscription->save();
        }
    }
}

if (!function_exists('krepling_subscriptions_schedule_debug_next_payment')) {
    function krepling_subscriptions_schedule_debug_next_payment($subscription, $context = '')
    {
        static $rescheduledSubscriptions = [];

        if (
            !krepling_subscriptions_debug_renewal_override_enabled() ||
            !is_object($subscription) ||
            !is_callable([$subscription, 'can_date_be_updated']) ||
            !is_callable([$subscription, 'update_dates']) ||
            !is_callable([$subscription, 'get_id'])
        ) {
            return;
        }

        $subscriptionId = absint($subscription->get_id());
        if ($subscriptionId > 0 && isset($rescheduledSubscriptions[$subscriptionId])) {
            return;
        }

        $minutes = krepling_subscriptions_debug_renewal_interval_minutes($subscription);

        if ($minutes <= 0 || !$subscription->can_date_be_updated('next_payment')) {
            return;
        }

        $nextPaymentTimestamp = time() + ($minutes * MINUTE_IN_SECONDS);

        try {
            $subscription->update_dates(
                [
                    'next_payment' => gmdate('Y-m-d H:i:s', $nextPaymentTimestamp),
                ],
                'gmt'
            );

            if (is_callable([$subscription, 'save'])) {
                $subscription->save();
            }

            if ($subscriptionId > 0) {
                $rescheduledSubscriptions[$subscriptionId] = true;
            }

            krepling_subscriptions_debug_log('debug_renewal_override.applied', [
                'subscription_id' => $subscriptionId,
                'minutes' => $minutes,
                'context' => sanitize_key((string) $context),
                'next_payment_gmt' => gmdate('Y-m-d H:i:s', $nextPaymentTimestamp),
            ]);
        } catch (Exception $e) {
            krepling_subscriptions_debug_log('debug_renewal_override.failed', [
                'subscription_id' => $subscriptionId,
                'minutes' => $minutes,
                'context' => sanitize_key((string) $context),
                'message' => $e->getMessage(),
            ]);
        }
    }
}

if (!function_exists('krepling_subscriptions_handle_checkout_created_subscription')) {
    function krepling_subscriptions_handle_checkout_created_subscription($subscription)
    {
        krepling_subscriptions_apply_debug_override_to_subscription($subscription);
    }
}

if (!function_exists('krepling_subscriptions_handle_subscription_payment_complete')) {
    function krepling_subscriptions_handle_subscription_payment_complete($subscription)
    {
        krepling_subscriptions_schedule_debug_next_payment($subscription, 'payment_complete');
    }
}

if (!function_exists('krepling_subscriptions_handle_subscription_status_active')) {
    function krepling_subscriptions_handle_subscription_status_active($subscription)
    {
        krepling_subscriptions_schedule_debug_next_payment($subscription, 'status_active');
    }
}

