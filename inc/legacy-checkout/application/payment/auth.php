<?php

defined('ABSPATH') || exit;

if (!function_exists('krepling_new_legacy_checkout_build_auth_context')) {
    function krepling_new_legacy_checkout_extract_user_id_from_payload($payload)
    {
        if (is_object($payload)) {
            $payload = json_decode(wp_json_encode($payload), true);
        }

        if (!is_array($payload) || empty($payload)) {
            return 0;
        }

        foreach (['userId', 'UserId', 'id', 'Id'] as $key) {
            if (isset($payload[$key]) && absint($payload[$key]) > 0) {
                return absint($payload[$key]);
            }
        }

        foreach (['userVM', 'UserVM', 'user_detail', 'userDetail', 'userCheckoutVM', 'UserCheckoutVM', 'data'] as $containerKey) {
            if (!isset($payload[$containerKey])) {
                continue;
            }

            $nestedUserId = krepling_new_legacy_checkout_extract_user_id_from_payload($payload[$containerKey]);
            if ($nestedUserId > 0) {
                return $nestedUserId;
            }
        }

        return 0;
    }
}

if (!function_exists('krepling_new_legacy_checkout_build_auth_context')) {
    function krepling_new_legacy_checkout_build_auth_context($token, $loginEmail, $userDetail)
    {
        $token = trim((string) $token);
        $loginEmail = sanitize_email((string) $loginEmail);
        $userId = 0;
        $nativeUserId = '';
        $customerId = '';
        $shopperToken = '';
        $normalizedUserDetail = $userDetail;

        if (function_exists('krepling_normalize_authenticated_user_detail_payload')) {
            $normalizedUserDetail = krepling_normalize_authenticated_user_detail_payload($normalizedUserDetail);
        }

        if (function_exists('krepling_new_legacy_checkout_extract_user_id_from_payload')) {
            $userId = krepling_new_legacy_checkout_extract_user_id_from_payload($normalizedUserDetail);
        }

        if (function_exists('krepling_authenticated_native_user_id_from_user_detail')) {
            $nativeUserId = krepling_authenticated_native_user_id_from_user_detail($normalizedUserDetail);
        }

        if (function_exists('krepling_authenticated_customer_id_from_user_detail')) {
            $customerId = krepling_authenticated_customer_id_from_user_detail($normalizedUserDetail);
        }

        if (
            function_exists('krepling_extract_authenticated_shopper_token_from_service') &&
            (is_array($normalizedUserDetail) || is_object($normalizedUserDetail))
        ) {
            $shopperToken = trim((string) krepling_extract_authenticated_shopper_token_from_service([
                'user_detail' => is_object($normalizedUserDetail)
                    ? json_decode(wp_json_encode($normalizedUserDetail), true)
                    : $normalizedUserDetail,
            ]));
        }

        if ($shopperToken === '' && function_exists('krepling_wc_session_shopper_token')) {
            $shopperToken = trim((string) krepling_wc_session_shopper_token());
        }

        if (
            $token === '' ||
            !is_email($loginEmail) ||
            (
                $userId <= 0 &&
                $nativeUserId === '' &&
                $customerId === ''
            )
        ) {
            return [];
        }

        if (is_array($normalizedUserDetail)) {
            $normalizedUserDetail = json_decode(wp_json_encode($normalizedUserDetail));
        }

        if (is_object($normalizedUserDetail)) {
            if (!isset($normalizedUserDetail->userVM) || !is_object($normalizedUserDetail->userVM)) {
                $normalizedUserDetail->userVM = (object) array();
            }

            if ($userId > 0 && empty($normalizedUserDetail->userVM->userId)) {
                $normalizedUserDetail->userVM->userId = $userId;
            } elseif ($nativeUserId !== '' && empty($normalizedUserDetail->userVM->userId)) {
                $normalizedUserDetail->userVM->userId = $nativeUserId;
            }

            if ($customerId !== '' && empty($normalizedUserDetail->userVM->customerId)) {
                $normalizedUserDetail->userVM->customerId = $customerId;
            }
        }

        return [
            'token' => $token,
            'login_email' => $loginEmail,
            'user_id' => $userId,
            'native_user_id' => $nativeUserId,
            'customer_id' => $customerId,
            'shopper_token' => $shopperToken,
            'user_detail' => $normalizedUserDetail,
        ];
    }
}

