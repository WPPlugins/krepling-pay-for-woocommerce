<?php

defined('ABSPATH') || exit;

if (!function_exists('krepling_new_legacy_checkout_address_payload_is_complete')) {
    function krepling_new_legacy_checkout_address_payload_is_complete(array $address)
    {
        return (
            !empty($address['streetAddress1']) &&
            !empty($address['city']) &&
            !empty($address['state']) &&
            !empty($address['country']) &&
            !empty($address['zipCode'])
        );
    }
}

if (!function_exists('krepling_new_legacy_checkout_order_address_payload_for_account')) {
    function krepling_new_legacy_checkout_order_address_payload_for_account($order, $type = 'shipping')
    {
        $type = strtolower((string) $type) === 'billing' ? 'billing' : 'shipping';
        $isBilling = $type === 'billing';
        $country = '';
        $stateCode = '';
        $state = '';

        if (!($order instanceof WC_Order) || !function_exists('krepling_normalize_address_payload')) {
            return array();
        }

        $country = strtoupper(trim((string) (
            $isBilling
                ? $order->get_billing_country()
                : $order->get_shipping_country()
        )));
        $stateCode = trim((string) (
            $isBilling
                ? $order->get_billing_state()
                : $order->get_shipping_state()
        ));
        $state = function_exists('krepling_new_legacy_checkout_state_name')
            ? krepling_new_legacy_checkout_state_name($country, $stateCode)
            : $stateCode;

        return krepling_normalize_address_payload(
            $isBilling ? $order->get_billing_address_1() : $order->get_shipping_address_1(),
            $isBilling ? $order->get_billing_address_2() : $order->get_shipping_address_2(),
            $isBilling ? $order->get_billing_city() : $order->get_shipping_city(),
            $state,
            $country,
            $isBilling ? $order->get_billing_postcode() : $order->get_shipping_postcode()
        );
    }
}

if (!function_exists('krepling_new_legacy_checkout_build_account_address_payload')) {
    function krepling_new_legacy_checkout_build_account_address_payload($order = null)
    {
        $shippingAddress = array();
        $billingAddress = array();

        if (!($order instanceof WC_Order)) {
            return new WP_Error('krepling_new_legacy_address_missing_order', 'Unable to determine the address to save to the Krepling account.');
        }

        $shippingAddress = krepling_new_legacy_checkout_order_address_payload_for_account($order, 'shipping');
        $billingAddress = krepling_new_legacy_checkout_order_address_payload_for_account($order, 'billing');

        if (
            !krepling_new_legacy_checkout_address_payload_is_complete($shippingAddress) &&
            krepling_new_legacy_checkout_address_payload_is_complete($billingAddress)
        ) {
            $shippingAddress = $billingAddress;
        }

        if (
            !krepling_new_legacy_checkout_address_payload_is_complete($billingAddress) &&
            krepling_new_legacy_checkout_address_payload_is_complete($shippingAddress)
        ) {
            $billingAddress = function_exists('krepling_copy_billing_address_from_shipping')
                ? krepling_copy_billing_address_from_shipping($shippingAddress)
                : $shippingAddress;
        }

        if (!krepling_new_legacy_checkout_address_payload_is_complete($shippingAddress)) {
            return new WP_Error(
                'krepling_new_legacy_shipping_address_invalid',
                'Unable to determine the shipping address to save to the Krepling account.'
            );
        }

        if (!krepling_new_legacy_checkout_address_payload_is_complete($billingAddress)) {
            return new WP_Error(
                'krepling_new_legacy_billing_address_invalid',
                'Unable to determine the billing address to save to the Krepling account.'
            );
        }

        return array(
            'shipping' => $shippingAddress,
            'billing' => $billingAddress,
            'billing_matches_shipping' => $shippingAddress === $billingAddress,
        );
    }
}

