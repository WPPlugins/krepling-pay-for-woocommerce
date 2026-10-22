<?php

defined('ABSPATH') || exit;

if (!function_exists('krepling_new_legacy_checkout_contact_payload')) {
    function krepling_new_legacy_checkout_contact_payload()
    {
        $defaults = krepling_new_legacy_checkout_contact_defaults();

        return [
            'first_name' => sanitize_text_field((string) ($defaults['first_name'] ?? '')),
            'last_name' => sanitize_text_field((string) ($defaults['last_name'] ?? '')),
            'email' => sanitize_email((string) ($defaults['email'] ?? '')),
            'phone' => preg_replace('/\D+/', '', (string) ($defaults['phone'] ?? '')),
        ];
    }
}

if (!function_exists('krepling_new_legacy_checkout_validate_contact_payload')) {
    function krepling_new_legacy_checkout_validate_contact_payload(array $contact)
    {
        if ($contact['first_name'] === '') {
            krepling_validation_error('First name is a required field');
        }

        if ($contact['last_name'] === '') {
            krepling_validation_error('Last name is a required field');
        }

        if (
            !function_exists('krepling_is_valid_email_address') ||
            !krepling_is_valid_email_address($contact['email'])
        ) {
            krepling_validation_error('Email address is a required field');
        }
    }
}

if (!function_exists('krepling_new_legacy_checkout_signup_requested')) {
    function krepling_new_legacy_checkout_signup_requested()
    {
        return function_exists('krepling_request_bool') && krepling_request_bool('signup_required');
    }
}

if (!function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
    function krepling_new_legacy_checkout_signup_debug_log($label, $data = null)
    {
        // TODO: remove legacy deferred-signup debug logging after post-payment account creation is stable.
        if (function_exists('krepling_debug_log')) {
            krepling_debug_log($label, $data);
        }
    }
}

if (!function_exists('krepling_new_legacy_checkout_signup_session_fingerprint')) {
    function krepling_new_legacy_checkout_signup_session_fingerprint(array $payload)
    {
        return md5(
            implode('|', [
                strtolower(trim((string) ($payload['email'] ?? ''))),
                strtolower(trim((string) ($payload['identifier_type'] ?? ''))),
                trim((string) ($payload['normalized_identifier'] ?? '')),
            ])
        );
    }
}

if (!function_exists('krepling_new_legacy_checkout_signup_country_code_hint')) {
    function krepling_new_legacy_checkout_signup_country_code_hint($normalizedIdentifier, $phone, $countryIso2)
    {
        $normalizedIdentifier = trim((string) $normalizedIdentifier);
        $phone = preg_replace('/\D+/', '', (string) $phone);
        $countryIso2 = strtoupper(substr(trim((string) $countryIso2), 0, 2));

        if (
            $normalizedIdentifier !== '' &&
            function_exists('krepling_infer_lookup_country_code')
        ) {
            $inferred = krepling_infer_lookup_country_code([
                'normalized' => $normalizedIdentifier,
                'lookup_phone' => $phone,
                'country_iso2' => $countryIso2,
            ]);

            if ($inferred !== '') {
                return $inferred;
            }
        }

        if ($countryIso2 !== '' && function_exists('krepling_country_dial_code_from_iso2')) {
            return (string) krepling_country_dial_code_from_iso2($countryIso2);
        }

        return '';
    }
}

