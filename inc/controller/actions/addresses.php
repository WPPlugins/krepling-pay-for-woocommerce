<?php
defined('ABSPATH') || exit;

if (!function_exists('krepling_zipcode_placeholder_for_country')) {
    function krepling_zipcode_placeholder_for_country($countryCode)
    {
        $countryCode = strtoupper(trim((string) $countryCode));

        $placeholders = [
            'AR' => 'C1000',
            'AU' => '2000',
            'BR' => '01000-000',
            'CA' => 'A1A 1A1',
            'CN' => '100000',
            'DE' => '10115',
            'ES' => '28001',
            'FR' => '75001',
            'GB' => 'SW1A 1AA',
            'IN' => '110001',
            'IT' => '00100',
            'JP' => '100-0001',
            'KR' => '04524',
            'MX' => '01000',
            'NG' => '100001',
            'NL' => '1234 AB',
            'RU' => '101000',
            'SA' => '11564',
            'TR' => '34000',
            'US' => '12345',
            'ZA' => '0001',
        ];

        return $placeholders[$countryCode] ?? '12345';
    }
}

if (!function_exists('krepling_local_country_postcode_placeholders')) {
    function krepling_local_country_postcode_placeholders()
    {
        $countriesObj = new WC_Countries();
        $countries = (array) $countriesObj->get_countries();
        $placeholders = [];

        foreach ($countries as $countryCode => $countryName) {
            $countryCode = strtoupper(sanitize_text_field((string) $countryCode));

            if ($countryCode === '') {
                continue;
            }

            $placeholders[] = [
                'countryName' => sanitize_text_field((string) $countryName),
                'shortName' => $countryCode,
                'zipCodePlaceHolder' => krepling_zipcode_placeholder_for_country($countryCode),
            ];
        }

        return [
            'tblCountries' => $placeholders,
        ];
    }
}