if (!function_exists('krepling_new_legacy_checkout_maybe_authenticate_created_signup_user')) {
    function krepling_new_legacy_checkout_maybe_authenticate_created_signup_user(array $createUserResponse, $signupEmail, $context = '')
    {
        $signupEmail = sanitize_email((string) $signupEmail);
        $context = sanitize_key((string) $context);
        $browserName = function_exists('krepling_wc_session_get')
            ? sanitize_text_field((string) krepling_wc_session_get('current_browserName', 'Krepling Checkout'))
            : 'Krepling Checkout';
        $deviceLocation = function_exists('krepling_wc_session_get')
            ? sanitize_text_field((string) krepling_wc_session_get('current_deviceLocation', ''))
            : '';
        $temporaryPassword = function_exists('krepling_extract_authenticated_user_secret_from_service')
            ? trim((string) krepling_extract_authenticated_user_secret_from_service($createUserResponse))
            : '';
        $sessionToken = function_exists('krepling_extract_authenticated_session_token_from_service')
            ? trim((string) krepling_extract_authenticated_session_token_from_service($createUserResponse))
            : '';
        $sessionCreated = false;
        $loginUpstream = [];
        $userDetailsUpstream = [];
        $sessionFromTokenPayload = [];
        $authContext = [];

        if (!function_exists('krepling_store_authenticated_user_session_from_service') || !is_email($signupEmail)) {
            return [
                'status' => 'skipped',
                'reason' => 'missing_auth_helpers',
            ];
        }

        $sessionCreated = krepling_store_authenticated_user_session_from_service(
            $createUserResponse,
            $browserName,
            $deviceLocation,
            $signupEmail
        );

        if ($sessionCreated) {
            $authContext = function_exists('krepling_new_legacy_checkout_authenticated_session_context')
                ? krepling_new_legacy_checkout_authenticated_session_context()
                : [];
            krepling_new_legacy_checkout_signup_debug_log('newLegacySignup authenticate_created_user_succeeded', [
                'context' => $context,
                'method' => 'create_user_response',
            ]);

            return [
                'status' => 'created_session',
                'method' => 'create_user_response',
                'auth_context' => is_array($authContext) ? $authContext : [],
                'session_token' => trim((string) ($authContext['token'] ?? '')),
                'login_email' => $signupEmail,
            ];
        }

        if ($sessionToken !== '' && function_exists('krepling_service_private_upstream')) {
            $userDetailsUpstream = krepling_service_private_upstream(
                '/account/user-details',
                [
                    'Email' => $signupEmail,
                    'UserToken' => $sessionToken,
                ]
            );

            if (
                isset($userDetailsUpstream['status']) &&
                (int) $userDetailsUpstream['status'] === 200 &&
                !empty($userDetailsUpstream['user_detail']) &&
                is_array($userDetailsUpstream['user_detail'])
            ) {
                $sessionFromTokenPayload = [
                    'token' => $sessionToken,
                    'user_detail' => $userDetailsUpstream['user_detail'],
                ];

                if (!empty($createUserResponse['shopperToken'])) {
                    $sessionFromTokenPayload['shopperToken'] = (string) $createUserResponse['shopperToken'];
                } elseif (!empty($createUserResponse['ShopperToken'])) {
                    $sessionFromTokenPayload['ShopperToken'] = (string) $createUserResponse['ShopperToken'];
                }

                    $sessionCreated = krepling_store_authenticated_user_session_from_service(
                        $sessionFromTokenPayload,
                        $browserName,
                        $deviceLocation,
                        $signupEmail,
                        [
                            'skip_account_login_exchange' => true,
                        ]
                    );

                if ($sessionCreated) {
                    if (function_exists('krepling_new_legacy_checkout_build_auth_context')) {
                        $authContext = krepling_new_legacy_checkout_build_auth_context(
                            $sessionToken,
                            $signupEmail,
                            $userDetailsUpstream['user_detail']
                        );
                    }

                    if (
                        empty($authContext) &&
                        !empty($createUserResponse['profile']) &&
                        function_exists('krepling_new_legacy_checkout_build_auth_context')
                    ) {
                        $authContext = krepling_new_legacy_checkout_build_auth_context(
                            $sessionToken,
                            $signupEmail,
                            $createUserResponse['profile']
                        );
                    }

                    if (
                        empty($authContext) &&
                        function_exists('krepling_new_legacy_checkout_build_auth_context')
                    ) {
                        $authContext = krepling_new_legacy_checkout_build_auth_context(
                            $sessionToken,
                            $signupEmail,
                            $createUserResponse
                        );
                    }

                    if (
                        empty($authContext) &&
                        function_exists('krepling_wc_session_user_detail') &&
                        function_exists('krepling_new_legacy_checkout_build_auth_context')
                    ) {
                        $authContext = krepling_new_legacy_checkout_build_auth_context(
                            $sessionToken,
                            $signupEmail,
                            krepling_wc_session_user_detail()
                        );
                    }

                    if (
                        empty($authContext) &&
                        function_exists('krepling_new_legacy_checkout_authenticated_session_context')
                    ) {
                        $authContext = krepling_new_legacy_checkout_authenticated_session_context();
                    }

                    if (empty($authContext)) {
                        krepling_new_legacy_checkout_signup_debug_log('newLegacySignup token_user_details_auth_context_missing', [
                            'context' => $context,
                            'user_details_keys' => array_values(array_map('strval', array_keys(is_array($userDetailsUpstream['user_detail']) ? $userDetailsUpstream['user_detail'] : []))),
                            'user_vm_keys' => array_values(array_map('strval', array_keys(
                                (
                                    isset($userDetailsUpstream['user_detail']['userVM']) &&
                                    is_array($userDetailsUpstream['user_detail']['userVM'])
                                )
                                    ? $userDetailsUpstream['user_detail']['userVM']
                                    : []
                            ))),
                            'profile_keys' => array_values(array_map('strval', array_keys(is_array($createUserResponse['profile'] ?? null) ? $createUserResponse['profile'] : []))),
                        ]);
                    }

                    krepling_new_legacy_checkout_signup_debug_log('newLegacySignup authenticate_created_user_succeeded', [
                        'context' => $context,
                        'method' => 'token_user_details',
                    ]);

                    return [
                        'status' => 'created_session',
                        'method' => 'token_user_details',
                        'auth_context' => is_array($authContext) ? $authContext : [],
                        'session_token' => $sessionToken,
                        'login_email' => $signupEmail,
                        'customer_id' => sanitize_text_field((string) (
                            $createUserResponse['customerId'] ??
                            $createUserResponse['profile']['customerId'] ??
                            ''
                        )),
                    ];
                }
            }
        }

        if ($temporaryPassword === '' || !function_exists('krepling_service_private_upstream')) {
            krepling_new_legacy_checkout_signup_debug_log('newLegacySignup authenticate_created_user_skipped', [
                'context' => $context,
                'reason' => $sessionToken !== '' ? 'missing_user_details_and_temporary_password' : 'missing_temporary_password',
            ]);

            return [
                'status' => 'skipped',
                'reason' => $sessionToken !== '' ? 'missing_user_details_and_temporary_password' : 'missing_temporary_password',
            ];
        }

        $loginUpstream = krepling_service_private_upstream(
            '/account/login',
            [
                'UserName' => $signupEmail,
                'Password' => $temporaryPassword,
                'RememberMe' => false,
                'Browser' => $browserName !== '' ? $browserName : 'Krepling Checkout',
                'Id' => 0,
                'userAgent' => wp_json_encode([
                    'context' => $context !== '' ? $context : 'checkout_post_payment_signup_auth',
                ]),
            ]
        );

        $sessionCreated = krepling_store_authenticated_user_session_from_service(
            $loginUpstream,
            $browserName,
            $deviceLocation,
            $signupEmail
        );

        if ($sessionCreated) {
            $authContext = function_exists('krepling_new_legacy_checkout_authenticated_session_context')
                ? krepling_new_legacy_checkout_authenticated_session_context()
                : [];
            krepling_new_legacy_checkout_signup_debug_log('newLegacySignup authenticate_created_user_succeeded', [
                'context' => $context,
                'method' => 'account_login',
            ]);

            return [
                'status' => 'created_session',
                'method' => 'account_login',
                'auth_context' => is_array($authContext) ? $authContext : [],
                'session_token' => trim((string) ($authContext['token'] ?? '')),
                'login_email' => $signupEmail,
            ];
        }

        krepling_new_legacy_checkout_signup_debug_log('newLegacySignup authenticate_created_user_failed', [
            'context' => $context,
            'method' => 'account_login',
            'upstream_status' => isset($loginUpstream['status']) ? (int) $loginUpstream['status'] : null,
            'message' => !empty($loginUpstream['message']) ? (string) $loginUpstream['message'] : '',
        ]);

        return [
            'status' => 'failed',
            'reason' => 'account_login_failed',
        ];
    }
}

