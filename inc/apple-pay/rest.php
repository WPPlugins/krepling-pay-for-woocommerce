<?php

defined('ABSPATH') || exit;

if (!function_exists('krepling_rest_apple_pay_session')) {
    function krepling_rest_apple_pay_session($request)
    {
        $verified = krepling_apple_pay_verify_rest_request($request);

        if (is_wp_error($verified)) {
            return $verified;
        }

        if (!krepling_is_apple_pay_frontend_available()) {
            return new WP_Error(
                'krepling_apple_pay_disabled',
                __('Apple Pay is not enabled for this gateway.', 'krepling-pay-for-woocommerce'),
                ['status' => 400]
            );
        }

        $validation_url = trim((string) $request->get_param('validationURL'));

        if ($validation_url === '') {
            $validation_url = trim((string) $request->get_param('validation_url'));
        }

        $merchant_session = krepling_request_apple_pay_merchant_session($validation_url);

        if (is_wp_error($merchant_session)) {
            return $merchant_session;
        }

        return rest_ensure_response([
            'success' => true,
            'merchantSession' => $merchant_session,
        ]);
    }
}

if (!function_exists('krepling_rest_apple_pay_authorize')) {
    function krepling_rest_apple_pay_authorize($request)
    {
        $verified = krepling_apple_pay_verify_rest_request($request);

        if (is_wp_error($verified)) {
            return $verified;
        }

        if (!krepling_is_apple_pay_frontend_available()) {
            return new WP_Error(
                'krepling_apple_pay_disabled',
                __('Apple Pay is not enabled for this gateway.', 'krepling-pay-for-woocommerce'),
                ['status' => 400]
            );
        }

        $source = krepling_sanitize_apple_pay_source($request->get_param('source'));
        $payment = $request->get_param('payment');
        $payment = is_array($payment) ? $payment : [];
        $details = $request->get_param('apple_pay_details');
        if (!is_array($details)) {
            $details = $request->get_param('applePayDetails');
        }
        $details = krepling_sanitize_apple_pay_details($details);
        $recurring_context = $request->get_param('applePayRecurringContext');
        if (!is_array($recurring_context)) {
            $recurring_context = $request->get_param('apple_pay_recurring_context');
        }
        $recurring_context = krepling_sanitize_apple_pay_recurring_context($recurring_context);
        $raw_payment_dump_path = krepling_dump_raw_apple_pay_payment($payment);

        if ($raw_payment_dump_path !== '' && function_exists('krepling_wc_block_debug_log')) {
            krepling_wc_block_debug_log('applePay raw payment dump path', $raw_payment_dump_path);
        }

        if (krepling_debug_capture_apple_pay_payment_only_enabled()) {
            // TODO: remove Apple Pay capture-only debug logging after staging verification is complete.
            krepling_apple_pay_debug_log('authorize.capture_only', [
                'dump_path' => $raw_payment_dump_path,
                'source' => $source,
                'client_recurring_context' => $recurring_context,
            ]);

            return new WP_Error(
                'krepling_apple_pay_capture_only',
                __('Apple Pay payment payload captured for debugging. Provider submission was skipped.', 'krepling-pay-for-woocommerce'),
                [
                    'status' => 409,
                    'dump_path' => $raw_payment_dump_path,
                ]
            );
        }

        if (krepling_is_placeholder_apple_pay_payment($payment)) {
            return new WP_Error(
                'krepling_apple_pay_placeholder_payment',
                __('Placeholder Apple Pay payment data is no longer supported. Use a native Apple Pay session to continue.', 'krepling-pay-for-woocommerce'),
                ['status' => 400]
            );
        }

        $order = krepling_create_apple_pay_order($source, $payment);

        if (is_wp_error($order)) {
            return $order;
        }

        $transaction_id = krepling_apple_pay_transaction_identifier($payment);
        $order->update_meta_data('_krepling_apple_pay_context', $source['context'] ?? 'default');
        $order->update_meta_data('_krepling_apple_pay_transaction_identifier', $transaction_id);
        if (!empty($recurring_context)) {
            $order->update_meta_data('_krepling_apple_pay_recurring_context', $recurring_context);
        }
        $order->save();

        $is_subscription_source = krepling_apple_pay_source_is_subscription($source);
        $requires_subscription_flow = krepling_apple_pay_order_requires_subscription_flow($order, $source);

        // TODO: remove Apple Pay subscription routing debug logging after the recurring subscription rollout is stable.
        krepling_apple_pay_debug_log('authorize.route_preflight', [
            'order_id' => $order->get_id(),
            'source' => $source,
            'is_subscription_source' => $is_subscription_source,
            'requires_subscription_flow' => $requires_subscription_flow,
            'client_recurring_context' => $recurring_context,
        ]);

        // TODO: remove Apple Pay flow decision logging after staging verification is complete.
        krepling_apple_pay_debug_log('authorize.flow_decision', [
            'order_id' => $order->get_id(),
            'flow' => $requires_subscription_flow ? 'subscription' : 'one_time',
            'service_target' => $requires_subscription_flow ? 'subscription_processor' : '/checkout/one-time-payment',
            'context' => sanitize_key((string) ($source['context'] ?? 'default')),
            'mode' => sanitize_key((string) ($source['mode'] ?? 'cart')),
        ]);

        if ($requires_subscription_flow) {
            return krepling_process_apple_pay_subscription_checkout(
                $order,
                $source,
                $payment,
                $details,
                $recurring_context
            );
        }

        $payload = krepling_build_apple_pay_service_payload($order, $payment, $details);
        if (is_wp_error($payload)) {
            $order->add_order_note(
                'Krepling Apple Pay payload validation failed: ' .
                sanitize_text_field($payload->get_error_message())
            );
            $order->save();
            return $payload;
        }

        $raw_request_dump_path = krepling_dump_raw_apple_pay_request_payload($payload);
        if ($raw_request_dump_path !== '' && function_exists('krepling_wc_block_debug_log')) {
            krepling_wc_block_debug_log('applePay authorize raw request dump path', $raw_request_dump_path);
        }

        krepling_wc_block_debug_log('applePay authorize payload', krepling_wc_block_mask_sensitive($payload));

        $response = krepling_services_json_request(
            'POST',
            '/checkout/one-time-payment',
            $payload,
            true
        );

        if (is_wp_error($response)) {
            $order->add_order_note(
                'Krepling Apple Pay request failed before a payment response was received: ' .
                sanitize_text_field($response->get_error_message())
            );
            $order->save();

            return new WP_Error(
                'krepling_apple_pay_service_unavailable',
                __('Unable to contact Krepling payment service. Please try again.', 'krepling-pay-for-woocommerce'),
                ['status' => 502]
            );
        }

        $response_code = (int) wp_remote_retrieve_response_code($response);
        $response_body = wp_remote_retrieve_body($response);
        $decoded_response = json_decode($response_body, true);

        krepling_wc_block_debug_log('applePay authorize response_code', $response_code);
        krepling_wc_block_debug_log('applePay authorize response_body', $response_body);

        if (!is_array($decoded_response)) {
            $order->add_order_note(
                'Krepling Apple Pay returned an invalid response body' .
                ($response_code ? ' (HTTP ' . $response_code . ').' : '.')
            );
            $order->save();

            return new WP_Error(
                'krepling_apple_pay_invalid_response',
                __('Received an invalid response from Krepling payment service. Please try again.', 'krepling-pay-for-woocommerce'),
                ['status' => $response_code ?: 502]
            );
        }

        $payment_status = strtolower((string) ($decoded_response['payment']['status'] ?? ''));
        $provider_transaction_id = sanitize_text_field((string) ($decoded_response['provider']['transaction_id'] ?? ''));
        $service_payment_id = sanitize_text_field((string) ($decoded_response['payment']['id'] ?? ''));
        $service_reference = sanitize_text_field((string) ($decoded_response['payment']['external_order_reference'] ?? ''));
        $provider_response_code = sanitize_text_field((string) ($decoded_response['provider']['response_code'] ?? ''));
        $customer_message = krepling_extract_service_error_message(
            $decoded_response,
            $response_code >= 500
                ? __('Krepling payment service is temporarily unavailable. Please try again.', 'krepling-pay-for-woocommerce')
                : __('Payment failed. Please try again.', 'krepling-pay-for-woocommerce')
        );

        $order->update_meta_data('_krepling_apple_pay_service_payment_status', $payment_status);
        $order->update_meta_data('_krepling_apple_pay_service_payment_id', $service_payment_id);
        $order->update_meta_data('_krepling_apple_pay_provider_transaction_id', $provider_transaction_id);
        $order->update_meta_data('_krepling_apple_pay_provider_response_code', $provider_response_code);
        if ($service_reference !== '') {
            $order->update_meta_data('_krepling_apple_pay_order_reference', $service_reference);
        }

        $api_succeeded = !empty($decoded_response['success']) &&
            in_array($payment_status, ['succeeded', 'processing', 'pending', 'authorized', 'submitted'], true);

        if ($api_succeeded) {
            $final_transaction_id = $provider_transaction_id !== '' ? $provider_transaction_id : ($service_payment_id !== '' ? $service_payment_id : $transaction_id);

            if ($payment_status === 'succeeded') {
                if ($final_transaction_id !== '') {
                    $order->set_transaction_id($final_transaction_id);
                }

                if (!$order->is_paid()) {
                    $order->payment_complete($final_transaction_id);
                }

                $order->add_order_note('Krepling Apple Pay confirmed via services one-time payment.');
            } elseif (!$order->is_paid() && !in_array($order->get_status(), ['on-hold', 'processing', 'completed'], true)) {
                $order->update_status(
                    'on-hold',
                    'Krepling Apple Pay is processing' .
                    ($service_payment_id !== '' ? ' (payment id ' . $service_payment_id . ')' : '') .
                    '.'
                );
            } else {
                $order->add_order_note(
                    'Krepling Apple Pay remains in a processing state' .
                    ($payment_status !== '' ? ' (' . $payment_status . ')' : '') .
                    '.'
                );
            }

            $order->save();

            if (
                ($source['mode'] ?? 'cart') === 'cart' &&
                function_exists('WC') &&
                WC()->cart
            ) {
                WC()->cart->empty_cart();
            }

            return rest_ensure_response([
                'success' => true,
                'message' => $customer_message,
                'order_id' => $order->get_id(),
                'redirect_url' => $order->get_checkout_order_received_url(),
                'transaction_id' => $final_transaction_id,
                'provider' => is_array($decoded_response['provider'] ?? null) ? $decoded_response['provider'] : [],
                'payment' => is_array($decoded_response['payment'] ?? null) ? $decoded_response['payment'] : [],
            ]);
        }

        if (
            $response_code < 500 &&
            !$order->is_paid() &&
            !in_array($order->get_status(), ['failed', 'cancelled', 'refunded', 'completed'], true)
        ) {
            $order->update_status('failed', 'Krepling Apple Pay failed: ' . sanitize_text_field($customer_message));
        } else {
            $order->add_order_note(
                'Krepling Apple Pay attempt failed' .
                ($response_code ? ' (HTTP ' . $response_code . ')' : '') .
                ': ' . sanitize_text_field($customer_message)
            );
        }
        $order->save();

        return new WP_Error(
            'krepling_apple_pay_payment_failed',
            $customer_message,
            ['status' => $response_code ?: 502]
        );
    }
}

if (!function_exists('krepling_register_apple_pay_rest_routes')) {
    function krepling_register_apple_pay_rest_routes()
    {
        register_rest_route('krepling-pay/v1', '/apple-pay/session', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => 'krepling_rest_apple_pay_session',
            'permission_callback' => 'krepling_apple_pay_rest_permission_callback',
        ]);

        register_rest_route('krepling-pay/v1', '/apple-pay/authorize', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => 'krepling_rest_apple_pay_authorize',
            'permission_callback' => 'krepling_apple_pay_rest_permission_callback',
        ]);
    }
}
add_action('rest_api_init', 'krepling_register_apple_pay_rest_routes');