if (!function_exists('krepling_new_legacy_checkout_signup_payload')) {
    function krepling_new_legacy_checkout_signup_payload()
    {
        $contact = krepling_new_legacy_checkout_contact_payload();
        $identifierType = function_exists('krepling_request_string')
            ? sanitize_key((string) krepling_request_string('signup_identifier_type'))
            : '';
        $normalizedIdentifier = function_exists('krepling_request_raw_string')
            ? trim((string) krepling_request_raw_string('signup_normalized_identifier'))
            : '';
        $countryIso2 = function_exists('krepling_request_string')
            ? strtoupper(substr(trim((string) krepling_request_string('signup_country_iso2')), 0, 2))
            : '';
        $verifiedEmail = function_exists('krepling_request_email')
            ? strtolower(trim((string) krepling_request_email('signup_verified_email')))
            : '';
        $emailVerified = function_exists('krepling_request_bool') && krepling_request_bool('signup_email_verified');
        $countryCodeHint = '';
        $identifierState = [];
        $validationMessage = '';

        if ($identifierType === 'email' && $normalizedIdentifier === '') {
            $normalizedIdentifier = strtolower(trim((string) ($contact['email'] ?? '')));
        }

        if ($identifierType === 'phone') {
            $countryCodeHint = krepling_new_legacy_checkout_signup_country_code_hint(
                $normalizedIdentifier,
                $contact['phone'] ?? '',
                $countryIso2
            );
        }

        if (function_exists('krepling_resolve_account_identifier_state')) {
            $identifierState = krepling_resolve_account_identifier_state(
                $contact['email'] ?? '',
                $contact['phone'] ?? '',
                $countryCodeHint,
                $identifierType,
                $normalizedIdentifier,
                $countryIso2
            );
        }

        if (
            !function_exists('krepling_is_valid_email_address') ||
            !krepling_is_valid_email_address($contact['email'] ?? '')
        ) {
            $validationMessage = 'Enter a valid email address before continuing.';
        } elseif (!$emailVerified || $verifiedEmail === '' || $verifiedEmail !== strtolower(trim((string) ($contact['email'] ?? '')))) {
            $validationMessage = 'Verify your email address before continuing.';
        } elseif (($identifierState['identifier_type'] ?? '') === 'email') {
            if (
                !function_exists('krepling_is_valid_email_address') ||
                !krepling_is_valid_email_address($identifierState['email'] ?? '')
            ) {
                $validationMessage = 'Enter a valid email address before continuing.';
            }
        } elseif (($identifierState['identifier_type'] ?? '') === 'phone') {
            if (
                !function_exists('krepling_is_valid_phone_number') ||
                !krepling_is_valid_phone_number($identifierState['phone'] ?? '')
            ) {
                $validationMessage = 'Enter a valid phone number before continuing.';
            } elseif (
                !function_exists('krepling_is_valid_country_dial_code') ||
                !krepling_is_valid_country_dial_code($identifierState['country_code'] ?? '')
            ) {
                $validationMessage = 'Select your phone country code before continuing.';
            }
        } else {
            $validationMessage = 'Enter a valid email address or phone number before continuing.';
        }

        if ($validationMessage !== '') {
            return new WP_Error('krepling_new_legacy_signup_invalid', $validationMessage);
        }

        return [
            'contact' => $contact,
            'email_verified' => $emailVerified,
            'verified_email' => $verifiedEmail,
            'identifier_type' => (string) ($identifierState['identifier_type'] ?? ''),
            'normalized_identifier' => (string) ($identifierState['normalized_identifier'] ?? ''),
            'identifier_state' => $identifierState,
            'country_iso2' => $countryIso2,
            'email' => strtolower(trim((string) ($contact['email'] ?? ''))),
        ];
    }
}

if (!function_exists('krepling_new_legacy_checkout_has_authenticated_krepling_user')) {
    function krepling_new_legacy_checkout_has_authenticated_krepling_user()
    {
        $userDetail = function_exists('krepling_wc_session_user_detail')
            ? krepling_wc_session_user_detail()
            : null;

        return (
            is_object($userDetail) &&
            isset($userDetail->userVM) &&
            is_object($userDetail->userVM) &&
            !empty($userDetail->userVM->userId)
        );
    }
}