function krepling_dispatch_addresses_action($requestAction)
{
    $actionResponse = null;
    $resolveAddressUserToken = static function ($auth) {
        $tokenInfoSource = trim((string) krepling_wc_session_get('token_info_source', ''));
        $tokenInfo = trim((string) ($auth['token'] ?? ''));
        $shopperToken = trim((string) ($auth['shopper_token'] ?? ''));

        $result = [
            'token' => '',
            'source' => 'missing_token',
            'resolution_reason' => '',
        ];

        if ($tokenInfo !== '' && $tokenInfoSource === 'account_login_exchange') {
            $result['token'] = $tokenInfo;
            $result['source'] = 'account_login_exchange';
            return $result;
        }

        if ($tokenInfo !== '' && $tokenInfoSource !== 'otp_data_token') {
            $result['token'] = $tokenInfo;
            $result['source'] = $tokenInfoSource !== '' ? $tokenInfoSource : 'token_info';
            return $result;
        }

        if ($tokenInfoSource === 'otp_data_token' && $tokenInfo !== '') {
            $result['token'] = $tokenInfo;
            $result['source'] = 'otp_data_token_forced';
            $result['resolution_reason'] = 'using_otp_data_token_for_address_crud_test';
            return $result;
        }

        if ($shopperToken !== '') {
            $result['source'] = 'shopper_token_blocked';
            $result['resolution_reason'] = 'shopper_token_not_used_for_address_crud';
            return $result;
        }

        $result['resolution_reason'] = 'missing_address_user_token';
        return $result;
    };
    $addressTokenFailureResponse = static function ($context, array $resolvedToken, array $requestPayload = [], array $auth = []) {
        if (!empty($resolvedToken['token'])) {
            return null;
        }

        if (function_exists('krepling_debug_log')) {
            // TODO: remove temporary address token resolution debug logging after services migration is verified.
            krepling_debug_log($context . '.skipped', [
                'reason' => (string) ($resolvedToken['resolution_reason'] ?? 'missing_address_user_token'),
                'resolved_token_source' => (string) ($resolvedToken['source'] ?? 'missing_token'),
                'token_info_source' => trim((string) krepling_wc_session_get('token_info_source', '')),
                'candidate_tokens' => [
                    'auth_token' => (string) ($auth['token'] ?? ''),
                    'session_token_info' => trim((string) krepling_wc_session_get('token_info', '')),
                    'session_otp_token' => function_exists('krepling_wc_session_otp_token')
                        ? (string) krepling_wc_session_otp_token()
                        : '',
                    'session_shopper_token' => function_exists('krepling_wc_session_shopper_token')
                        ? (string) krepling_wc_session_shopper_token()
                        : '',
                ],
                'request_payload' => $requestPayload,
            ]);
        }

        return krepling_json_response([
            'status' => 401,
            'message' => 'Address session token is unavailable. Please sign in again.',
        ]);
    };
    $syncAuthenticatedAddressSession = static function ($context, array $auth, $addressUserId, array $extra = []) {
        $addressSessionRefreshOk = null;
        $addressMarkerCount = null;
        $postRefreshAddresses = [];

        if (
            function_exists('krepling_refresh_authenticated_user_detail_state') &&
            !empty($auth['token']) &&
            !empty($auth['login_email'])
        ) {
            // TODO: remove temporary post-address-mutation session refresh once address CRUD state stays in sync naturally.
            $addressSessionRefreshOk = krepling_refresh_authenticated_user_detail_state([
                'token' => (string) $auth['token'],
                'login_email' => (string) $auth['login_email'],
                'user_detail' => $auth['user_detail'],
                'user_id' => $addressUserId,
                'shopper_token' => isset($auth['shopper_token']) ? (string) $auth['shopper_token'] : '',
            ]);
        }

        if (
            function_exists('krepling_new_legacy_checkout_current_session_checkout_addresses') &&
            function_exists('krepling_new_legacy_checkout_update_signup_address_marker')
        ) {
            $sessionAddresses = krepling_new_legacy_checkout_current_session_checkout_addresses();
            $addressMarkerCount = is_array($sessionAddresses) ? count($sessionAddresses) : 0;

            krepling_new_legacy_checkout_update_signup_address_marker(
                [
                    'login_email' => (string) ($auth['login_email'] ?? ''),
                ],
                [
                    'attached_addresses' => $sessionAddresses,
                ]
            );
        }

        if (function_exists('krepling_wc_session_commit')) {
            krepling_wc_session_commit();
        }

        $sessionUserDetail = function_exists('krepling_wc_session_user_detail')
            ? krepling_wc_session_user_detail()
            : null;

        if (
            is_object($sessionUserDetail) &&
            isset($sessionUserDetail->userVM) &&
            is_object($sessionUserDetail->userVM) &&
            isset($sessionUserDetail->userVM->checkoutAddress) &&
            is_array($sessionUserDetail->userVM->checkoutAddress)
        ) {
            foreach ($sessionUserDetail->userVM->checkoutAddress as $sessionAddress) {
                if (!is_object($sessionAddress)) {
                    continue;
                }

                $postRefreshAddresses[] = [
                    'id' => isset($sessionAddress->id) ? (string) $sessionAddress->id : '',
                    'line1' => isset($sessionAddress->streetAddress1) ? (string) $sessionAddress->streetAddress1 : '',
                    'city' => isset($sessionAddress->city) ? (string) $sessionAddress->city : '',
                    'state' => isset($sessionAddress->state) ? (string) $sessionAddress->state : '',
                    'zip' => isset($sessionAddress->zipCode) ? (string) $sessionAddress->zipCode : '',
                    'isDefault' => !empty($sessionAddress->isDefault) || !empty($sessionAddress->IsDefault),
                ];
            }
        }

        if (function_exists('krepling_debug_log')) {
            // TODO: remove temporary address mutation session-sync debug logging after refreshed address list behavior is verified.
            krepling_debug_log($context . '.session_sync', array_merge([
                'refresh_ok' => $addressSessionRefreshOk,
                'post_refresh_address_count' => count($postRefreshAddresses),
                'post_refresh_addresses' => $postRefreshAddresses,
                'marker_address_count' => $addressMarkerCount,
            ], $extra));
        }

        return [
            'refresh_ok' => $addressSessionRefreshOk,
            'post_refresh_address_count' => count($postRefreshAddresses),
            'post_refresh_addresses' => $postRefreshAddresses,
            'marker_address_count' => $addressMarkerCount,
        ];
    };
    $forceAuthenticatedDefaultAddress = static function ($addressId, array $addressSnapshot = [], array $extra = []) {
        $addressId = absint($addressId);

        if ($addressId <= 0 || !function_exists('krepling_wc_session_user_detail')) {
            return false;
        }

        $sessionUserDetail = krepling_wc_session_user_detail();

        if (
            !is_object($sessionUserDetail) ||
            !isset($sessionUserDetail->userVM) ||
            !is_object($sessionUserDetail->userVM) ||
            !isset($sessionUserDetail->userVM->checkoutAddress) ||
            !is_array($sessionUserDetail->userVM->checkoutAddress)
        ) {
            return false;
        }

        $updated = false;
        $updatedAddresses = [];

        foreach ($sessionUserDetail->userVM->checkoutAddress as $sessionAddress) {
            if (!is_object($sessionAddress)) {
                $updatedAddresses[] = $sessionAddress;
                continue;
            }

            $sessionAddressId = isset($sessionAddress->id) ? absint($sessionAddress->id) : 0;
            $isTargetAddress = $sessionAddressId > 0 && $sessionAddressId === $addressId;

            if ($sessionAddressId > 0) {
                $sessionAddress->isDefault = $isTargetAddress;
                $sessionAddress->IsDefault = $isTargetAddress;
            }

            if ($isTargetAddress) {
                if (!empty($addressSnapshot['label'])) {
                    $sessionAddress->label = sanitize_text_field((string) $addressSnapshot['label']);
                }

                if (!empty($addressSnapshot['eta'])) {
                    $sessionAddress->eta = sanitize_text_field((string) $addressSnapshot['eta']);
                }

                if (!empty($addressSnapshot['line1'])) {
                    $sessionAddress->streetAddress1 = sanitize_text_field((string) $addressSnapshot['line1']);
                }

                if (!empty($addressSnapshot['city'])) {
                    $sessionAddress->city = sanitize_text_field((string) $addressSnapshot['city']);
                }

                if (!empty($addressSnapshot['state'])) {
                    $sessionAddress->state = sanitize_text_field((string) $addressSnapshot['state']);
                }

                if (!empty($addressSnapshot['country'])) {
                    $sessionAddress->country = sanitize_text_field((string) $addressSnapshot['country']);
                }

                if (!empty($addressSnapshot['postalCode'])) {
                    $sessionAddress->zipCode = sanitize_text_field((string) $addressSnapshot['postalCode']);
                }
            }

            $updatedAddresses[] = $sessionAddress;
            $updated = true;
        }

        if (!$updated) {
            return false;
        }

        $sessionUserDetail->userVM->checkoutAddress = $updatedAddresses;

        if (function_exists('krepling_store_user_detail_state')) {
            krepling_store_user_detail_state($sessionUserDetail);
        }

        if (
            function_exists('krepling_new_legacy_checkout_current_session_checkout_addresses') &&
            function_exists('krepling_new_legacy_checkout_update_signup_address_marker')
        ) {
            $sessionAddresses = krepling_new_legacy_checkout_current_session_checkout_addresses();

            krepling_new_legacy_checkout_update_signup_address_marker(
                [
                    'login_email' => isset($extra['login_email']) ? (string) $extra['login_email'] : '',
                ],
                [
                    'attached_addresses' => $sessionAddresses,
                ]
            );
        }

        if (function_exists('krepling_wc_session_commit')) {
            krepling_wc_session_commit();
        }

        if (function_exists('krepling_debug_log')) {
            // TODO: remove temporary default-address local override logging after reload consistency is verified.
            krepling_debug_log('address_set_default.local_override', [
                'default_address_id' => $addressId,
                'login_email' => isset($extra['login_email']) ? (string) $extra['login_email'] : '',
                'snapshot' => $addressSnapshot,
            ]);
        }

        return true;
    };

    switch ($requestAction) {

    case 'addAddress':
        $auth = krepling_require_checkout_authentication([
            'allow_missing_user_id' => true,
            'context' => 'address_add',
        ]);
        $addressUserId = !empty($auth['user_id']) ? absint($auth['user_id']) : 0;
        $addressUserToken = $resolveAddressUserToken($auth);

        if (krepling_request_bool('isDefaultStatus')) {
            $shippingAddress = krepling_validate_address_payload(
                krepling_wc_customer_address_payload('shipping'),
                'shipping'
            );
            $billingAddressData = krepling_validate_address_payload(
                krepling_wc_customer_address_payload('billing'),
                'billing'
            );

            $addressStreet = [
                'UserToken'       => $addressUserToken['token'],
                'AddressId'       => 0,
                'streetAddress1'  => $shippingAddress['streetAddress1'],
                'streetAddress2'  => $shippingAddress['streetAddress2'],
                'IsDefault'       => true,
                'UserId'          => $addressUserId,
                'City'            => $shippingAddress['city'],
                'State'           => $shippingAddress['state'],
                'Country'         => $shippingAddress['country'],
                'ZipCode'         => $shippingAddress['zipCode'],
                'IsDeleted'       => false,
                'BillingAddress'  => false,
                'BillingAddress1' => $billingAddressData['streetAddress1'],
                'BillingAddress2' => $billingAddressData['streetAddress2'],
                'BillingZipCode'  => $billingAddressData['zipCode'],
                'BillingCountry'  => $billingAddressData['country'],
                'BillingCity'     => $billingAddressData['city'],
                'BillingState'    => $billingAddressData['state'],
            ];
        } else {
            $shippingAddress = krepling_validate_address_payload(
                krepling_normalize_address_payload(
                    krepling_request_string('StreetAddress1'),
                    krepling_request_string('StreetAddress2'),
                    krepling_request_string('newCity'),
                    krepling_request_string('newState'),
                    krepling_request_string('newCountry'),
                    krepling_request_string('newZip')
                ),
                'shipping'
            );

            $billingAddressData = krepling_request_bool('is_sameBillingShipping')
                ? krepling_copy_billing_address_from_shipping($shippingAddress)
                : krepling_validate_address_payload(
                    krepling_normalize_address_payload(
                        krepling_request_string('billingAddress'),
                        krepling_request_string('billingAddress1'),
                        krepling_request_string('billingCity'),
                        krepling_request_string('billingState'),
                        krepling_request_string('billingCountry'),
                        krepling_request_string('billingZip')
                    ),
                    'billing'
                );

            $addressStreet = [
                'UserToken'       => $addressUserToken['token'],
                'AddressId'       => 0,
                'streetAddress1'  => $shippingAddress['streetAddress1'],
                'streetAddress2'  => $shippingAddress['streetAddress2'],
                'IsDefault'       => false,
                'UserId'          => $addressUserId,
                'City'            => $shippingAddress['city'],
                'State'           => $shippingAddress['state'],
                'Country'         => $shippingAddress['country'],
                'ZipCode'         => $shippingAddress['zipCode'],
                'IsDeleted'       => false,
                'BillingAddress'  => krepling_request_bool('is_sameBillingShipping'),
                'BillingAddress1' => $billingAddressData['streetAddress1'],
                'BillingAddress2' => $billingAddressData['streetAddress2'],
                'BillingZipCode'  => $billingAddressData['zipCode'],
                'BillingCountry'  => $billingAddressData['country'],
                'BillingCity'     => $billingAddressData['city'],
                'BillingState'    => $billingAddressData['state'],
            ];
        }

        $tokenFailureResponse = $addressTokenFailureResponse('address_add', $addressUserToken, $addressStreet, $auth);
        if ($tokenFailureResponse !== null) {
            $actionResponse = $tokenFailureResponse;
            break;
        }

        $addressAddPath = '/checkout/address/add';

        $serviceBody = krepling_service_private_response($addressAddPath, $addressStreet);
        $upstream = krepling_service_extract_upstream_data($serviceBody);

        if (function_exists('krepling_debug_log')) {
            // TODO: remove temporary address add debug logging after services migration is verified.
            krepling_debug_log('address_add.request', [
                'backend_path' => $addressAddPath,
                'user_id' => $addressUserId,
                'login_email' => (string) ($auth['login_email'] ?? ''),
                'token_length' => strlen((string) ($auth['token'] ?? '')),
                'otp_token_length' => function_exists('krepling_wc_session_otp_token')
                    ? strlen((string) krepling_wc_session_otp_token())
                    : 0,
                'shopper_token_length' => strlen((string) ($auth['shopper_token'] ?? '')),
                'token_info_source' => trim((string) krepling_wc_session_get('token_info_source', '')),
                'resolved_token_length' => strlen((string) $addressUserToken['token']),
                'resolved_token_source' => (string) ($addressUserToken['source'] ?? 'unknown'),
                'resolution_reason' => (string) ($addressUserToken['resolution_reason'] ?? ''),
                'request_payload' => $addressStreet,
                'shipping_country' => (string) $shippingAddress['country'],
                'shipping_state' => (string) $shippingAddress['state'],
                'shipping_city' => (string) $shippingAddress['city'],
                'shipping_zip' => (string) $shippingAddress['zipCode'],
            ]);
            krepling_debug_log('address_add.response', [
                'backend_path' => $addressAddPath,
                'service_body' => $serviceBody,
                'upstream' => $upstream,
                'normalized_status' => function_exists('krepling_service_extract_status')
                    ? krepling_service_extract_status($upstream, 500)
                    : null,
            ]);
        }

        $addressAddStatus = function_exists('krepling_service_extract_status')
            ? krepling_service_extract_status($upstream, 500)
            : 500;

        if (in_array($addressAddStatus, [1, 200, 201, 202, 204], true)) {
            $addressSessionRefreshOk = null;
            $addressSessionMergeOk = null;
            $addressMarkerCount = null;

            if (
                function_exists('krepling_refresh_authenticated_user_detail_state') &&
                !empty($auth['token']) &&
                !empty($auth['login_email'])
            ) {
                // TODO: remove temporary post-address-add session refresh once address CRUD state stays in sync naturally.
                $addressSessionRefreshOk = krepling_refresh_authenticated_user_detail_state([
                    'token' => (string) $auth['token'],
                    'login_email' => (string) $auth['login_email'],
                    'user_detail' => $auth['user_detail'],
                    'user_id' => $addressUserId,
                ]);
            }

            if (function_exists('krepling_new_legacy_checkout_merge_attached_address_into_session_user_detail')) {
                // TODO: remove temporary session merge fallback once account/user-details always returns fresh checkoutAddress state after address add.
                $addressSessionMergeOk = krepling_new_legacy_checkout_merge_attached_address_into_session_user_detail(
                    is_array($upstream) ? $upstream : [],
                    [
                        'shipping' => $shippingAddress,
                        'billing' => $billingAddressData,
                        'billing_matches_shipping' => !empty($addressStreet['BillingAddress']),
                        'is_default' => !empty($addressStreet['IsDefault']),
                    ]
                );
            }

            if (
                function_exists('krepling_new_legacy_checkout_current_session_checkout_addresses') &&
                function_exists('krepling_new_legacy_checkout_update_signup_address_marker')
            ) {
                $sessionAddresses = krepling_new_legacy_checkout_current_session_checkout_addresses();
                $addressMarkerCount = is_array($sessionAddresses) ? count($sessionAddresses) : 0;

                krepling_new_legacy_checkout_update_signup_address_marker(
                    [
                        'login_email' => (string) ($auth['login_email'] ?? ''),
                    ],
                    [
                        'attached_addresses' => $sessionAddresses,
                    ]
                );
            }

            if (function_exists('krepling_wc_session_commit')) {
                krepling_wc_session_commit();
            }

            if (function_exists('krepling_debug_log')) {
                $postRefreshAddresses = [];
                $sessionUserDetail = krepling_wc_session_user_detail();

                if (
                    is_object($sessionUserDetail) &&
                    isset($sessionUserDetail->userVM) &&
                    is_object($sessionUserDetail->userVM) &&
                    isset($sessionUserDetail->userVM->checkoutAddress) &&
                    is_array($sessionUserDetail->userVM->checkoutAddress)
                ) {
                    foreach ($sessionUserDetail->userVM->checkoutAddress as $sessionAddress) {
                        if (!is_object($sessionAddress)) {
                            continue;
                        }

                        $postRefreshAddresses[] = [
                            'id' => isset($sessionAddress->id) ? (string) $sessionAddress->id : '',
                            'line1' => isset($sessionAddress->streetAddress1) ? (string) $sessionAddress->streetAddress1 : '',
                            'city' => isset($sessionAddress->city) ? (string) $sessionAddress->city : '',
                            'state' => isset($sessionAddress->state) ? (string) $sessionAddress->state : '',
                            'zip' => isset($sessionAddress->zipCode) ? (string) $sessionAddress->zipCode : '',
                            'isDefault' => !empty($sessionAddress->isDefault) || !empty($sessionAddress->IsDefault),
                        ];
                    }
                }

                // TODO: remove temporary address add session-sync debug logging after refreshed address list behavior is verified.
                krepling_debug_log('address_add.session_sync', [
                    'refresh_ok' => $addressSessionRefreshOk,
                    'merge_ok' => $addressSessionMergeOk,
                    'post_refresh_address_count' => (
                        is_object(krepling_wc_session_user_detail()) &&
                        isset(krepling_wc_session_user_detail()->userVM) &&
                        is_object(krepling_wc_session_user_detail()->userVM) &&
                        isset(krepling_wc_session_user_detail()->userVM->checkoutAddress) &&
                        is_array(krepling_wc_session_user_detail()->userVM->checkoutAddress)
                    ) ? count(krepling_wc_session_user_detail()->userVM->checkoutAddress) : 0,
                    'post_refresh_addresses' => $postRefreshAddresses,
                    'marker_address_count' => $addressMarkerCount,
                ]);
            }
        }

        $actionResponse = krepling_service_status_message_response(
            $upstream,
            'Unable to add address.'
        );
        break;

    case 'removeAddress':
        $auth = krepling_require_checkout_authentication([
            'allow_missing_user_id' => true,
            'context' => 'address_remove',
        ]);
        $addressUserId = !empty($auth['user_id']) ? absint($auth['user_id']) : 0;
        $addressUserToken = $resolveAddressUserToken($auth);
        $addressId = krepling_request_int('addressID');

        krepling_require_checkout_address_by_id(
            $auth['user_detail'],
            $addressId,
            'Invalid address selected.'
        );

        $removePayload = [
            'UserToken' => $addressUserToken['token'],
            'AddressId' => $addressId,
            'UserId'    => $addressUserId,
        ];

        $tokenFailureResponse = $addressTokenFailureResponse('address_remove', $addressUserToken, $removePayload, $auth);
        if ($tokenFailureResponse !== null) {
            $actionResponse = $tokenFailureResponse;
            break;
        }

        $serviceBody = krepling_service_private_response(
            '/checkout/address/remove',
            $removePayload
        );
        $upstream = krepling_service_extract_upstream_data($serviceBody);

        if (function_exists('krepling_debug_log')) {
            // TODO: remove temporary address remove debug logging after services migration is verified.
            krepling_debug_log('address_remove.request', [
                'address_id' => $addressId,
                'user_id' => $addressUserId,
                'login_email' => (string) ($auth['login_email'] ?? ''),
                'token_info_source' => trim((string) krepling_wc_session_get('token_info_source', '')),
                'resolved_token_source' => (string) ($addressUserToken['source'] ?? 'unknown'),
                'request_payload' => $removePayload,
            ]);
            krepling_debug_log('address_remove.response', [
                'service_body' => $serviceBody,
                'upstream' => $upstream,
                'normalized_status' => function_exists('krepling_service_extract_status')
                    ? krepling_service_extract_status($upstream, 500)
                    : null,
            ]);
        }

        $removeStatus = function_exists('krepling_service_extract_status')
            ? krepling_service_extract_status($upstream, 500)
            : 500;

        if (in_array($removeStatus, [1, 200, 201, 202, 204], true)) {
            $syncAuthenticatedAddressSession('address_remove', $auth, $addressUserId, [
                'removed_address_id' => $addressId,
            ]);
        }

        $actionResponse = krepling_service_status_message_response(
            $upstream,
            'Unable to remove address.'
        );
        break;

    case 'updateAddress':
        try {
            $auth = krepling_require_checkout_authentication([
                'allow_missing_user_id' => true,
                'context' => 'address_update',
            ]);
            $addressUserId = !empty($auth['user_id']) ? absint($auth['user_id']) : 0;
            $addressUserToken = $resolveAddressUserToken($auth);
            $addressId = krepling_request_int('addressID');

            krepling_require_checkout_address_by_id(
                $auth['user_detail'],
                $addressId,
                'Invalid address selected.'
            );

            $shippingAddress = krepling_validate_address_payload(
                krepling_normalize_address_payload(
                    krepling_request_string('newstreetaddress1'),
                    krepling_request_string('newstreetaddress2'),
                    krepling_request_string('ucity'),
                    krepling_request_string('ustate'),
                    krepling_request_string('ucountry'),
                    krepling_request_string('uzip')
                ),
                'shipping'
            );

            $billingAddressData = krepling_request_bool('is_sameBillingShipping')
                ? krepling_copy_billing_address_from_shipping($shippingAddress)
                : krepling_validate_address_payload(
                    krepling_normalize_address_payload(
                        krepling_request_string('billingAddress'),
                        krepling_request_string('billingAddress1'),
                        krepling_request_string('billingCity'),
                        krepling_request_string('billingState'),
                        krepling_request_string('billingCountry'),
                        krepling_request_string('billingZip')
                    ),
                    'billing'
                );

            $address = trim($shippingAddress['streetAddress1'] . ' ' . $shippingAddress['streetAddress2']);
            $updatePayload = [
                'UserToken'       => $addressUserToken['token'],
                'AddressId'       => $addressId,
                'streetAddress1'  => $shippingAddress['streetAddress1'],
                'streetAddress2'  => $shippingAddress['streetAddress2'],
                'City'            => $shippingAddress['city'],
                'Country'         => $shippingAddress['country'],
                'State'           => $shippingAddress['state'],
                'ZipCode'         => $shippingAddress['zipCode'],
                'IsDefault'       => false,
                'UserId'          => $addressUserId,
                'IsDeleted'       => false,
                'objtblUser'      => null,
                'BillingAddress'  => krepling_request_bool('is_sameBillingShipping'),
                'BillingAddress1' => $billingAddressData['streetAddress1'],
                'BillingAddress2' => $billingAddressData['streetAddress2'],
                'BillingZipCode'  => $billingAddressData['zipCode'],
                'BillingCountry'  => $billingAddressData['country'],
                'BillingCity'     => $billingAddressData['city'],
                'BillingState'    => $billingAddressData['state'],
            ];

            $tokenFailureResponse = $addressTokenFailureResponse('address_update', $addressUserToken, $updatePayload, $auth);
            if ($tokenFailureResponse !== null) {
                $actionResponse = $tokenFailureResponse;
                break;
            }

            $serviceBody = krepling_service_private_response(
                '/checkout/address/update',
                $updatePayload
            );
            $upstream = krepling_service_extract_upstream_data($serviceBody);

            if (function_exists('krepling_debug_log')) {
                // TODO: remove temporary address update debug logging after services migration is verified.
                krepling_debug_log('address_update.request', [
                    'address_id' => $addressId,
                    'user_id' => $addressUserId,
                    'login_email' => (string) ($auth['login_email'] ?? ''),
                    'token_info_source' => trim((string) krepling_wc_session_get('token_info_source', '')),
                    'resolved_token_source' => (string) ($addressUserToken['source'] ?? 'unknown'),
                    'request_payload' => $updatePayload,
                ]);
                krepling_debug_log('address_update.response', [
                    'service_body' => $serviceBody,
                    'upstream' => $upstream,
                    'normalized_status' => function_exists('krepling_service_extract_status')
                        ? krepling_service_extract_status($upstream, 500)
                        : null,
                ]);
            }

            $updateStatus = function_exists('krepling_service_extract_status')
                ? krepling_service_extract_status($upstream, 500)
                : 500;

            if (in_array($updateStatus, [1, 200, 201, 202, 204], true)) {
                $syncAuthenticatedAddressSession('address_update', $auth, $addressUserId, [
                    'updated_address_id' => $addressId,
                ]);
            }

            $actionResponse = krepling_service_status_message_response(
                $upstream,
                'Unable to update address.',
                [
                    'address' => $address,
                ]
            );
        } catch (\Exception $e) {
            $actionResponse = krepling_json_response([
                'status'  => $e->getCode(),
                'message' => $e->getMessage(),
            ]);
        }
        break;

    case 'setDefaultAddress':
        $auth = krepling_require_checkout_authentication([
            'allow_missing_user_id' => true,
            'context' => 'address_set_default',
        ]);
        $addressUserId = !empty($auth['user_id']) ? absint($auth['user_id']) : 0;
        $addressUserToken = $resolveAddressUserToken($auth);
        $addressId = krepling_request_int('addressID');

        $selectedAddress = krepling_require_checkout_address_by_id(
            $auth['user_detail'],
            $addressId,
            'Invalid address selected.'
        );
        $savedAddresses = (
            !empty($auth['user_detail']) &&
            isset($auth['user_detail']->userVM) &&
            is_object($auth['user_detail']->userVM) &&
            isset($auth['user_detail']->userVM->checkoutAddress) &&
            is_array($auth['user_detail']->userVM->checkoutAddress)
        ) ? $auth['user_detail']->userVM->checkoutAddress : [];
        $selectedAddressIsDefault = !empty($selectedAddress->isDefault) || !empty($selectedAddress->IsDefault);
        $hasSingleSavedAddress = count($savedAddresses) === 1;

        if ($selectedAddressIsDefault || $hasSingleSavedAddress) {
            if (function_exists('krepling_debug_log')) {
                // TODO: remove temporary address set-default debug logging after services migration is verified.
                krepling_debug_log('address_set_default.skipped', [
                    'address_id' => $addressId,
                    'selected_address_is_default' => $selectedAddressIsDefault,
                    'saved_address_count' => count($savedAddresses),
                    'reason' => $selectedAddressIsDefault ? 'already_default' : 'single_saved_address',
                ]);
            }

            $actionResponse = krepling_json_response([
                'status' => 200,
                'message' => 'Address is already set as default.',
                'noop' => true,
            ]);
            break;
        }

        if (function_exists('krepling_debug_log')) {
            // TODO: remove temporary address set-default debug logging after services migration is verified.
            krepling_debug_log('address_set_default.request', [
                'address_id' => $addressId,
                'user_id' => $addressUserId,
                'login_email' => (string) ($auth['login_email'] ?? ''),
                'token_length' => strlen((string) ($auth['token'] ?? '')),
                'otp_token_length' => function_exists('krepling_wc_session_otp_token')
                    ? strlen((string) krepling_wc_session_otp_token())
                    : 0,
                'shopper_token_length' => strlen((string) ($auth['shopper_token'] ?? '')),
                'token_info_source' => trim((string) krepling_wc_session_get('token_info_source', '')),
                'resolved_token_length' => strlen((string) $addressUserToken['token']),
                'resolved_token_source' => (string) ($addressUserToken['source'] ?? 'unknown'),
            ]);
        }

        $setDefaultPayload = [
            'UserToken' => $addressUserToken['token'],
            'Id'        => $addressId,
            'UserId'    => $addressUserId,
            'IsDefault' => true,
            'IsDeleted' => false,
        ];

        $tokenFailureResponse = $addressTokenFailureResponse('address_set_default', $addressUserToken, $setDefaultPayload, $auth);
        if ($tokenFailureResponse !== null) {
            $actionResponse = $tokenFailureResponse;
            break;
        }

        $serviceBody = krepling_service_private_response(
            '/checkout/address/set-default',
            $setDefaultPayload
        );
        $upstream = krepling_service_extract_upstream_data($serviceBody);

        if (function_exists('krepling_debug_log')) {
            // TODO: remove temporary address set-default debug logging after services migration is verified.
            krepling_debug_log('address_set_default.response', [
                'service_body' => $serviceBody,
                'upstream' => $upstream,
                'normalized_status' => function_exists('krepling_service_extract_status')
                    ? krepling_service_extract_status($upstream, 500)
                    : null,
            ]);
        }

        $actionResponse = krepling_service_status_message_response(
            $upstream,
            'Unable to set default address.'
        );

        $setDefaultStatus = function_exists('krepling_service_extract_status')
            ? krepling_service_extract_status($upstream, 500)
            : 500;

        if (in_array($setDefaultStatus, [1, 200, 201, 202, 204], true)) {
            $syncAuthenticatedAddressSession('address_set_default', $auth, $addressUserId, [
                'default_address_id' => $addressId,
            ]);

            $forceAuthenticatedDefaultAddress($addressId, is_array($upstream) ? $upstream : [], [
                'login_email' => (string) ($auth['login_email'] ?? ''),
            ]);
        }
        break;

    case 'reqCountry':
        $countries_obj = new WC_Countries();
        $countries = $countries_obj->get_allowed_countries();
        $country_data = [];

        foreach ($countries as $key => $value) {
            $country_data[] = [
                'countryCode' => $key,
                'countryName' => $value,
            ];
        }

        $device_json = krepling_get_device_data(KREPLING_IP_ADDRESS_API);
        $device_data = json_decode($device_json);
        $actionResponse = krepling_json_response([
            'country' => $country_data,
            'defaultCountry' => $device_data->country,
            'defaultState' => $device_data->region
        ]);
        break;

    case 'getStates':
        $countries_obj = new WC_Countries();
        $selected_country_states = $countries_obj->get_states(strtoupper(krepling_request_string('country')));
        $actionResponse = krepling_json_response($selected_country_states);
        break;

    case 'getZipcodePlaceholder':
        $actionResponse = krepling_json_response(krepling_local_country_postcode_placeholders());
        break;

    default:
        return null;
    }

    return $actionResponse;
}