if (!function_exists('krepling_new_legacy_checkout_saved_address_signature')) {
    function krepling_new_legacy_checkout_saved_address_signature(array $shippingAddress, array $billingAddress)
    {
        $normalize = static function ($value, $key = '') {
            $value = preg_replace('/\s+/', ' ', trim((string) $value));

            if ($key === 'country') {
                return strtoupper($value);
            }

            return strtolower($value);
        };

        $fields = array(
            $normalize($shippingAddress['streetAddress1'] ?? ''),
            $normalize($shippingAddress['streetAddress2'] ?? ''),
            $normalize($shippingAddress['city'] ?? ''),
            $normalize($shippingAddress['state'] ?? ''),
            $normalize($shippingAddress['country'] ?? '', 'country'),
            $normalize($shippingAddress['zipCode'] ?? ''),
            $normalize($billingAddress['streetAddress1'] ?? ''),
            $normalize($billingAddress['streetAddress2'] ?? ''),
            $normalize($billingAddress['city'] ?? ''),
            $normalize($billingAddress['state'] ?? ''),
            $normalize($billingAddress['country'] ?? '', 'country'),
            $normalize($billingAddress['zipCode'] ?? ''),
        );

        return implode('|', $fields);
    }
}

if (!function_exists('krepling_new_legacy_checkout_find_matching_saved_address')) {
    function krepling_new_legacy_checkout_find_matching_saved_address($userDetail, array $shippingAddress, array $billingAddress)
    {
        $targetSignature = krepling_new_legacy_checkout_saved_address_signature($shippingAddress, $billingAddress);

        if (
            !is_object($userDetail) ||
            !isset($userDetail->userVM) ||
            !is_object($userDetail->userVM) ||
            !isset($userDetail->userVM->checkoutAddress) ||
            !is_array($userDetail->userVM->checkoutAddress)
        ) {
            return null;
        }

        foreach ($userDetail->userVM->checkoutAddress as $address) {
            if (!is_object($address)) {
                continue;
            }

            $existingShipping = array(
                'streetAddress1' => (string) ($address->streetAddress1 ?? ''),
                'streetAddress2' => (string) ($address->streetAddress2 ?? ''),
                'city' => (string) ($address->city ?? ''),
                'state' => (string) ($address->state ?? ''),
                'country' => (string) ($address->country ?? ''),
                'zipCode' => (string) ($address->zipCode ?? ''),
            );
            $existingBilling = array(
                'streetAddress1' => (string) ($address->billingAddress1 ?? ''),
                'streetAddress2' => (string) ($address->billingAddress2 ?? ''),
                'city' => (string) ($address->billingCity ?? ''),
                'state' => (string) ($address->billingState ?? ''),
                'country' => (string) ($address->billingCountry ?? ''),
                'zipCode' => (string) ($address->billingZip ?? ''),
            );

            if (
                krepling_new_legacy_checkout_saved_address_signature($existingShipping, $existingBilling) ===
                $targetSignature
            ) {
                return $address;
            }
        }

        return null;
    }
}

if (!function_exists('krepling_new_legacy_checkout_update_signup_address_marker')) {
    function krepling_new_legacy_checkout_update_signup_address_marker(array $signupResult, array $markerUpdates = [])
    {
        if (!function_exists('krepling_wc_session_get') || !function_exists('krepling_wc_session_set')) {
            return;
        }

        $sessionKey = 'krepling_new_legacy_signup_created';
        $sessionMarker = krepling_wc_session_get($sessionKey, []);

        if (!is_array($sessionMarker)) {
            $sessionMarker = [];
        }

        $sessionMarker['login_email'] = sanitize_email((string) (
            $signupResult['login_email'] ??
            $sessionMarker['login_email'] ??
            ''
        ));

        foreach ($markerUpdates as $key => $value) {
            $sessionMarker[$key] = $value;
        }

        krepling_wc_session_set($sessionKey, $sessionMarker);

        if (function_exists('krepling_wc_session_commit')) {
            krepling_wc_session_commit();
        }
    }
}

if (!function_exists('krepling_new_legacy_checkout_current_session_checkout_addresses')) {
    function krepling_new_legacy_checkout_current_session_checkout_addresses()
    {
        $userDetail = function_exists('krepling_wc_session_user_detail')
            ? krepling_wc_session_user_detail()
            : null;

        if (
            !is_object($userDetail) ||
            !isset($userDetail->userVM) ||
            !is_object($userDetail->userVM) ||
            !isset($userDetail->userVM->checkoutAddress) ||
            !is_array($userDetail->userVM->checkoutAddress)
        ) {
            return array();
        }

        return function_exists('krepling_normalize_authenticated_checkout_address_entry')
            ? array_values(array_filter(array_map('krepling_normalize_authenticated_checkout_address_entry', $userDetail->userVM->checkoutAddress)))
            : array();
    }
}