if (!function_exists('krepling_new_legacy_checkout_restore_signup_session_from_marker')) {
    function krepling_new_legacy_checkout_restore_signup_session_from_marker(array $sessionMarker, $context = '')
    {
        $signupEmail = sanitize_email((string) ($sessionMarker['login_email'] ?? $sessionMarker['email'] ?? ''));
        $sessionToken = trim((string) ($sessionMarker['session_token'] ?? ''));
        $shopperToken = trim((string) ($sessionMarker['shopper_token'] ?? ''));
        $nativeUserId = sanitize_text_field((string) ($sessionMarker['native_user_id'] ?? ''));
        $customerId = sanitize_text_field((string) ($sessionMarker['customer_id'] ?? ''));
        $browserName = function_exists('krepling_wc_session_get')
            ? sanitize_text_field((string) krepling_wc_session_get('current_browserName', 'Krepling Checkout'))
            : 'Krepling Checkout';
        $deviceLocation = function_exists('krepling_wc_session_get')
            ? sanitize_text_field((string) krepling_wc_session_get('current_deviceLocation', ''))
            : '';
        $userDetailsUpstream = [];
        $normalizedUserDetail = [];
        $normalizationSources = [];
        $sessionFromTokenPayload = [];
        $sessionCreated = false;
        $authContext = [];

        if (
            $sessionToken === '' ||
            !is_email($signupEmail) ||
            !function_exists('krepling_service_private_upstream') ||
            !function_exists('krepling_store_authenticated_user_session_from_service')
        ) {
            return [
                'status' => 'skipped',
                'reason' => 'missing_marker_auth_context',
            ];
        }

        $userDetailsUpstream = krepling_service_private_upstream(
            '/account/user-details',
            [
                'Email' => $signupEmail,
                'UserToken' => $sessionToken,
            ]
        );

        if (
            !isset($userDetailsUpstream['status']) ||
            (int) $userDetailsUpstream['status'] !== 200 ||
            empty($userDetailsUpstream['user_detail']) ||
            !is_array($userDetailsUpstream['user_detail'])
        ) {
            return [
                'status' => 'skipped',
                'reason' => 'marker_user_details_unavailable',
            ];
        }

        if ($shopperToken !== '' && function_exists('krepling_gateway_shopper_profile_source')) {
            $shopperProfileSource = krepling_gateway_shopper_profile_source($shopperToken, $signupEmail);
            if (!empty($shopperProfileSource)) {
                $normalizationSources[] = $shopperProfileSource;
            }
        }

        if (function_exists('krepling_recent_post_payment_attached_payment_methods_source')) {
            $recentAttachedMethodsSource = krepling_recent_post_payment_attached_payment_methods_source($signupEmail);
            if (!empty($recentAttachedMethodsSource)) {
                $normalizationSources[] = $recentAttachedMethodsSource;
            }
        }

        if (function_exists('krepling_recent_post_payment_attached_addresses_source')) {
            $recentAttachedAddressesSource = krepling_recent_post_payment_attached_addresses_source($signupEmail);
            if (!empty($recentAttachedAddressesSource)) {
                $normalizationSources[] = $recentAttachedAddressesSource;
            }
        }

        if ($nativeUserId !== '' || $customerId !== '') {
            $markerIdentitySource = [
                'user_detail' => [
                    'userVM' => array_filter([
                        'userId' => $nativeUserId,
                        'customerId' => $customerId,
                    ], static function ($value) {
                        return $value !== '';
                    }),
                ],
            ];

            if (!empty($markerIdentitySource['user_detail']['userVM'])) {
                $normalizationSources[] = $markerIdentitySource;
            }
        }

        $normalizedUserDetail = function_exists('krepling_normalize_authenticated_user_detail_payload')
            ? krepling_normalize_authenticated_user_detail_payload(
                $userDetailsUpstream['user_detail'],
                $normalizationSources
            )
            : $userDetailsUpstream['user_detail'];

        $sessionFromTokenPayload = [
            'token' => $sessionToken,
            'user_detail' => $normalizedUserDetail,
        ];

        if ($shopperToken !== '') {
            $sessionFromTokenPayload['shopperToken'] = $shopperToken;
        }

        $sessionCreated = krepling_store_authenticated_user_session_from_service(
            $sessionFromTokenPayload,
            $browserName,
            $deviceLocation,
            $signupEmail,
            [
                'skip_account_login_exchange' => true,
                'store_shopper_token' => $shopperToken !== '',
                'session_token_source' => 'post_payment_marker_restore',
            ]
        );

        if (!$sessionCreated) {
            return [
                'status' => 'failed',
                'reason' => 'marker_session_restore_failed',
            ];
        }

        $authContext = function_exists('krepling_new_legacy_checkout_build_auth_context')
            ? krepling_new_legacy_checkout_build_auth_context(
                $sessionToken,
                $signupEmail,
                $normalizedUserDetail
            )
            : [];

        krepling_new_legacy_checkout_signup_debug_log('newLegacySignup restore_session_from_marker_succeeded', [
            'context' => $context,
            'shopper_token_present' => $shopperToken !== '',
            'native_user_id_present' => $nativeUserId !== '',
            'customer_id_present' => $customerId !== '',
        ]);

        return [
            'status' => 'created_session',
            'method' => 'marker_token_user_details',
            'auth_context' => is_array($authContext) ? $authContext : [],
            'session_token' => $sessionToken,
            'login_email' => $signupEmail,
        ];
    }
}

