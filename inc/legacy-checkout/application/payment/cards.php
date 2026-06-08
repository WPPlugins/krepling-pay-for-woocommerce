<?php

defined('ABSPATH') || exit;

if (!function_exists('krepling_new_legacy_checkout_merge_attached_card_into_session_user_detail')) {
    function krepling_new_legacy_checkout_merge_attached_card_into_session_user_detail(array $attachedCardResponse, array $context = [])
    {
        if (
            !function_exists('krepling_wc_session_user_detail') ||
            !function_exists('krepling_store_user_detail_state')
        ) {
            return false;
        }

        $userDetail = krepling_wc_session_user_detail();
        if (!is_object($userDetail)) {
            return false;
        }

        $cardId = sanitize_text_field((string) ($attachedCardResponse['cardId'] ?? ''));
        if ($cardId === '') {
            return false;
        }

        if (function_exists('krepling_wc_session_unmark_deleted_payment_method_id')) {
            krepling_wc_session_unmark_deleted_payment_method_id($cardId);
        }

        if (
            function_exists('krepling_find_payment_method') &&
            krepling_find_payment_method($userDetail, $cardId)
        ) {
            return true;
        }

        $cardHolderName = sanitize_text_field((string) ($attachedCardResponse['cardHolderName'] ?? ($context['card_holder_name'] ?? '')));
        $cardType = sanitize_key((string) ($attachedCardResponse['cardType'] ?? ($context['card_type'] ?? '')));
        $maskedCardNumber = preg_replace('/\D+/', '', (string) ($attachedCardResponse['maskedCardNumber'] ?? ($context['masked_card_number'] ?? '')));
        $customerId = sanitize_text_field((string) ($attachedCardResponse['customerId'] ?? ($context['customer_id'] ?? '')));
        $expiryDate = sanitize_text_field((string) ($context['expiry_date'] ?? ''));

        $nameParts = preg_split('/\s+/', trim($cardHolderName)) ?: [];
        $firstName = sanitize_text_field((string) array_shift($nameParts));
        $lastName = sanitize_text_field(trim(implode(' ', $nameParts)));

        $paymentMethodEntry = array_filter([
            'cardId' => $cardId,
            'cardType' => $cardType,
            'maskedCardNumber' => $maskedCardNumber,
            'cardHolderFirstName' => $firstName,
            'cardHolderLastName' => $lastName,
            'cardHolderName' => $cardHolderName,
            'customerId' => $customerId,
            'expiryDate' => $expiryDate,
            'cvvMasking' => '999',
            'isNewCard' => true,
            'isSetdefaultCard' => false,
        ], static function ($value) {
            return $value !== null && $value !== '';
        });

        $normalized = function_exists('krepling_normalize_authenticated_user_detail_payload')
            ? krepling_normalize_authenticated_user_detail_payload($userDetail, [
                ['paymentMethodVM' => [$paymentMethodEntry]],
            ])
            : null;

        if (!is_array($normalized) || empty($normalized)) {
            return false;
        }

        $normalizedObject = json_decode(wp_json_encode($normalized));
        if (!$normalizedObject) {
            return false;
        }

        krepling_store_user_detail_state($normalizedObject);
        return true;
    }
}

