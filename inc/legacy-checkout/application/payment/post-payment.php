<?php

defined('ABSPATH') || exit;

if (!function_exists('krepling_new_legacy_checkout_maybe_create_signup_user_after_payment')) {
    function krepling_new_legacy_checkout_maybe_create_signup_user_after_payment(array $paymentResponse, $order = null, array $context = [])
    {
        $status = isset($paymentResponse['status']) ? (int) $paymentResponse['status'] : 0;
        $resultType = isset($paymentResponse['result_type']) ? sanitize_key((string) $paymentResponse['result_type']) : '';
        $signupResult = null;
        $addressSaveResult = null;
        $cardSaveResult = null;

        if ($status !== 1) {
            krepling_new_legacy_checkout_signup_debug_log('newLegacySignup after_payment_skipped', [
                'context' => isset($context['source']) ? sanitize_key((string) $context['source']) : '',
                'status' => $status,
                'result_type' => $resultType,
            ]);
            return $paymentResponse;
        }

        $signupResult = krepling_new_legacy_checkout_maybe_create_signup_user([
            'after_payment' => true,
            'context' => isset($context['source']) ? (string) $context['source'] : 'legacy_tokenized_payment',
            'allow_guest_fallback_after_payment' => !empty($context['allow_guest_fallback_after_payment']),
            'payment_source' => isset($context['payment_source']) ? (string) $context['payment_source'] : '',
            'order' => $order,
        ]);

        if (is_wp_error($signupResult)) {
            if ($order instanceof WC_Order) {
                // Krepling only creates accounts for verified emails; a guest who paid without
                // verifying is expected, not a failure the merchant needs to act on.
                $needsVerification = stripos($signupResult->get_error_message(), 'verification is required') !== false;
                $order->add_order_note(
                    $needsVerification
                        ? 'Guest checkout: no Krepling Pay account was created because the shopper did not verify their email. The payment is unaffected.'
                        : 'Krepling account creation after payment failed: ' . $signupResult->get_error_message()
                );
                $order->save();
            }

            krepling_new_legacy_checkout_signup_debug_log('newLegacySignup after_payment_failed', [
                'context' => isset($context['source']) ? sanitize_key((string) $context['source']) : '',
                'order_id' => $order instanceof WC_Order ? $order->get_id() : 0,
                'status' => $status,
                'result_type' => $resultType,
                'code' => $signupResult->get_error_code(),
                'message' => $signupResult->get_error_message(),
            ]);

            $paymentResponse['post_payment_signup_status'] = 'failed';
            $paymentResponse['post_payment_signup_message'] = $signupResult->get_error_message();
            $paymentResponse['post_payment_signup_error_code'] = $signupResult->get_error_code();

            return $paymentResponse;
        }

        $paymentResponse['post_payment_signup_status'] = sanitize_key((string) ($signupResult['status'] ?? 'skipped'));
        if (!empty($signupResult['message'])) {
            $paymentResponse['post_payment_signup_message'] = (string) $signupResult['message'];
        }

        // Record on the order that a Krepling Pay account was newly created during
        // this checkout, so the order confirmation page can show the
        // "account created" banner. Additive meta only — does not affect the
        // payment, signup, or session logic above. Only 'created' (a brand-new
        // account) qualifies; 'already_created'/existing accounts are excluded.
        if (
            $order instanceof WC_Order &&
            is_array($signupResult) &&
            sanitize_key((string) ($signupResult['status'] ?? '')) === 'created'
        ) {
            $accountEmail = '';
            if (!empty($signupResult['login_email'])) {
                $accountEmail = sanitize_email((string) $signupResult['login_email']);
            } elseif (
                isset($signupResult['authentication']) &&
                is_array($signupResult['authentication']) &&
                !empty($signupResult['authentication']['login_email'])
            ) {
                $accountEmail = sanitize_email((string) $signupResult['authentication']['login_email']);
            }
            if ($accountEmail === '') {
                $accountEmail = sanitize_email((string) $order->get_billing_email());
            }

            $order->update_meta_data('_krepling_account_created', 'yes');
            if ($accountEmail !== '') {
                $order->update_meta_data('_krepling_account_email', $accountEmail);
            }
            $order->save();
        }

        if (function_exists('krepling_new_legacy_checkout_maybe_attach_address_to_created_user')) {
            $addressSaveResult = krepling_new_legacy_checkout_maybe_attach_address_to_created_user(
                is_array($signupResult) ? $signupResult : [],
                $order,
                $context
            );
        }

        if (is_array($addressSaveResult) && !empty($addressSaveResult['status'])) {
            $paymentResponse['post_payment_address_save_status'] = sanitize_key((string) $addressSaveResult['status']);

            if (!empty($addressSaveResult['message'])) {
                $paymentResponse['post_payment_address_save_message'] = (string) $addressSaveResult['message'];
            }

            if (
                $paymentResponse['post_payment_address_save_status'] === 'failed' &&
                $order instanceof WC_Order
            ) {
                $order->add_order_note(
                    'Krepling address save after payment failed: ' . (string) ($addressSaveResult['message'] ?? 'Unknown error.')
                );
                $order->save();
            }
        }

        if (function_exists('krepling_new_legacy_checkout_maybe_attach_tokenized_card_to_created_user')) {
            $cardSaveResult = krepling_new_legacy_checkout_maybe_attach_tokenized_card_to_created_user(
                is_array($signupResult) ? $signupResult : [],
                $order,
                $context
            );
        }

        if (is_array($cardSaveResult) && !empty($cardSaveResult['status'])) {
            $paymentResponse['post_payment_card_save_status'] = sanitize_key((string) $cardSaveResult['status']);

            if (!empty($cardSaveResult['message'])) {
                $paymentResponse['post_payment_card_save_message'] = (string) $cardSaveResult['message'];
            }

            if (
                $paymentResponse['post_payment_card_save_status'] === 'failed' &&
                $order instanceof WC_Order
            ) {
                $order->add_order_note(
                    'Krepling payment card save after payment failed: ' . (string) ($cardSaveResult['message'] ?? 'Unknown error.')
                );
                $order->save();
            }
        }

        if (
            $order instanceof WC_Order &&
            function_exists('krepling_new_legacy_checkout_store_post_payment_ephemeral_auth') &&
            is_array($signupResult) &&
            isset($signupResult['authentication']) &&
            is_array($signupResult['authentication'])
        ) {
            $authentication = $signupResult['authentication'];
            $ephemeralAuthContext = is_array($authentication['auth_context'] ?? null)
                ? $authentication['auth_context']
                : [];

            if (empty($ephemeralAuthContext)) {
                $ephemeralAuthContext = [
                    'token' => sanitize_text_field((string) ($authentication['session_token'] ?? '')),
                    'login_email' => sanitize_email((string) (
                        $authentication['login_email'] ??
                        $signupResult['login_email'] ??
                        ''
                    )),
                    'customer_id' => sanitize_text_field((string) (
                        $authentication['customer_id'] ??
                        $signupResult['customer_id'] ??
                        ''
                    )),
                    'shopper_token' => function_exists('krepling_wc_session_shopper_token')
                        ? sanitize_text_field((string) krepling_wc_session_shopper_token())
                        : '',
                ];
            }

            krepling_new_legacy_checkout_store_post_payment_ephemeral_auth(
                $order,
                $ephemeralAuthContext,
                [
                    'source' => isset($context['source']) ? sanitize_key((string) $context['source']) : '',
                ]
            );

            if (
                function_exists('krepling_wc_session_get') &&
                function_exists('krepling_new_legacy_checkout_restore_signup_session_from_marker')
            ) {
                $postPaymentMarker = krepling_wc_session_get('krepling_post_payment_ephemeral_auth', []);
                $postPaymentMarker = is_array($postPaymentMarker) ? $postPaymentMarker : [];

                if (
                    !empty($postPaymentMarker['session_token']) &&
                    is_email((string) ($postPaymentMarker['login_email'] ?? ''))
                ) {
                    $restoreResult = krepling_new_legacy_checkout_restore_signup_session_from_marker(
                        $postPaymentMarker,
                        'after_payment_signup'
                    );

                    if (
                        !empty($postPaymentMarker['verified_identifier_state']) &&
                        is_array($postPaymentMarker['verified_identifier_state']) &&
                        function_exists('krepling_wc_session_set')
                    ) {
                        krepling_wc_session_set(
                            'krepling_verified_smart_identifier',
                            $postPaymentMarker['verified_identifier_state']
                        );
                    }

                    if (function_exists('krepling_wc_session_commit')) {
                        krepling_wc_session_commit();
                    }

                    if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
                        krepling_new_legacy_checkout_signup_debug_log('newLegacySignup after_payment_session_restore', [
                            'context' => isset($context['source']) ? sanitize_key((string) $context['source']) : '',
                            'order_id' => $order->get_id(),
                            'status' => is_array($restoreResult) ? (string) ($restoreResult['status'] ?? '') : '',
                            'method' => is_array($restoreResult) ? (string) ($restoreResult['method'] ?? '') : '',
                        ]);
                    }
                }
            }
        }

        krepling_new_legacy_checkout_signup_debug_log('newLegacySignup after_payment_completed', [
            'context' => isset($context['source']) ? sanitize_key((string) $context['source']) : '',
            'order_id' => $order instanceof WC_Order ? $order->get_id() : 0,
            'status' => $status,
            'result_type' => $resultType,
            'signup_status' => $paymentResponse['post_payment_signup_status'],
            'address_save_status' => isset($paymentResponse['post_payment_address_save_status'])
                ? (string) $paymentResponse['post_payment_address_save_status']
                : 'not_attempted',
            'card_save_status' => isset($paymentResponse['post_payment_card_save_status'])
                ? (string) $paymentResponse['post_payment_card_save_status']
                : 'not_attempted',
        ]);

        return $paymentResponse;
    }
}