if (!function_exists('krepling_new_legacy_checkout_build_post_payment_auth_marker')) {
    function krepling_new_legacy_checkout_build_post_payment_auth_marker($order, array $authContext = [], array $options = [])
    {
        $orderId = $order instanceof WC_Order ? absint($order->get_id()) : absint($order);
        $token = trim((string) ($authContext['token'] ?? ''));
        $loginEmail = sanitize_email((string) ($authContext['login_email'] ?? ''));
        $shopperToken = trim((string) ($authContext['shopper_token'] ?? ''));
        $customerId = sanitize_text_field((string) ($authContext['customer_id'] ?? ''));
        $nativeUserId = sanitize_text_field((string) ($authContext['native_user_id'] ?? ''));
        $verifiedIdentifierState = isset($options['verified_identifier_state']) && is_array($options['verified_identifier_state'])
            ? $options['verified_identifier_state']
            : [];
        $source = isset($options['source']) ? sanitize_key((string) $options['source']) : '';

        if ($token === '' && function_exists('krepling_wc_session_get')) {
            $token = trim((string) krepling_wc_session_get('token_info', ''));
        }

        if ($loginEmail === '' && function_exists('krepling_wc_session_login_email')) {
            $loginEmail = sanitize_email((string) krepling_wc_session_login_email());
        }

        if ($shopperToken === '' && function_exists('krepling_wc_session_shopper_token')) {
            $shopperToken = trim((string) krepling_wc_session_shopper_token());
        }

        $markerUserDetail = $authContext['user_detail'] ?? null;
        if ($markerUserDetail === null && function_exists('krepling_wc_session_user_detail')) {
            $markerUserDetail = krepling_wc_session_user_detail();
        }

        if ($customerId === '' && function_exists('krepling_authenticated_customer_id_from_user_detail')) {
            $customerId = krepling_authenticated_customer_id_from_user_detail($markerUserDetail, $authContext);
        }

        if ($nativeUserId === '' && function_exists('krepling_authenticated_native_user_id_from_user_detail')) {
            $nativeUserId = krepling_authenticated_native_user_id_from_user_detail($markerUserDetail, $authContext);
        }

        if (empty($verifiedIdentifierState) && function_exists('krepling_wc_session_get')) {
            $verifiedIdentifierState = krepling_wc_session_get('krepling_verified_smart_identifier', []);
            $verifiedIdentifierState = is_array($verifiedIdentifierState) ? $verifiedIdentifierState : [];
        }

        if ($orderId < 1 || $token === '' || !is_email($loginEmail)) {
            return [];
        }

        return [
            'order_id' => $orderId,
            'login_email' => $loginEmail,
            'session_token' => $token,
            'shopper_token' => $shopperToken,
            'native_user_id' => $nativeUserId,
            'customer_id' => $customerId,
            'created_at' => time(),
            'source' => $source,
            'verified_identifier_state' => $verifiedIdentifierState,
        ];
    }
}

