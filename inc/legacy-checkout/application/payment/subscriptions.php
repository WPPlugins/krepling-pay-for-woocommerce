<?php

defined('ABSPATH') || exit;

if (!function_exists('krepling_legacy_checkout_subscription_payment')) {
    /**
     * Tokenized Krepling subscription create for the legacy checkout (Subscribe mode).
     *
     * When the shopper chose "Subscribe" + a plan, route the order through the services
     * `/subscriptions/checkout` endpoint: the gateway charges cycle 1 against the saved
     * `kpm_` payment method and creates the native Krepling `Subscription`. The WooCommerce
     * order is KEPT (for inventory/fulfilment/history) and marked paid FROM that initial
     * charge — the plugin runs NO separate one-time charge here, so the card is charged once.
     *
     * Returns the same response array shape as the one-time handler
     * (`krepling_wc_block_payment`) so the existing dispatcher/JS handle it unchanged.
     *
     * @param WC_Order $order       The order created for this checkout.
     * @param array    $paymentData The tokenized payment data (holds the kpm_ token).
     * @param array    $selection   Result of krepling_read_subscription_selection().
     * @return array
     */
    function krepling_legacy_checkout_subscription_payment(WC_Order $order, array $paymentData, array $selection)
    {
        $buildResponse = static function (array $args = []) use ($order) {
            return [
                'status' => isset($args['status']) ? (int) $args['status'] : 500,
                'message' => isset($args['message']) ? (string) $args['message'] : 'Subscription payment failed',
                'card_details_status' => isset($args['card_details_status']) ? (int) $args['card_details_status'] : 1,
                'thankyou_url' => $args['thankyou_url'] ?? null,
                'order_id' => $order->get_id(),
                'order_key' => $order->get_order_key(),
                'result_type' => isset($args['result_type']) ? sanitize_key((string) $args['result_type']) : '',
            ];
        };

        // A retry after a dropped connection must not start (and charge) a second subscription.
        if (function_exists('krepling_already_paid_response')) {
            $alreadyPaid = krepling_already_paid_response($order);
            if ($alreadyPaid !== null) {
                return $buildResponse($alreadyPaid);
            }
        }

        // Resolve the kpm_ subscription payment-method token already obtained at tokenize.
        $paymentMethodId = '';
        foreach (['paymentMethodId', 'payment_method_id'] as $key) {
            $candidate = sanitize_text_field((string) ($paymentData[$key] ?? ''));
            if ($candidate !== '') {
                $paymentMethodId = $candidate;
                break;
            }
        }
        $customerId = '';
        foreach (['customerId', 'customer_id'] as $key) {
            $candidate = sanitize_text_field((string) ($paymentData[$key] ?? ''));
            if ($candidate !== '') {
                $customerId = $candidate;
                break;
            }
        }

        // Prefer a real kpm_ token (what the gateway's _get_payment_method resolves).
        $token = '';
        if (function_exists('krepling_subscriptions_is_kpm_token')) {
            if (krepling_subscriptions_is_kpm_token($paymentMethodId)) {
                $token = $paymentMethodId;
            } elseif (krepling_subscriptions_is_kpm_token($customerId)) {
                $token = $customerId;
            }
        }
        if ($token === '') {
            $token = $paymentMethodId !== '' ? $paymentMethodId : $customerId;
        }

        if ($token === '') {
            return $buildResponse([
                'status' => 422,
                'message' => 'Unable to start the subscription: the payment method was not tokenized.',
                'result_type' => 'subscription_missing_token',
            ]);
        }

        $planId = sanitize_text_field((string) ($selection['plan_id'] ?? ''));
        if ($planId === '') {
            return $buildResponse([
                'status' => 422,
                'message' => 'Unable to start the subscription: no plan was selected.',
                'result_type' => 'subscription_missing_plan',
            ]);
        }

        // Price the subscription from the plan as the gateway reports it (not from posted
        // values) and apply its subscribe-and-save discount to the order before charging.
        $trustedPlan = function_exists('krepling_trusted_subscription_plan')
            ? krepling_trusted_subscription_plan($planId)
            : null;
        if (!is_array($trustedPlan)) {
            return $buildResponse([
                'status' => 422,
                'message' => 'Unable to start the subscription: the selected plan is no longer available. Please choose another plan.',
                'result_type' => 'subscription_plan_unavailable',
            ]);
        }
        krepling_apply_subscription_discount_to_order($order, $trustedPlan);

        // Recurring amount = the FINAL (already discounted) cart total, in minor units.
        // This is charged now (cycle 1) and on every renewal.
        $currency = strtoupper((string) $order->get_currency());
        $decimals = function_exists('wc_get_price_decimals') ? (int) wc_get_price_decimals() : 2;
        $amountMinor = (int) round((float) $order->get_total() * pow(10, $decimals));
        if ($amountMinor < 1) {
            return $buildResponse([
                'status' => 422,
                'message' => 'Unable to start the subscription: the order total is invalid.',
                'result_type' => 'subscription_invalid_amount',
            ]);
        }

        $customerEmail = sanitize_email((string) $order->get_billing_email());
        $firstName = sanitize_text_field((string) $order->get_billing_first_name());
        $lastName = sanitize_text_field((string) $order->get_billing_last_name());
        $customerName = trim($firstName . ' ' . $lastName);

        // snake_case matches the services _CHECKOUT_FIELDS exactly (currency has no camelCase alias).
        // payment_count omitted on purpose — the gateway derives fixed-duration from plan.payment_count.
        // start_date omitted on purpose — the gateway defaults it to today (first payment = first cycle).
        $payload = [
            'plan_id' => $planId,
            'payment_method_id' => $token,
            'customer_email' => $customerEmail,
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'idempotency_key' => 'wc-sub-' . $order->get_id() . '-' . $order->get_order_key(),
        ];
        if ($customerId !== '') {
            $payload['customer_id'] = $customerId;
        }
        if ($customerName !== '') {
            $payload['customer_name'] = $customerName;
        }
        if ($firstName !== '') {
            $payload['first_name'] = $firstName;
        }
        if ($lastName !== '') {
            $payload['last_name'] = $lastName;
        }

        if (!function_exists('krepling_services_json_request')) {
            return $buildResponse([
                'status' => 500,
                'message' => 'Krepling services client is not available.',
                'result_type' => 'subscription_no_client',
            ]);
        }

        if (function_exists('krepling_log_debug_message')) {
            krepling_log_debug_message('[KREPLING CHECKOUT DEBUG] legacy_subscription_checkout.request => ' . wp_json_encode([
                'order_id' => $order->get_id(),
                'plan_id' => $planId,
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'payment_method_id_present' => $token !== '',
                'billing_handled_by' => 'stored payment method (token path)',
            ]));
        }

        $response = krepling_services_json_request('POST', '/subscriptions/checkout', $payload, true);

        if (is_wp_error($response)) {
            return $buildResponse([
                'status' => 502,
                'message' => $response->get_error_message(),
                'result_type' => 'subscription_request_error',
            ]);
        }

        $statusCode = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        $body = is_array($body) ? $body : [];

        if (function_exists('krepling_log_debug_message')) {
            krepling_log_debug_message('[KREPLING CHECKOUT DEBUG] legacy_subscription_checkout.response => ' . wp_json_encode([
                'http_status' => $statusCode,
                'order_id' => $order->get_id(),
                'subscription_id' => isset($body['subscription']['id']) ? (string) $body['subscription']['id'] : '',
                'created' => ($statusCode >= 200 && $statusCode < 300),
            ]));
        }

        if ($statusCode < 200 || $statusCode >= 300) {
            // Surface the gateway/services message so the shopper sees a real reason
            // (the services layer nests it under detail.message). The WC order is left
            // UNPAID so the shopper can retry.
            $message = '';
            if (isset($body['detail']) && is_array($body['detail']) && isset($body['detail']['message'])) {
                $message = (string) $body['detail']['message'];
            } elseif (isset($body['message']) && is_string($body['message'])) {
                $message = (string) $body['message'];
            } elseif (isset($body['detail']) && is_string($body['detail'])) {
                $message = (string) $body['detail'];
            }
            $message = trim(wp_strip_all_tags($message));

            return $buildResponse([
                'status' => ($statusCode >= 400 && $statusCode < 500) ? $statusCode : 502,
                'message' => $message !== '' ? $message : 'We could not start your subscription. Please try again.',
                'result_type' => 'subscription_declined',
            ]);
        }

        // Success — the gateway already charged cycle 1 and created the native Subscription.
        $subscription = isset($body['subscription']) && is_array($body['subscription']) ? $body['subscription'] : [];
        $initialCharge = isset($body['initial_charge']) && is_array($body['initial_charge']) ? $body['initial_charge'] : [];
        $subscriptionId = sanitize_text_field((string) ($subscription['id'] ?? ''));
        $transactionId = sanitize_text_field((string) ($initialCharge['tsys_transaction_id'] ?? ''));
        if ($transactionId === '') {
            $transactionId = sanitize_text_field((string) ($initialCharge['id'] ?? ''));
        }

        try {
            $order->update_meta_data('_krepling_checkout_mode', 'subscribe');
            if ($subscriptionId !== '') {
                $order->update_meta_data('_krepling_subscription_id', $subscriptionId);
            }
            $order->update_meta_data('_krepling_subscription_recurring_amount_minor', $amountMinor);
            $order->update_meta_data('_krepling_subscription_recurring_currency', $currency);

            if ($transactionId !== '') {
                $order->set_transaction_id($transactionId);
            }
            // Mark the WC order paid FROM the subscription's initial charge — no second charge.
            if (!$order->is_paid()) {
                $order->payment_complete($transactionId);
            }

            $note = 'Krepling subscription created';
            if ($subscriptionId !== '') {
                $note .= ' (' . $subscriptionId . ')';
            }
            $note .= '. Initial cycle charged via /subscriptions/checkout.';
            $order->add_order_note($note);
            $order->save();
        } catch (Throwable $throwable) {
            // The subscription + first charge already succeeded upstream — never fail the
            // customer over a local finalisation hiccup; flag the order for review instead.
            if (!$order->is_paid() && !in_array($order->get_status(), ['on-hold', 'processing', 'completed'], true)) {
                $order->update_status('on-hold', 'Krepling subscription created upstream but order finalization needs review.');
            } else {
                $order->add_order_note('Krepling subscription created upstream but order finalization needs review.');
            }
            $order->save();

            return $buildResponse([
                'status' => 1,
                'message' => 'Subscription started',
                'thankyou_url' => $order->get_checkout_order_received_url(),
                'result_type' => 'subscription_finalization_warning',
            ]);
        }

        return $buildResponse([
            'status' => 1,
            'message' => 'Subscription started',
            'thankyou_url' => $order->get_checkout_order_received_url(),
            'result_type' => 'subscription_created',
        ]);
    }
}