if (!function_exists('krepling_new_legacy_checkout_guest_post_payment_signup_payload')) {
    function krepling_new_legacy_checkout_guest_post_payment_signup_payload($order = null)
    {
        $contact = krepling_new_legacy_checkout_contact_payload();
        $postedEmail = function_exists('krepling_request_string')
            ? sanitize_email((string) krepling_request_string('billing_email'))
            : '';
        $postedPhone = function_exists('krepling_request_string')
            ? preg_replace('/\D+/', '', (string) krepling_request_string('billing_phone'))
            : '';
        $countryIso2 = '';
        $countryCode = '';
        $countryCodeHint = '';
        $identifierState = [];
        $verifiedIdentifier = krepling_new_legacy_checkout_verified_identifier_state();
        $verifiedType = isset($verifiedIdentifier['type']) ? sanitize_key((string) $verifiedIdentifier['type']) : '';
        $verifiedNormalized = isset($verifiedIdentifier['normalized'])
            ? trim((string) $verifiedIdentifier['normalized'])
            : '';
        $identifierTypeHint = '';
        $normalizedIdentifierHint = '';
        $validationMessage = '';
        $ignoreVerifiedIdentifier = false;

        if ($order instanceof WC_Order) {
            if ($contact['first_name'] === '') {
                $contact['first_name'] = sanitize_text_field((string) $order->get_billing_first_name());
            }

            if ($contact['last_name'] === '') {
                $contact['last_name'] = sanitize_text_field((string) $order->get_billing_last_name());
            }

            if (
                $contact['email'] === '' &&
                function_exists('krepling_is_valid_email_address') &&
                krepling_is_valid_email_address((string) $order->get_billing_email())
            ) {
                $contact['email'] = sanitize_email((string) $order->get_billing_email());
            }

            if ($contact['phone'] === '') {
                $contact['phone'] = preg_replace('/\D+/', '', (string) $order->get_billing_phone());
            }

            $countryIso2 = strtoupper(substr(trim((string) $order->get_billing_country()), 0, 2));
        }

        if ($countryIso2 === '') {
            $countryIso2 = strtoupper(substr(trim((string) krepling_request_string('billingCountry')), 0, 2));
        }

        if ($countryIso2 === '') {
            $countryIso2 = strtoupper(substr(trim((string) krepling_request_string('countryManually')), 0, 2));
        }

        if ($countryIso2 === '' && $verifiedType === 'phone' && !empty($verifiedIdentifier['country_iso2'])) {
            $countryIso2 = strtoupper(substr(trim((string) $verifiedIdentifier['country_iso2']), 0, 2));
        }

        if ($contact['email'] !== '') {
            $contact['email'] = sanitize_email((string) $contact['email']);
        }

        if (
            $postedEmail !== '' &&
            $verifiedType === 'email' &&
            function_exists('krepling_is_valid_email_address') &&
            krepling_is_valid_email_address($verifiedNormalized) &&
            strcasecmp($postedEmail, $verifiedNormalized) !== 0
        ) {
            $ignoreVerifiedIdentifier = true;
        }

        if (
            $postedPhone !== '' &&
            $verifiedType === 'phone' &&
            $verifiedNormalized !== ''
        ) {
            $verifiedPhoneDigits = preg_replace('/\D+/', '', (string) $verifiedNormalized);

            if ($verifiedPhoneDigits !== '' && $verifiedPhoneDigits !== $postedPhone) {
                $ignoreVerifiedIdentifier = true;
            }
        }

        if ($ignoreVerifiedIdentifier) {
            if (function_exists('krepling_wc_session_forget')) {
                krepling_wc_session_forget('krepling_pending_smart_identifier');
                krepling_wc_session_forget('krepling_verified_smart_identifier');
            }

            $verifiedType = '';
            $verifiedNormalized = '';
        }

        if (
            $verifiedType === 'email' &&
            function_exists('krepling_is_valid_email_address') &&
            krepling_is_valid_email_address($verifiedNormalized)
        ) {
            $contact['email'] = sanitize_email($verifiedNormalized);
        }

        $contact['phone'] = preg_replace('/\D+/', '', (string) $contact['phone']);
        $countryCode = function_exists('krepling_country_dial_code_from_iso2')
            ? krepling_country_dial_code_from_iso2($countryIso2)
            : '';

        if ($verifiedType === 'phone' && $verifiedNormalized !== '') {
            $identifierTypeHint = 'phone';
            $normalizedIdentifierHint = $verifiedNormalized;
            $countryCodeHint = krepling_new_legacy_checkout_signup_country_code_hint(
                $verifiedNormalized,
                $contact['phone'] ?? '',
                $countryIso2
            );
        } elseif ($verifiedType === 'email' && ($contact['email'] ?? '') !== '') {
            $identifierTypeHint = 'email';
            $normalizedIdentifierHint = (string) $contact['email'];
        } elseif (($contact['email'] ?? '') !== '') {
            $identifierTypeHint = 'email';
            $normalizedIdentifierHint = (string) $contact['email'];
        } elseif (($contact['phone'] ?? '') !== '') {
            $identifierTypeHint = 'phone';
        }

        if ($countryCodeHint !== '') {
            $countryCode = $countryCodeHint;
        }

        if (function_exists('krepling_resolve_account_identifier_state')) {
            $identifierState = krepling_resolve_account_identifier_state(
                $contact['email'] ?? '',
                $contact['phone'] ?? '',
                $countryCode,
                $identifierTypeHint,
                $normalizedIdentifierHint,
                $countryIso2
            );
        }

        if (
            !function_exists('krepling_is_valid_email_address') ||
            !krepling_is_valid_email_address($contact['email'] ?? '')
        ) {
            $validationMessage = 'Enter a valid email address before continuing.';
        } elseif (($identifierState['identifier_type'] ?? '') === 'email') {
            if (
                !function_exists('krepling_is_valid_email_address') ||
                !krepling_is_valid_email_address($identifierState['email'] ?? '')
            ) {
                $validationMessage = 'Enter a valid email address before continuing.';
            }
        } elseif (($identifierState['identifier_type'] ?? '') === 'phone') {
            if (
                !function_exists('krepling_is_valid_phone_number') ||
                !krepling_is_valid_phone_number($identifierState['phone'] ?? '')
            ) {
                $validationMessage = 'Enter a valid phone number before continuing.';
            } elseif (
                !function_exists('krepling_is_valid_country_dial_code') ||
                !krepling_is_valid_country_dial_code($identifierState['country_code'] ?? '')
            ) {
                $validationMessage = 'Select your phone country code before continuing.';
            }
        } else {
            $validationMessage = 'Enter a valid email address or phone number before continuing.';
        }

        if ($validationMessage !== '') {
            return new WP_Error('krepling_new_legacy_signup_guest_invalid', $validationMessage);
        }

        return [
            'contact' => $contact,
            'email_verified' => false,
            'verified_email' => '',
            'identifier_type' => (string) ($identifierState['identifier_type'] ?? ''),
            'normalized_identifier' => (string) ($identifierState['normalized_identifier'] ?? ''),
            'identifier_state' => $identifierState,
            'country_iso2' => $countryIso2,
            'email' => strtolower(trim((string) ($contact['email'] ?? ''))),
            'auto_guest_signup' => true,
        ];
    }
}