if (!function_exists('krepling_new_legacy_checkout_store_post_payment_ephemeral_auth')) {
    function krepling_new_legacy_checkout_store_post_payment_ephemeral_auth($order, array $authContext = [], array $options = [])
    {
        if (!function_exists('krepling_wc_session_set')) {
            return false;
        }

        $marker = krepling_new_legacy_checkout_build_post_payment_auth_marker($order, $authContext, $options);
        if (empty($marker)) {
            return false;
        }

        krepling_wc_session_set('krepling_post_payment_ephemeral_auth', $marker);

        if (function_exists('krepling_wc_session_commit')) {
            krepling_wc_session_commit();
        }

        if (function_exists('krepling_new_legacy_checkout_signup_debug_log')) {
            krepling_new_legacy_checkout_signup_debug_log('newLegacySignup post_payment_ephemeral_auth_saved', [
                'source' => (string) ($marker['source'] ?? ''),
                'order_id' => (int) ($marker['order_id'] ?? 0),
                'login_email' => (string) ($marker['login_email'] ?? ''),
                'token_present' => !empty($marker['session_token']),
                'shopper_token_present' => !empty($marker['shopper_token']),
            ]);
        }

        return true;
    }
}

if (!function_exists('krepling_new_legacy_checkout_authenticated_session_context')) {
    function krepling_new_legacy_checkout_authenticated_session_context()
    {
        $token = function_exists('krepling_wc_session_get')
            ? trim((string) krepling_wc_session_get('token_info', ''))
            : '';
        $loginEmail = function_exists('krepling_wc_session_login_email')
            ? sanitize_email((string) krepling_wc_session_login_email())
            : '';
        $userDetail = function_exists('krepling_wc_session_user_detail')
            ? krepling_wc_session_user_detail()
            : null;
        $shopperToken = function_exists('krepling_wc_session_shopper_token')
            ? trim((string) krepling_wc_session_shopper_token())
            : '';
        $sessionUserId = function_exists('krepling_wc_session_user_id')
            ? absint(krepling_wc_session_user_id())
            : 0;
        $nativeUserId = function_exists('krepling_authenticated_native_user_id_from_user_detail')
            ? krepling_authenticated_native_user_id_from_user_detail($userDetail)
            : '';
        $customerId = function_exists('krepling_authenticated_customer_id_from_user_detail')
            ? krepling_authenticated_customer_id_from_user_detail($userDetail)
            : '';

        if (
            $token === '' ||
            !is_email($loginEmail) ||
            !is_object($userDetail) ||
            (
                $sessionUserId <= 0 &&
                $nativeUserId === '' &&
                $customerId === ''
            )
        ) {
            return [];
        }

        if (!isset($userDetail->userVM) || !is_object($userDetail->userVM)) {
            $userDetail->userVM = (object) array();
        }

        if ($sessionUserId > 0 && empty($userDetail->userVM->userId)) {
            $userDetail->userVM->userId = $sessionUserId;
        } elseif ($nativeUserId !== '' && empty($userDetail->userVM->userId)) {
            $userDetail->userVM->userId = $nativeUserId;
        }

        if ($customerId !== '' && empty($userDetail->userVM->customerId)) {
            $userDetail->userVM->customerId = $customerId;
        }

        return [
            'token' => $token,
            'shopper_token' => $shopperToken,
            'login_email' => $loginEmail,
            'user_id' => $sessionUserId,
            'native_user_id' => $nativeUserId,
            'customer_id' => $customerId,
            'user_detail' => $userDetail,
        ];
    }
}