if (!function_exists('krepling_new_legacy_checkout_extract_address_id_from_payload')) {
    function krepling_new_legacy_checkout_extract_address_id_from_payload($payload)
    {
        if (is_object($payload)) {
            $payload = json_decode(wp_json_encode($payload), true);
        }

        if (!is_array($payload) || empty($payload)) {
            return 0;
        }

        foreach (['addressId', 'AddressId', 'id', 'Id'] as $key) {
            if (isset($payload[$key]) && absint($payload[$key]) > 0) {
                return absint($payload[$key]);
            }
        }

        foreach ($payload as $value) {
            $nestedAddressId = krepling_new_legacy_checkout_extract_address_id_from_payload($value);
            if ($nestedAddressId > 0) {
                return $nestedAddressId;
            }
        }

        return 0;
    }
}

if (!function_exists('krepling_new_legacy_checkout_merge_attached_address_into_session_user_detail')) {
    function krepling_new_legacy_checkout_merge_attached_address_into_session_user_detail(array $attachedAddressResponse, array $context = [])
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

        $shippingAddress = is_array($context['shipping'] ?? null) ? $context['shipping'] : [];
        $billingAddress = is_array($context['billing'] ?? null) ? $context['billing'] : [];
        $addressId = function_exists('krepling_new_legacy_checkout_extract_address_id_from_payload')
            ? krepling_new_legacy_checkout_extract_address_id_from_payload($attachedAddressResponse)
            : 0;

        if ($addressId <= 0) {
            return false;
        }

        if (
            function_exists('krepling_new_legacy_checkout_find_matching_saved_address') &&
            krepling_new_legacy_checkout_find_matching_saved_address($userDetail, $shippingAddress, $billingAddress)
        ) {
            return true;
        }

        $addressEntry = array_filter([
            'id' => $addressId,
            'streetAddress1' => sanitize_text_field((string) ($shippingAddress['streetAddress1'] ?? '')),
            'streetAddress2' => sanitize_text_field((string) ($shippingAddress['streetAddress2'] ?? '')),
            'city' => sanitize_text_field((string) ($shippingAddress['city'] ?? '')),
            'state' => sanitize_text_field((string) ($shippingAddress['state'] ?? '')),
            'country' => sanitize_text_field((string) ($shippingAddress['country'] ?? '')),
            'zipCode' => sanitize_text_field((string) ($shippingAddress['zipCode'] ?? '')),
            'billingAddress' => !empty($context['billing_matches_shipping']),
            'billingAddress1' => sanitize_text_field((string) ($billingAddress['streetAddress1'] ?? '')),
            'billingAddress2' => sanitize_text_field((string) ($billingAddress['streetAddress2'] ?? '')),
            'billingCity' => sanitize_text_field((string) ($billingAddress['city'] ?? '')),
            'billingState' => sanitize_text_field((string) ($billingAddress['state'] ?? '')),
            'billingCountry' => sanitize_text_field((string) ($billingAddress['country'] ?? '')),
            'billingZip' => sanitize_text_field((string) ($billingAddress['zipCode'] ?? '')),
            'isDefault' => !empty($context['is_default']),
            'isDeleted' => false,
            'isNewAddress' => true,
        ], static function ($value) {
            return $value !== null && $value !== '';
        });

        $normalized = function_exists('krepling_normalize_authenticated_user_detail_payload')
            ? krepling_normalize_authenticated_user_detail_payload($userDetail, [
                ['user_detail' => ['userVM' => ['checkoutAddress' => [$addressEntry]]]],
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

if (!function_exists('krepling_new_legacy_checkout_clear_pending_address_marker')) {
    function krepling_new_legacy_checkout_clear_pending_address_marker(array $signupResult)
    {
        if (!function_exists('krepling_wc_session_get') || !function_exists('krepling_wc_session_set')) {
            return;
        }

        $sessionKey = 'krepling_new_legacy_signup_created';
        $sessionMarker = krepling_wc_session_get($sessionKey, []);

        if (!is_array($sessionMarker)) {
            return;
        }

        unset($sessionMarker['pending_address_payload']);
        $sessionMarker['login_email'] = sanitize_email((string) (
            $signupResult['login_email'] ??
            $sessionMarker['login_email'] ??
            ''
        ));
        krepling_wc_session_set($sessionKey, $sessionMarker);

        if (function_exists('krepling_wc_session_commit')) {
            krepling_wc_session_commit();
        }
    }
}

if (!function_exists('krepling_new_legacy_checkout_effective_address_user_id')) {
    function krepling_new_legacy_checkout_effective_address_user_id(array $auth = [])
    {
        // TODO(address-userid-zero-workaround): backend regression tests currently exercise
        // /checkout/address/* with UserToken + UserId=0. Revert this helper once backend either
        // returns a stable numeric userId for post-payment created shoppers or explicitly requires it.
        $effectiveUserId = absint($auth['user_id'] ?? 0);

        return $effectiveUserId > 0 ? $effectiveUserId : 0;
    }
}

if (!function_exists('krepling_new_legacy_checkout_maybe_attach_pending_address_for_authenticated_session')) {
    function krepling_new_legacy_checkout_maybe_attach_pending_address_for_authenticated_session($context = 'legacy_authenticated_checkout_markup')
    {
        $requestContext = sanitize_key((string) $context);
        $auth = function_exists('krepling_new_legacy_checkout_authenticated_session_context')
            ? krepling_new_legacy_checkout_authenticated_session_context()
            : [];
        $sessionMarker = function_exists('krepling_wc_session_get')
            ? krepling_wc_session_get('krepling_new_legacy_signup_created', [])
            : [];
        $pendingAddressPayload = [];
        $payload = [];
        $response = null;
        $responseCode = 0;
        $responseBody = '';
        $decodedResponse = null;
        $upstream = [];
        $serviceStatus = null;
        $message = '';
        $sessionAddresses = [];
        $billingMatchesShipping = false;
        $hasExistingAddresses = false;
        $effectiveUserId = 0;

        if (
            empty($auth) ||
            empty($auth['token']) ||
            empty($auth['login_email']) ||
            !is_array($sessionMarker)
        ) {
            if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
                krepling_new_legacy_checkout_signup_debug_log('newLegacySignup attach_pending_address_skipped', [
                    'context' => $requestContext,
                    'reason' => 'missing_authenticated_session',
                    'token_present' => !empty($auth['token']),
                    'login_email' => (string) ($auth['login_email'] ?? ''),
                    'user_id' => (int) ($auth['user_id'] ?? 0),
                    'session_marker_present' => is_array($sessionMarker),
                ]);
            }
            return [
                'status' => 'skipped',
                'reason' => 'missing_authenticated_session',
            ];
        }

        if (
            empty($sessionMarker['login_email']) ||
            strcasecmp(
                sanitize_email((string) $sessionMarker['login_email']),
                sanitize_email((string) $auth['login_email'])
            ) !== 0
        ) {
            if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
                krepling_new_legacy_checkout_signup_debug_log('newLegacySignup attach_pending_address_skipped', [
                    'context' => $requestContext,
                    'reason' => 'marker_email_mismatch',
                    'marker_login_email' => sanitize_email((string) ($sessionMarker['login_email'] ?? '')),
                    'auth_login_email' => sanitize_email((string) ($auth['login_email'] ?? '')),
                ]);
            }
            return [
                'status' => 'skipped',
                'reason' => 'marker_email_mismatch',
            ];
        }

        $pendingAddressPayload = isset($sessionMarker['pending_address_payload']) && is_array($sessionMarker['pending_address_payload'])
            ? $sessionMarker['pending_address_payload']
            : [];

        if (empty($pendingAddressPayload)) {
            if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
                krepling_new_legacy_checkout_signup_debug_log('newLegacySignup attach_pending_address_skipped', [
                    'context' => $requestContext,
                    'reason' => 'missing_pending_address_payload',
                    'session_marker_keys' => array_values(array_map('strval', array_keys($sessionMarker))),
                ]);
            }
            return [
                'status' => 'skipped',
                'reason' => 'missing_pending_address_payload',
            ];
        }

        $shippingAddress = [
            'streetAddress1' => (string) ($pendingAddressPayload['streetAddress1'] ?? ''),
            'streetAddress2' => (string) ($pendingAddressPayload['streetAddress2'] ?? ''),
            'city' => (string) ($pendingAddressPayload['City'] ?? ''),
            'state' => (string) ($pendingAddressPayload['State'] ?? ''),
            'country' => (string) ($pendingAddressPayload['Country'] ?? ''),
            'zipCode' => (string) ($pendingAddressPayload['ZipCode'] ?? ''),
        ];
        $billingAddress = [
            'streetAddress1' => (string) ($pendingAddressPayload['BillingAddress1'] ?? ''),
            'streetAddress2' => (string) ($pendingAddressPayload['BillingAddress2'] ?? ''),
            'city' => (string) ($pendingAddressPayload['BillingCity'] ?? ''),
            'state' => (string) ($pendingAddressPayload['BillingState'] ?? ''),
            'country' => (string) ($pendingAddressPayload['BillingCountry'] ?? ''),
            'zipCode' => (string) ($pendingAddressPayload['BillingZipCode'] ?? ''),
        ];
        $billingMatchesShipping = !empty($pendingAddressPayload['BillingAddress']);
        $hasExistingAddresses = (
            !empty($auth['user_detail']) &&
            is_object($auth['user_detail']) &&
            isset($auth['user_detail']->userVM) &&
            is_object($auth['user_detail']->userVM) &&
            isset($auth['user_detail']->userVM->checkoutAddress) &&
            is_array($auth['user_detail']->userVM->checkoutAddress) &&
            !empty($auth['user_detail']->userVM->checkoutAddress)
        );

        if (
            !empty($auth['user_detail']) &&
            function_exists('krepling_new_legacy_checkout_find_matching_saved_address') &&
            krepling_new_legacy_checkout_find_matching_saved_address($auth['user_detail'], $shippingAddress, $billingAddress)
        ) {
            krepling_new_legacy_checkout_clear_pending_address_marker([
                'login_email' => (string) $auth['login_email'],
            ]);

            if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
                krepling_new_legacy_checkout_signup_debug_log('newLegacySignup attach_pending_address_skipped', [
                    'context' => $requestContext,
                    'reason' => 'address_already_saved',
                ]);
            }

            return [
                'status' => 'already_saved',
            ];
        }

        $payload = $pendingAddressPayload;
        $payload['UserToken'] = (string) $auth['token'];
        $effectiveUserId = function_exists('krepling_new_legacy_checkout_effective_address_user_id')
            ? krepling_new_legacy_checkout_effective_address_user_id($auth)
            : absint($auth['user_id'] ?? 0);
        $payload['UserId'] = $effectiveUserId;

        if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
            krepling_new_legacy_checkout_signup_debug_log('newLegacySignup attach_pending_address_request', [
                'context' => $requestContext,
                'user_id' => $effectiveUserId,
                'using_zero_user_id_workaround' => $effectiveUserId === 0,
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
            '/checkout/address/add',
            $payload,
            true
        );

        if (is_wp_error($response)) {
            if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
                krepling_new_legacy_checkout_signup_debug_log('newLegacySignup attach_pending_address_failed', [
                    'context' => $requestContext,
                    'code' => $response->get_error_code(),
                    'message' => $response->get_error_message(),
                ]);
            }

            return [
                'status' => 'failed',
                'message' => $response->get_error_message(),
            ];
        }

        $responseCode = (int) wp_remote_retrieve_response_code($response);
        $responseBody = (string) wp_remote_retrieve_body($response);
        $decodedResponse = json_decode($responseBody, true);
        $upstream = is_array($decodedResponse) && function_exists('krepling_service_extract_upstream_data')
            ? krepling_service_extract_upstream_data($decodedResponse)
            : (is_array($decodedResponse) ? $decodedResponse : []);
        $serviceStatus = isset($upstream['status']) ? (int) $upstream['status'] : null;
        $message = !empty($upstream['message'])
            ? (string) $upstream['message']
            : (!empty($decodedResponse['message']) ? (string) $decodedResponse['message'] : '');

        if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
            krepling_new_legacy_checkout_signup_debug_log('newLegacySignup attach_pending_address_response', [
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
                'response_body_raw' => is_string($responseBody) ? $responseBody : '',
                'decoded_response_raw' => is_array($decodedResponse) ? $decodedResponse : null,
            ]);
        }

        if (
            !(
                $responseCode >= 200 &&
                $responseCode < 300 &&
                (
                    $serviceStatus === null ||
                    in_array($serviceStatus, [1, 200, 201], true) ||
                    !empty($upstream['success']) ||
                    (is_array($decodedResponse) && !empty($decodedResponse['success']))
                )
            )
        ) {
            if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
                krepling_new_legacy_checkout_signup_debug_log('newLegacySignup attach_pending_address_failed', [
                    'context' => $requestContext,
                    'response_code' => $responseCode,
                    'service_status' => $serviceStatus,
                    'message' => $message,
                    'response_body_masked' => is_string($responseBody) && $responseBody !== ''
                        ? (function_exists('krepling_redact_log_body')
                            ? krepling_redact_log_body($responseBody)
                            : $responseBody)
                        : '',
                    'response_body_excerpt' => is_string($responseBody) && $responseBody !== ''
                        ? substr($responseBody, 0, 500)
                        : '',
                    'response_body_raw' => is_string($responseBody) ? $responseBody : '',
                    'decoded_response_raw' => is_array($decodedResponse) ? $decodedResponse : null,
                ]);
            }

            return [
                'status' => 'failed',
                'message' => $message !== '' ? $message : 'Unable to save the pending address to the Krepling account.',
            ];
        }

        if (function_exists('krepling_refresh_authenticated_user_detail_state')) {
            krepling_refresh_authenticated_user_detail_state($auth);
        }

        if (
            function_exists('krepling_new_legacy_checkout_merge_attached_address_into_session_user_detail') &&
            function_exists('krepling_wc_session_user_detail') &&
            function_exists('krepling_new_legacy_checkout_find_matching_saved_address')
        ) {
            $sessionUserDetail = krepling_wc_session_user_detail();
            $sessionHasAttachedAddress = (
                $sessionUserDetail &&
                krepling_new_legacy_checkout_find_matching_saved_address($sessionUserDetail, $shippingAddress, $billingAddress)
            );

            if (!$sessionHasAttachedAddress) {
                $mergedIntoSession = krepling_new_legacy_checkout_merge_attached_address_into_session_user_detail(
                    is_array($decodedResponse) ? $decodedResponse : [],
                    [
                        'shipping' => $shippingAddress,
                        'billing' => $billingAddress,
                        'billing_matches_shipping' => $billingMatchesShipping,
                        'is_default' => !$hasExistingAddresses,
                    ]
                );

                if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
                    krepling_new_legacy_checkout_signup_debug_log('newLegacySignup attach_pending_address_session_merge', [
                        'context' => $requestContext,
                        'session_had_address_before_merge' => $sessionHasAttachedAddress,
                        'merged_into_session' => $mergedIntoSession,
                    ]);
                }
            }
        }

        $sessionAddresses = function_exists('krepling_new_legacy_checkout_current_session_checkout_addresses')
            ? krepling_new_legacy_checkout_current_session_checkout_addresses()
            : [];

        krepling_new_legacy_checkout_update_signup_address_marker(
            ['login_email' => (string) $auth['login_email']],
            [
                'attached_addresses' => $sessionAddresses,
            ]
        );
        krepling_new_legacy_checkout_clear_pending_address_marker([
            'login_email' => (string) $auth['login_email'],
        ]);

        if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
            krepling_new_legacy_checkout_signup_debug_log('newLegacySignup attach_pending_address_succeeded', [
                'context' => $requestContext,
                'response_code' => $responseCode,
                'service_status' => $serviceStatus,
                'session_saved_addresses_count' => count($sessionAddresses),
                'response_body_masked' => is_string($responseBody) && $responseBody !== ''
                    ? (function_exists('krepling_redact_log_body')
                        ? krepling_redact_log_body($responseBody)
                        : $responseBody)
                    : '',
                'response_body_raw' => is_string($responseBody) ? $responseBody : '',
                'decoded_response_raw' => is_array($decodedResponse) ? $decodedResponse : null,
            ]);
        }

        return [
            'status' => 'saved',
            'message' => $message !== '' ? $message : 'Pending address saved to the Krepling account.',
        ];
    }
}