if (!function_exists('krepling_new_legacy_checkout_maybe_create_signup_user')) {
    function krepling_new_legacy_checkout_maybe_create_signup_user(array $options = [])
    {
        $deferUntilAfterPayment = !empty($options['defer_until_after_payment']);
        $afterPayment = !empty($options['after_payment']);
        $allowGuestFallbackAfterPayment = !empty($options['allow_guest_fallback_after_payment']);
        $paymentSource = isset($options['payment_source']) ? sanitize_key((string) $options['payment_source']) : '';
        $context = isset($options['context']) ? sanitize_key((string) $options['context']) : '';
        $sessionKey = 'krepling_new_legacy_signup_created';
        $sessionMarker = function_exists('krepling_wc_session_get')
            ? krepling_wc_session_get($sessionKey, [])
            : [];
        $signupPayload = [];
        $identifierState = [];
        $contact = [];
        $fingerprint = '';
        $saveUserData = [];
        $response = null;
        $responseCode = 500;
        $responseBody = '';
        $decodedResponse = null;
        $decodedResponseData = [];
        $decodedStatus = null;
        $decodedMessage = '';
        $apiSucceeded = false;
        $createdCustomerId = '';
        $signupRequested = krepling_new_legacy_checkout_signup_requested();
        $useGuestFallbackAfterPayment = (
            !$signupRequested &&
            $afterPayment &&
            $allowGuestFallbackAfterPayment &&
            $paymentSource === 'new_card' &&
            !krepling_new_legacy_checkout_has_authenticated_krepling_user()
        );

        if (!$signupRequested && !$useGuestFallbackAfterPayment) {
            return [
                'status' => 'skipped',
            ];
        }

        if ($deferUntilAfterPayment && !$afterPayment) {
            krepling_new_legacy_checkout_signup_debug_log('newLegacySignup deferred_pre_payment', [
                'context' => $context,
            ]);

            return [
                'status' => 'deferred',
            ];
        }

        if ($useGuestFallbackAfterPayment) {
            krepling_new_legacy_checkout_signup_debug_log('newLegacySignup guest_post_payment_fallback', [
                'context' => $context,
                'payment_source' => $paymentSource,
            ]);
            $signupPayload = krepling_new_legacy_checkout_guest_post_payment_signup_payload($options['order'] ?? null);
        } else {
            $signupPayload = krepling_new_legacy_checkout_signup_payload();
        }

        if (is_wp_error($signupPayload)) {
            krepling_new_legacy_checkout_signup_debug_log('newLegacySignup payload_error', [
                'context' => $context,
                'after_payment' => $afterPayment,
                'guest_fallback' => $useGuestFallbackAfterPayment,
                'code' => $signupPayload->get_error_code(),
                'message' => $signupPayload->get_error_message(),
            ]);
            return $signupPayload;
        }

        $fingerprint = krepling_new_legacy_checkout_signup_session_fingerprint($signupPayload);
        if (
            is_array($sessionMarker) &&
            !empty($sessionMarker['fingerprint']) &&
            hash_equals((string) $sessionMarker['fingerprint'], $fingerprint)
        ) {
            $result = [
                'status' => 'already_created',
            ];
            $existingAuth = function_exists('krepling_new_legacy_checkout_authenticated_session_context')
                ? krepling_new_legacy_checkout_authenticated_session_context()
                : [];
            $restoredAuthentication = [];

            if (!empty($existingAuth)) {
                $result['authentication'] = [
                    'status' => 'created_session',
                    'method' => 'existing_session',
                    'auth_context' => $existingAuth,
                ];
            }

            if (
                empty($existingAuth) &&
                function_exists('krepling_new_legacy_checkout_restore_signup_session_from_marker')
            ) {
                $restoredAuthentication = krepling_new_legacy_checkout_restore_signup_session_from_marker(
                    is_array($sessionMarker) ? $sessionMarker : [],
                    $context
                );
            }

            krepling_new_legacy_checkout_signup_debug_log('newLegacySignup already_created', [
                'context' => $context,
                'after_payment' => $afterPayment,
            ]);

            if (is_array($restoredAuthentication) && !empty($restoredAuthentication['status'])) {
                $result['authentication'] = $restoredAuthentication;
            }

            return $result;
        }

        krepling_new_legacy_checkout_signup_debug_log('newLegacySignup create_user_start', [
            'context' => $context,
            'after_payment' => $afterPayment,
            'guest_fallback' => $useGuestFallbackAfterPayment,
            'fingerprint' => $fingerprint,
        ]);

        $identifierState = is_array($signupPayload['identifier_state'] ?? null)
            ? $signupPayload['identifier_state']
            : [];
        $contact = is_array($signupPayload['contact'] ?? null)
            ? $signupPayload['contact']
            : [];
        $signupEmail = (
            function_exists('krepling_is_valid_email_address') &&
            krepling_is_valid_email_address((string) ($identifierState['email'] ?? ''))
        )
            ? (string) $identifierState['email']
            : (string) ($contact['email'] ?? '');

        $saveUserPhone = (string) ($identifierState['phone'] ?? $contact['phone'] ?? '');
        $saveUserCountryCode = (string) ($identifierState['country_code'] ?? '');
        $saveUserPhoneNumber = trim((string) ($identifierState['phone_e164'] ?? ''));

        if (
            $saveUserPhoneNumber === '' &&
            $saveUserPhone !== '' &&
            $saveUserCountryCode !== '' &&
            function_exists('krepling_build_phone_e164')
        ) {
            $saveUserPhoneNumber = (string) krepling_build_phone_e164($saveUserPhone, $saveUserCountryCode);
        }

        if ($saveUserPhoneNumber === '' && $saveUserPhone !== '') {
            $saveUserPhoneNumber = $saveUserPhone;
        }

        $saveUserData = [
            'Email' => $signupEmail,
            'FirstName' => (string) ($contact['first_name'] ?? ''),
            'LastName' => (string) ($contact['last_name'] ?? ''),
            'PhoneNumber' => $saveUserPhoneNumber,
            'CountryCode' => $saveUserCountryCode,
            'Password' => '',
            'IsEmailVerified' => true,
            'EmailVerificationToken' => '',
            'Metadata' => [
                'source' => 'woocommerce_legacy_checkout_rebuild',
                'identifier_type' => (string) ($identifierState['identifier_type'] ?? ''),
                'normalized_identifier' => (string) ($identifierState['normalized_identifier'] ?? ''),
            ],
        ];

        // krepling_mask_sensitive() lives in controller/legacy-api.php, which isn't loaded
        // on the WooCommerce place-order path (subscription checkouts crashed here).
        if (function_exists('krepling_debug_log') && function_exists('krepling_mask_sensitive')) {
            krepling_debug_log('newLegacySignup create_user_request', krepling_mask_sensitive($saveUserData));
        }

        $response = function_exists('krepling_services_json_request')
            ? krepling_services_json_request(
                'POST',
                '/checkout/signup/create-user',
                $saveUserData,
                true
            )
            : new WP_Error('krepling_new_legacy_signup_missing_service', 'Unable to create your Krepling account right now.');

        if (is_wp_error($response)) {
            krepling_new_legacy_checkout_signup_debug_log('newLegacySignup request_error', [
                'context' => $context,
                'after_payment' => $afterPayment,
                'guest_fallback' => $useGuestFallbackAfterPayment,
                'code' => $response->get_error_code(),
                'message' => $response->get_error_message(),
            ]);
            return new WP_Error(
                'krepling_new_legacy_signup_request_failed',
                $response->get_error_message()
            );
        }

        $responseCode = wp_remote_retrieve_response_code($response);
        $responseBody = wp_remote_retrieve_body($response);
        $decodedResponse = json_decode($responseBody, true);
        $authenticationResult = null;
        $responseShape = [];

        if (is_array($decodedResponse)) {
            $decodedResponseData = isset($decodedResponse['data']) && is_array($decodedResponse['data'])
                ? $decodedResponse['data']
                : $decodedResponse;
            $decodedStatus = isset($decodedResponseData['status'])
                ? (int) $decodedResponseData['status']
                : (isset($decodedResponse['status']) ? (int) $decodedResponse['status'] : null);
            $decodedMessage = !empty($decodedResponseData['message'])
                ? (string) $decodedResponseData['message']
                : (!empty($decodedResponse['message']) ? (string) $decodedResponse['message'] : '');

            if (
                $decodedMessage === '' &&
                !empty($decodedResponse['detail']) &&
                is_array($decodedResponse['detail'])
            ) {
                $firstDetail = $decodedResponse['detail'][0] ?? null;

                if (is_array($firstDetail) && !empty($firstDetail['msg'])) {
                    $decodedMessage = (string) $firstDetail['msg'];
                } elseif (is_string($firstDetail) && $firstDetail !== '') {
                    // The gateway's own validation errors arrive as {"detail": ["..."]}.
                    $decodedMessage = $firstDetail;
                }
            } elseif ($decodedMessage === '' && !empty($decodedResponse['detail']) && is_string($decodedResponse['detail'])) {
                $decodedMessage = (string) $decodedResponse['detail'];
            }

            $responseShape = [
                'context' => $context,
                'after_payment' => $afterPayment,
                'guest_fallback' => $useGuestFallbackAfterPayment,
                'response_code' => $responseCode,
                'top_level_keys' => array_values(array_map('strval', array_keys($decodedResponse))),
                'data_keys' => array_values(array_map('strval', array_keys($decodedResponseData))),
                'token_present' => function_exists('krepling_extract_authenticated_session_token_from_service')
                    ? (krepling_extract_authenticated_session_token_from_service($decodedResponse) !== '')
                    : false,
                'shopper_token_present' => function_exists('krepling_extract_authenticated_shopper_token_from_service')
                    ? (krepling_extract_authenticated_shopper_token_from_service($decodedResponse) !== '')
                    : false,
                'temporary_secret_present' => function_exists('krepling_extract_authenticated_user_secret_from_service')
                    ? (trim((string) krepling_extract_authenticated_user_secret_from_service($decodedResponse)) !== '')
                    : false,
                'user_detail_present' => !empty($decodedResponseData['user_detail']) || !empty($decodedResponse['user_detail']),
                'user_checkout_vm_present' => !empty($decodedResponseData['userCheckoutVM']) || !empty($decodedResponse['userCheckoutVM']),
            ];
            $createdCustomerId = sanitize_text_field((string) (
                $decodedResponseData['customerId'] ??
                $decodedResponse['customerId'] ??
                $decodedResponseData['profile']['customerId'] ??
                $decodedResponse['profile']['customerId'] ??
                ''
            ));
        }

        $apiSucceeded = (
            is_array($decodedResponse) &&
            $responseCode >= 200 &&
            $responseCode < 300 &&
            (
                $decodedStatus === null ||
                in_array($decodedStatus, [1, 200, 201], true) ||
                !empty($decodedResponseData['success']) ||
                !empty($decodedResponse['success'])
            )
        );

        if (!$apiSucceeded) {
            krepling_new_legacy_checkout_signup_debug_log('newLegacySignup create_user_failed', [
                'context' => $context,
                'after_payment' => $afterPayment,
                'guest_fallback' => $useGuestFallbackAfterPayment,
                'response_code' => $responseCode,
                'decoded_status' => $decodedStatus,
                'message' => $decodedMessage,
            ]);
            return new WP_Error(
                'krepling_new_legacy_signup_create_failed',
                $decodedMessage !== '' ? $decodedMessage : 'Unable to create your Krepling account right now.'
            );
        }

        if (function_exists('krepling_wc_session_set')) {
            krepling_wc_session_set($sessionKey, [
                'fingerprint' => $fingerprint,
                'email' => (string) ($contact['email'] ?? ''),
                'identifier_type' => (string) ($identifierState['identifier_type'] ?? ''),
                'normalized_identifier' => (string) ($identifierState['normalized_identifier'] ?? ''),
                'created_at' => time(),
            ]);
        }

        krepling_new_legacy_checkout_signup_debug_log('newLegacySignup create_user_succeeded', [
            'context' => $context,
            'after_payment' => $afterPayment,
            'guest_fallback' => $useGuestFallbackAfterPayment,
            'response_code' => $responseCode,
            'decoded_status' => $decodedStatus,
            'message' => $decodedMessage,
        ]);

        if ($responseShape !== []) {
            // TODO: remove create-user response-shape debug logging after post-payment auth/create-user contract is verified.
            krepling_new_legacy_checkout_signup_debug_log('newLegacySignup create_user_response_shape', $responseShape);
        }

        if (function_exists('krepling_new_legacy_checkout_maybe_authenticate_created_signup_user')) {
            $authenticationResult = krepling_new_legacy_checkout_maybe_authenticate_created_signup_user(
                is_array($decodedResponse) ? $decodedResponse : [],
                $signupEmail,
                $context
            );
        }

        if (
            is_array($authenticationResult) &&
            ($authenticationResult['status'] ?? '') === 'created_session' &&
            function_exists('krepling_wc_session_set')
        ) {
            $authenticatedSession = is_array($authenticationResult['auth_context'] ?? null)
                ? $authenticationResult['auth_context']
                : [];

            if (
                empty($authenticatedSession) &&
                function_exists('krepling_new_legacy_checkout_authenticated_session_context')
            ) {
                $authenticatedSession = krepling_new_legacy_checkout_authenticated_session_context();
            }

            if (!empty($authenticatedSession['token']) && !empty($authenticatedSession['login_email'])) {
                krepling_wc_session_set($sessionKey, [
                    'fingerprint' => $fingerprint,
                    'email' => (string) ($contact['email'] ?? ''),
                    'identifier_type' => (string) ($identifierState['identifier_type'] ?? ''),
                    'normalized_identifier' => (string) ($identifierState['normalized_identifier'] ?? ''),
                    'created_at' => time(),
                    'login_email' => (string) $authenticatedSession['login_email'],
                    'session_token' => (string) $authenticatedSession['token'],
                ]);
            }
        }

        return [
            'status' => 'created',
            'message' => $decodedMessage !== '' ? $decodedMessage : 'Krepling account created.',
            'authentication' => is_array($authenticationResult) ? $authenticationResult : null,
            'session_token' => function_exists('krepling_extract_authenticated_session_token_from_service')
                ? trim((string) krepling_extract_authenticated_session_token_from_service(is_array($decodedResponse) ? $decodedResponse : []))
                : '',
            'login_email' => $signupEmail,
            'customer_id' => $createdCustomerId,
        ];
    }
}