if (!function_exists('krepling_new_legacy_checkout_maybe_attach_tokenized_card_to_created_user')) {
    function krepling_new_legacy_checkout_maybe_attach_tokenized_card_to_created_user(array $signupResult, $order = null, array $context = [])
    {
        $signupStatus = sanitize_key((string) ($signupResult['status'] ?? ''));
        $paymentSource = sanitize_key((string) ($context['payment_source'] ?? ''));
        $tokenizedCard = is_array($context['tokenized_card'] ?? null)
            ? $context['tokenized_card']
            : [];
        $customerId = sanitize_text_field((string) ($tokenizedCard['customer_id'] ?? ''));
        $paymentMethodId = sanitize_text_field((string) ($tokenizedCard['payment_method_id'] ?? ''));
        $cardHolderName = sanitize_text_field((string) ($tokenizedCard['card_holder_name'] ?? ''));
        $cardType = sanitize_key((string) ($tokenizedCard['card_type'] ?? ''));
        $maskedCardNumber = preg_replace('/\D+/', '', (string) ($tokenizedCard['masked_card_number'] ?? ''));
        $expiryMonth = preg_replace('/\D+/', '', (string) ($tokenizedCard['expiry_month'] ?? ''));
        $expiryYear = preg_replace('/\D+/', '', (string) ($tokenizedCard['expiry_year'] ?? ''));
        $expiryDate = '';
        $merchantSettings = get_option('woocommerce_krepling_settings');
        $merchantId = is_array($merchantSettings)
            ? sanitize_text_field((string) ($merchantSettings['merchant_id'] ?? ''))
            : '';
        $auth = [];
        $authentication = is_array($signupResult['authentication'] ?? null)
            ? $signupResult['authentication']
            : [];
        $userIdValue = '';
        $payload = [];
        $response = null;
        $responseCode = 0;
        $responseBody = '';
        $decodedResponse = null;
        $upstream = [];
        $serviceStatus = null;
        $message = '';
        $requestContext = sanitize_key((string) ($context['source'] ?? ''));
        $skip = static function ($reason, array $details = []) use ($requestContext) {
            if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
                // TODO: remove post-payment tokenized card attach skip logging after new-user saved-card linking is verified in staging.
                krepling_new_legacy_checkout_signup_debug_log('newLegacySignup attach_card_skipped', array_merge([
                    'context' => $requestContext,
                    'reason' => (string) $reason,
                ], $details));
            }

            return [
                'status' => 'skipped',
                'reason' => (string) $reason,
            ];
        };

        if (!in_array($signupStatus, ['created', 'already_created'], true)) {
            return $skip('signup_not_created', [
                'signup_status' => $signupStatus,
            ]);
        }

        if ($paymentSource !== 'new_card') {
            return $skip('payment_source_not_new_card', [
                'payment_source' => $paymentSource,
            ]);
        }

        if ($customerId === '' || $paymentMethodId === '') {
            return $skip('missing_tokenized_payment_ids', [
                'customer_id_present' => $customerId !== '',
                'payment_method_id_present' => $paymentMethodId !== '',
            ]);
        }

        if ($cardHolderName === '' && $order instanceof WC_Order) {
            $cardHolderName = trim((string) $order->get_formatted_billing_full_name());
        }

        if ($expiryMonth !== '' && $expiryYear !== '') {
            $expiryDate = $expiryMonth . '/' . $expiryYear;
        }

        if ($cardHolderName === '' || $cardType === '' || $merchantId === '') {
            return $skip('missing_card_metadata', [
                'card_holder_name_present' => $cardHolderName !== '',
                'card_type' => $cardType,
                'merchant_id_present' => $merchantId !== '',
            ]);
        }

        $auth = is_array($authentication['auth_context'] ?? null)
            ? $authentication['auth_context']
            : [];

        if (
            empty($auth) &&
            !empty($authentication['session_token']) &&
            is_email((string) ($authentication['login_email'] ?? $signupResult['login_email'] ?? ''))
        ) {
            $auth = [
                'token' => sanitize_text_field((string) $authentication['session_token']),
                'login_email' => sanitize_email((string) ($authentication['login_email'] ?? $signupResult['login_email'] ?? '')),
                'user_id' => sanitize_text_field((string) ($authentication['user_id'] ?? '')),
                'customer_id' => sanitize_text_field((string) ($authentication['customer_id'] ?? $signupResult['customer_id'] ?? '')),
                'user_detail' => null,
            ];
        }

        if (empty($auth)) {
            $auth = krepling_new_legacy_checkout_authenticated_session_context();
        }

        if (empty($auth) || empty($auth['token']) || empty($auth['login_email'])) {
            return $skip('missing_authenticated_session', [
                'authentication_status' => (string) ($authentication['status'] ?? ''),
                'authentication_method' => (string) ($authentication['method'] ?? ''),
                'auth_context_present' => !empty($authentication['auth_context']),
            ]);
        }

        $userIdValue = sanitize_text_field((string) ($auth['user_id'] ?? ''));
        if ($userIdValue === '') {
            $userIdValue = sanitize_text_field((string) ($auth['customer_id'] ?? $signupResult['customer_id'] ?? ''));
        }

        $payload = [
            'UserToken' => (string) ($auth['token'] ?? ''),
            'CustomerId' => $customerId,
            'PaymentMethodId' => $paymentMethodId,
            'HostedFieldsTokenized' => true,
            'UserId' => $userIdValue,
            'CardHolderFullName' => $cardHolderName,
            'CardType' => $cardType,
            'CardToken' => null,
            'MaskedCardNumber' => $maskedCardNumber !== '' ? $maskedCardNumber : null,
            'MerchantId' => $merchantId,
        ];

        if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
            // TODO: remove post-payment tokenized card attach debug logging after new-user saved-card linking is verified in staging.
            krepling_new_legacy_checkout_signup_debug_log('newLegacySignup attach_card_request', [
                'context' => $requestContext,
                'user_id_present' => $userIdValue !== '',
                'user_id_fallback_customer_id' => $userIdValue !== '' && empty($auth['user_id']),
                'customer_id_present' => $customerId !== '',
                'payment_method_id_present' => $paymentMethodId !== '',
                'card_holder_name_present' => $cardHolderName !== '',
                'card_type' => $cardType,
                'masked_card_number_present' => $maskedCardNumber !== '',
                'masked_payload' => function_exists('krepling_redact_log_value')
                    ? krepling_redact_log_value($payload)
                    : (function_exists('krepling_mask_sensitive') ? krepling_mask_sensitive($payload) : $payload),
                'raw_payload' => $payload,
            ]);
        }

        if (!function_exists('krepling_services_json_request')) {
            return [
                'status' => 'failed',
                'message' => 'Krepling services request helper is unavailable.',
            ];
        }

        $response = krepling_services_json_request(
            'POST',
            '/checkout/payment-card/add',
            $payload,
            true
        );

        if (is_wp_error($response)) {
            if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
                // TODO: remove post-payment tokenized card attach debug logging after new-user saved-card linking is verified in staging.
                krepling_new_legacy_checkout_signup_debug_log('newLegacySignup attach_card_failed', [
                    'context' => $requestContext,
                    'code' => $response->get_error_code(),
                    'message' => $response->get_error_message(),
                ]);
            }

            return [
                'status' => 'failed',
                'message' => $response->get_error_message(),
                'error_code' => $response->get_error_code(),
            ];
        }

        $responseCode = (int) wp_remote_retrieve_response_code($response);
        $responseBody = (string) wp_remote_retrieve_body($response);
        $decodedResponse = json_decode($responseBody, true);
        $upstream = is_array($decodedResponse) && function_exists('krepling_service_extract_upstream_data')
            ? krepling_service_extract_upstream_data($decodedResponse)
            : (is_array($decodedResponse) ? $decodedResponse : []);
        $serviceStatus = isset($upstream['status']) ? (int) $upstream['status'] : null;

        if (!empty($upstream['message'])) {
            $message = (string) $upstream['message'];
        } elseif (is_array($decodedResponse) && !empty($decodedResponse['message'])) {
            $message = (string) $decodedResponse['message'];
        } elseif (is_string($decodedResponse) && trim($decodedResponse) !== '') {
            $message = trim($decodedResponse);
        }

        if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
            // TODO: remove post-payment tokenized card attach response logging after new-user saved-card linking is verified in staging.
            krepling_new_legacy_checkout_signup_debug_log('newLegacySignup attach_card_response', [
                'context' => $requestContext,
                'response_code' => $responseCode,
                'service_status' => $serviceStatus,
                'message' => $message,
                'decoded_response_keys' => is_array($decodedResponse)
                    ? array_values(array_map('strval', array_keys($decodedResponse)))
                    : [],
                'response_body_masked' => is_string($responseBody) && $responseBody !== ''
                    ? (function_exists('krepling_redact_log_body')
                        ? krepling_redact_log_body($responseBody)
                        : $responseBody)
                    : '',
                'response_body_excerpt' => is_string($responseBody) && $responseBody !== ''
                    ? substr($responseBody, 0, 500)
                    : '',
                'response_body_raw' => $responseBody,
                'decoded_response_raw' => is_array($decodedResponse) ? $decodedResponse : null,
            ]);
        }

        $requestSucceeded = (
            $responseCode >= 200 &&
            $responseCode < 300 &&
            (
                $serviceStatus === null ||
                in_array($serviceStatus, [1, 200, 201], true) ||
                !empty($upstream['success']) ||
                (is_array($decodedResponse) && !empty($decodedResponse['success']))
            )
        );

        if (!$requestSucceeded) {
            if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
                // TODO: remove post-payment tokenized card attach debug logging after new-user saved-card linking is verified in staging.
                krepling_new_legacy_checkout_signup_debug_log('newLegacySignup attach_card_failed', [
                    'context' => $requestContext,
                    'response_code' => $responseCode,
                    'service_status' => $serviceStatus,
                    'message' => $message,
                    'decoded_response_keys' => is_array($decodedResponse)
                        ? array_values(array_map('strval', array_keys($decodedResponse)))
                        : [],
                    'response_body_masked' => is_string($responseBody) && $responseBody !== ''
                        ? (function_exists('krepling_redact_log_body')
                            ? krepling_redact_log_body($responseBody)
                            : $responseBody)
                        : '',
                    'response_body_excerpt' => is_string($responseBody) && $responseBody !== ''
                        ? substr($responseBody, 0, 500)
                        : '',
                    'response_body_raw' => $responseBody,
                    'decoded_response_raw' => is_array($decodedResponse) ? $decodedResponse : null,
                ]);
            }

            return [
                'status' => 'failed',
                'message' => $message !== '' ? $message : 'Unable to save the new payment card to the Krepling account.',
                'response_code' => $responseCode,
                'service_status' => $serviceStatus,
            ];
        }

        if (function_exists('krepling_refresh_authenticated_user_detail_state')) {
            krepling_refresh_authenticated_user_detail_state($auth);
        }

        $attachedCardPayload = is_array($decodedResponse) ? $decodedResponse : [];
        if (
            function_exists('krepling_new_legacy_checkout_merge_attached_card_into_session_user_detail') &&
            function_exists('krepling_find_payment_method') &&
            function_exists('krepling_wc_session_user_detail')
        ) {
            $attachedCardId = sanitize_text_field((string) ($attachedCardPayload['cardId'] ?? ''));
            $sessionUserDetail = krepling_wc_session_user_detail();
            $sessionHasAttachedCard = (
                $attachedCardId !== '' &&
                $sessionUserDetail &&
                krepling_find_payment_method($sessionUserDetail, $attachedCardId)
            );

            if (!$sessionHasAttachedCard) {
                $mergedIntoSession = krepling_new_legacy_checkout_merge_attached_card_into_session_user_detail(
                    $attachedCardPayload,
                    [
                        'customer_id' => $customerId,
                        'card_holder_name' => $cardHolderName,
                        'card_type' => $cardType,
                        'masked_card_number' => $maskedCardNumber,
                        'expiry_date' => $expiryDate,
                    ]
                );

                if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
                    // TODO: remove post-payment tokenized card session-merge logging after new-user saved-card linking is verified in staging.
                    krepling_new_legacy_checkout_signup_debug_log('newLegacySignup attach_card_session_merge', [
                        'context' => $requestContext,
                        'attached_card_id' => $attachedCardId,
                        'session_had_card_before_merge' => $sessionHasAttachedCard,
                        'merged_into_session' => $mergedIntoSession,
                    ]);
                }
            }
        }

        if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
            // TODO: remove post-payment tokenized card attach debug logging after new-user saved-card linking is verified in staging.
            krepling_new_legacy_checkout_signup_debug_log('newLegacySignup attach_card_succeeded', [
                'context' => $requestContext,
                'response_code' => $responseCode,
                'service_status' => $serviceStatus,
                'message' => $message,
                'response_body_masked' => is_string($responseBody) && $responseBody !== ''
                    ? (function_exists('krepling_redact_log_body')
                        ? krepling_redact_log_body($responseBody)
                        : $responseBody)
                    : '',
                'response_body_raw' => $responseBody,
                'decoded_response_raw' => is_array($decodedResponse) ? $decodedResponse : null,
            ]);
        }

        if (function_exists('krepling_wc_session_get') && function_exists('krepling_wc_session_set')) {
            $sessionKey = 'krepling_new_legacy_signup_created';
            $sessionMarker = krepling_wc_session_get($sessionKey, []);
            $cardHolderFullName = sanitize_text_field((string) ($attachedCardPayload['cardHolderName'] ?? $cardHolderName));
            $cardNameParts = preg_split('/\s+/', trim($cardHolderFullName)) ?: [];
            $attachedFirstName = sanitize_text_field((string) array_shift($cardNameParts));
            $attachedLastName = sanitize_text_field(trim(implode(' ', $cardNameParts)));
            $attachedCardEntry = array_filter([
                'cardId' => sanitize_text_field((string) ($attachedCardPayload['cardId'] ?? '')),
                'cardType' => sanitize_key((string) ($attachedCardPayload['cardType'] ?? $cardType)),
                'maskedCardNumber' => preg_replace('/\D+/', '', (string) ($attachedCardPayload['maskedCardNumber'] ?? $maskedCardNumber)),
                'cardHolderFirstName' => $attachedFirstName,
                'cardHolderLastName' => $attachedLastName,
                'expiryDate' => $expiryDate,
                'cvvMasking' => '999',
                'customerId' => sanitize_text_field((string) ($attachedCardPayload['customerId'] ?? $customerId)),
                'isNewCard' => true,
                'isSetdefaultCard' => false,
            ], static function ($value) {
                return $value !== null && $value !== '';
            });

            if (is_array($sessionMarker)) {
                $existingAttachedMethods = isset($sessionMarker['attached_payment_methods']) && is_array($sessionMarker['attached_payment_methods'])
                    ? $sessionMarker['attached_payment_methods']
                    : [];
                $existingAttachedMethods[] = $attachedCardEntry;

                if (function_exists('krepling_wc_session_unmark_deleted_payment_method_id')) {
                    krepling_wc_session_unmark_deleted_payment_method_id(
                        sanitize_text_field((string) ($attachedCardEntry['cardId'] ?? ''))
                    );
                }

                if (function_exists('krepling_merge_authenticated_payment_methods')) {
                    $existingAttachedMethods = krepling_merge_authenticated_payment_methods(
                        $existingAttachedMethods,
                        []
                    );
                }

                $sessionMarker['login_email'] = sanitize_email((string) ($signupResult['login_email'] ?? $sessionMarker['login_email'] ?? ''));
                $sessionMarker['attached_payment_methods'] = array_values(array_filter(array_map('krepling_normalize_authenticated_payment_method_entry', $existingAttachedMethods)));
                krepling_wc_session_set($sessionKey, $sessionMarker);

                if (function_exists('krepling_wc_session_commit')) {
                    krepling_wc_session_commit();
                }
            }
        }

        return [
            'status' => 'saved',
            'message' => $message !== '' ? $message : 'Payment card saved to the Krepling account.',
        ];
    }
}