if (!function_exists('krepling_new_legacy_checkout_maybe_attach_address_to_created_user')) {
    function krepling_new_legacy_checkout_maybe_attach_address_to_created_user(array $signupResult, $order = null, array $context = [])
    {
        $signupStatus = sanitize_key((string) ($signupResult['status'] ?? ''));
        $requestContext = sanitize_key((string) ($context['source'] ?? ''));
        $authentication = is_array($signupResult['authentication'] ?? null)
            ? $signupResult['authentication']
            : [];
        $auth = [];
        $userIdValue = '';
        $addressPayload = [];
        $shippingAddress = [];
        $billingAddress = [];
        $billingMatchesShipping = false;
        $hasExistingAddresses = false;
        $payload = [];
        $response = null;
        $responseCode = 0;
        $responseBody = '';
        $decodedResponse = null;
        $upstream = [];
        $serviceStatus = null;
        $message = '';
        $sessionAddresses = [];
        $skip = static function ($reason, array $details = []) use ($requestContext) {
            if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
                // TODO: remove post-payment address attach skip logging after new-user saved-address linking is verified in staging.
                krepling_new_legacy_checkout_signup_debug_log('newLegacySignup attach_address_skipped', array_merge([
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

        if (!($order instanceof WC_Order)) {
            return $skip('missing_order');
        }

        $addressPayload = krepling_new_legacy_checkout_build_account_address_payload($order);
        if (is_wp_error($addressPayload)) {
            return [
                'status' => 'failed',
                'message' => $addressPayload->get_error_message(),
                'error_code' => $addressPayload->get_error_code(),
            ];
        }

        $shippingAddress = is_array($addressPayload['shipping'] ?? null)
            ? $addressPayload['shipping']
            : [];
        $billingAddress = is_array($addressPayload['billing'] ?? null)
            ? $addressPayload['billing']
            : [];
        $billingMatchesShipping = !empty($addressPayload['billing_matches_shipping']);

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

        $hasExistingAddresses = (
            !empty($auth['user_detail']) &&
            is_object($auth['user_detail']) &&
            isset($auth['user_detail']->userVM) &&
            is_object($auth['user_detail']->userVM) &&
            isset($auth['user_detail']->userVM->checkoutAddress) &&
            is_array($auth['user_detail']->userVM->checkoutAddress) &&
            !empty($auth['user_detail']->userVM->checkoutAddress)
        );

        if (
            !empty($auth['user_detail']) &&
            function_exists('krepling_new_legacy_checkout_find_matching_saved_address') &&
            krepling_new_legacy_checkout_find_matching_saved_address($auth['user_detail'], $shippingAddress, $billingAddress)
        ) {
            return $skip('address_already_saved');
        }

        $effectiveUserId = function_exists('krepling_new_legacy_checkout_effective_address_user_id')
            ? krepling_new_legacy_checkout_effective_address_user_id($auth)
            : absint($auth['user_id'] ?? 0);

        $payload = [
            'UserToken' => (string) ($auth['token'] ?? ''),
            'AddressId' => 0,
            'streetAddress1' => (string) ($shippingAddress['streetAddress1'] ?? ''),
            'streetAddress2' => (string) ($shippingAddress['streetAddress2'] ?? ''),
            'IsDefault' => !$hasExistingAddresses,
            'UserId' => $effectiveUserId,
            'City' => (string) ($shippingAddress['city'] ?? ''),
            'State' => (string) ($shippingAddress['state'] ?? ''),
            'Country' => (string) ($shippingAddress['country'] ?? ''),
            'ZipCode' => (string) ($shippingAddress['zipCode'] ?? ''),
            'IsDeleted' => false,
            'BillingAddress' => $billingMatchesShipping,
            'BillingAddress1' => (string) ($billingAddress['streetAddress1'] ?? ''),
            'BillingAddress2' => (string) ($billingAddress['streetAddress2'] ?? ''),
            'BillingZipCode' => (string) ($billingAddress['zipCode'] ?? ''),
            'BillingCountry' => (string) ($billingAddress['country'] ?? ''),
            'BillingCity' => (string) ($billingAddress['city'] ?? ''),
            'BillingState' => (string) ($billingAddress['state'] ?? ''),
        ];

        krepling_new_legacy_checkout_update_signup_address_marker(
            $signupResult,
            [
                'pending_address_payload' => array_merge(
                    $payload,
                    [
                        'UserToken' => '',
                        'UserId' => 0,
                    ]
                ),
            ]
        );

        if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
            // TODO: remove post-payment address attach debug logging after new-user saved-address linking is verified in staging.
            krepling_new_legacy_checkout_signup_debug_log('newLegacySignup attach_address_request', [
                'context' => $requestContext,
                'user_id_present' => $effectiveUserId > 0,
                'user_id' => $effectiveUserId,
                'using_zero_user_id_workaround' => $effectiveUserId === 0,
                'is_default' => !$hasExistingAddresses,
                'billing_matches_shipping' => $billingMatchesShipping,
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
            '/checkout/address/add',
            $payload,
            true
        );

        if (is_wp_error($response)) {
            if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
                // TODO: remove post-payment address attach debug logging after new-user saved-address linking is verified in staging.
                krepling_new_legacy_checkout_signup_debug_log('newLegacySignup attach_address_failed', [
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
        $message = !empty($upstream['message'])
            ? (string) $upstream['message']
            : (!empty($decodedResponse['message']) ? (string) $decodedResponse['message'] : '');

        if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
            // TODO: remove post-payment address attach response logging after new-user saved-address linking is verified in staging.
            krepling_new_legacy_checkout_signup_debug_log('newLegacySignup attach_address_response', [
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
            ]);
        }

        if (
            !(
                $responseCode >= 200 &&
                $responseCode < 300 &&
                (
                    $serviceStatus === null ||
                    in_array($serviceStatus, [1, 200, 201], true) ||
                    !empty($upstream['success']) ||
                    (is_array($decodedResponse) && !empty($decodedResponse['success']))
                )
            )
        ) {
            if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
                // TODO: remove post-payment address attach debug logging after new-user saved-address linking is verified in staging.
                krepling_new_legacy_checkout_signup_debug_log('newLegacySignup attach_address_failed', [
                    'context' => $requestContext,
                    'response_code' => $responseCode,
                    'service_status' => $serviceStatus,
                    'message' => $message,
                    'response_body_excerpt' => is_string($responseBody) && $responseBody !== ''
                        ? substr($responseBody, 0, 500)
                        : '',
                ]);
            }

            return [
                'status' => 'failed',
                'message' => $message !== '' ? $message : 'Unable to save the new address to the Krepling account.',
                'response_code' => $responseCode,
                'service_status' => $serviceStatus,
            ];
        }

        if (function_exists('krepling_refresh_authenticated_user_detail_state')) {
            krepling_refresh_authenticated_user_detail_state($auth);
        }

        if (
            function_exists('krepling_new_legacy_checkout_merge_attached_address_into_session_user_detail') &&
            function_exists('krepling_wc_session_user_detail') &&
            function_exists('krepling_new_legacy_checkout_find_matching_saved_address')
        ) {
            $sessionUserDetail = krepling_wc_session_user_detail();
            $sessionHasAttachedAddress = (
                $sessionUserDetail &&
                krepling_new_legacy_checkout_find_matching_saved_address($sessionUserDetail, $shippingAddress, $billingAddress)
            );

            if (!$sessionHasAttachedAddress) {
                $mergedIntoSession = krepling_new_legacy_checkout_merge_attached_address_into_session_user_detail(
                    is_array($decodedResponse) ? $decodedResponse : [],
                    [
                        'shipping' => $shippingAddress,
                        'billing' => $billingAddress,
                        'billing_matches_shipping' => $billingMatchesShipping,
                        'is_default' => !$hasExistingAddresses,
                    ]
                );

                if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
                    krepling_new_legacy_checkout_signup_debug_log('newLegacySignup attach_pending_address_session_merge', [
                        'context' => $requestContext,
                        'session_had_address_before_merge' => $sessionHasAttachedAddress,
                        'merged_into_session' => $mergedIntoSession,
                    ]);
                }
            }
        }

        $sessionAddresses = function_exists('krepling_new_legacy_checkout_current_session_checkout_addresses')
            ? krepling_new_legacy_checkout_current_session_checkout_addresses()
            : [];

        if (
            !empty($sessionAddresses) &&
            function_exists('krepling_wc_session_get') &&
            function_exists('krepling_wc_session_set')
        ) {
            krepling_new_legacy_checkout_update_signup_address_marker(
                $signupResult,
                [
                    'attached_addresses' => $sessionAddresses,
                ]
            );
        }

        krepling_new_legacy_checkout_clear_pending_address_marker($signupResult);

        if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
            // TODO: remove post-payment address attach debug logging after new-user saved-address linking is verified in staging.
            krepling_new_legacy_checkout_signup_debug_log('newLegacySignup attach_address_succeeded', [
                'context' => $requestContext,
                'response_code' => $responseCode,
                'service_status' => $serviceStatus,
                'message' => $message,
                'session_saved_addresses_count' => count($sessionAddresses),
            ]);
        }

        return [
            'status' => 'saved',
            'message' => $message !== '' ? $message : 'Address saved to the Krepling account.',
        ];
    }
}

