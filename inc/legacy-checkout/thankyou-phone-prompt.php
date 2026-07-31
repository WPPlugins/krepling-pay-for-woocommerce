<?php
defined('ABSPATH') || exit;

if (!function_exists('krepling_new_legacy_checkout_thankyou_phone_prompt_log')) {
    function krepling_new_legacy_checkout_thankyou_phone_prompt_log($label, array $data = [])
    {
        if (!function_exists('krepling_debug_log')) {
            return;
        }

        krepling_debug_log('thankyou_phone_prompt.' . sanitize_key((string) $label), $data);
    }
}

if (!function_exists('krepling_new_legacy_checkout_thankyou_request_uri')) {
    function krepling_new_legacy_checkout_thankyou_request_uri()
    {
        return isset($_SERVER['REQUEST_URI']) && !is_array($_SERVER['REQUEST_URI'])
            ? sanitize_text_field(wp_unslash((string) $_SERVER['REQUEST_URI']))
            : '';
    }
}

if (!function_exists('krepling_new_legacy_checkout_thankyou_query_order_id')) {
    function krepling_new_legacy_checkout_thankyou_query_order_id()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only thank-you route inspection.
        $orderId = isset($_GET['order-received']) ? absint(wp_unslash($_GET['order-received'])) : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        return $orderId > 0 ? $orderId : 0;
    }
}

if (!function_exists('krepling_new_legacy_checkout_thankyou_query_order_key')) {
    function krepling_new_legacy_checkout_thankyou_query_order_key()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only thank-you route inspection.
        $orderKey = isset($_GET['key']) ? sanitize_text_field(wp_unslash((string) $_GET['key'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        return $orderKey;
    }
}

if (!function_exists('krepling_new_legacy_checkout_is_order_received_context')) {
    function krepling_new_legacy_checkout_is_order_received_context()
    {
        if (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('order-received')) {
            return true;
        }

        $requestUri = krepling_new_legacy_checkout_thankyou_request_uri();

        return $requestUri !== '' && strpos($requestUri, 'order-received') !== false;
    }
}

if (!function_exists('krepling_new_legacy_checkout_resolve_thankyou_order_id')) {
    function krepling_new_legacy_checkout_resolve_thankyou_order_id()
    {
        $orderId = function_exists('get_query_var')
            ? absint(get_query_var('order-received'))
            : 0;

        if ($orderId > 0) {
            return $orderId;
        }

        $orderId = krepling_new_legacy_checkout_thankyou_query_order_id();
        if ($orderId > 0) {
            return $orderId;
        }

        $requestUri = krepling_new_legacy_checkout_thankyou_request_uri();

        if ($requestUri !== '' && preg_match('#/order-received/([0-9]+)#', $requestUri, $matches)) {
            $orderId = absint($matches[1] ?? 0);
            if ($orderId > 0) {
                return $orderId;
            }
        }

        $orderKey = '';
        if (function_exists('get_query_var')) {
            $orderKey = (string) get_query_var('key', '');
        }
        if ($orderKey === '') {
            $orderKey = krepling_new_legacy_checkout_thankyou_query_order_key();
        }

        if ($orderKey !== '' && function_exists('wc_get_order_id_by_order_key')) {
            $orderId = absint(wc_get_order_id_by_order_key($orderKey));
            if ($orderId > 0) {
                return $orderId;
            }
        }

        return 0;
    }
}

if (!function_exists('krepling_new_legacy_checkout_probe_thankyou_request')) {
    function krepling_new_legacy_checkout_probe_thankyou_request()
    {
        if (is_admin() && !wp_doing_ajax()) {
            return;
        }

        if (wp_doing_ajax()) {
            return;
        }

        $requestUri = krepling_new_legacy_checkout_thankyou_request_uri();
        $hasOrderReceivedSegment = $requestUri !== '' && strpos($requestUri, 'order-received') !== false;
        $orderKey = krepling_new_legacy_checkout_thankyou_query_order_key();

        if (!$hasOrderReceivedSegment && $orderKey === '') {
            return;
        }

        krepling_new_legacy_checkout_thankyou_phone_prompt_log('early_request_probe', [
            'request_uri' => $requestUri,
            'has_order_received_segment' => $hasOrderReceivedSegment,
            'order_id_from_resolver' => krepling_new_legacy_checkout_resolve_thankyou_order_id(),
            'order_key' => $orderKey,
            'did_wp' => did_action('wp'),
            'did_template_redirect' => did_action('template_redirect'),
        ]);
    }

    add_action('init', 'krepling_new_legacy_checkout_probe_thankyou_request', 20);
}

if (!function_exists('krepling_new_legacy_checkout_log_thankyou_request_context')) {
    function krepling_new_legacy_checkout_log_thankyou_request_context()
    {
        if (is_admin() && !wp_doing_ajax()) {
            return;
        }

        if (wp_doing_ajax()) {
            return;
        }

        $isCheckout = function_exists('is_checkout') && is_checkout();
        $isOrderReceived = krepling_new_legacy_checkout_is_order_received_context();
        $orderIdFromQuery = krepling_new_legacy_checkout_resolve_thankyou_order_id();
        $requestUri = krepling_new_legacy_checkout_thankyou_request_uri();

        if (!$isCheckout && !$isOrderReceived && $orderIdFromQuery < 1 && strpos($requestUri, 'order-received') === false) {
            return;
        }

        krepling_new_legacy_checkout_thankyou_phone_prompt_log('request_context', [
            'request_uri' => $requestUri,
            'is_checkout' => $isCheckout,
            'is_order_received' => $isOrderReceived,
            'order_id_from_query' => $orderIdFromQuery,
            'order_key' => krepling_new_legacy_checkout_thankyou_query_order_key(),
        ]);
    }

    add_action('template_redirect', 'krepling_new_legacy_checkout_log_thankyou_request_context', 4);
}

if (!function_exists('krepling_new_legacy_checkout_maybe_clear_ephemeral_post_payment_auth')) {
    function krepling_new_legacy_checkout_maybe_clear_ephemeral_post_payment_auth()
    {
        if (is_admin() && !wp_doing_ajax()) {
            return;
        }

        if (wp_doing_ajax()) {
            return;
        }

        if (!function_exists('krepling_wc_session_get')) {
            return;
        }

        $marker = krepling_wc_session_get('krepling_post_payment_ephemeral_auth', []);
        if (!is_array($marker) || empty($marker['order_id'])) {
            return;
        }

        $markerOrderId = absint($marker['order_id']);
        if ($markerOrderId < 1) {
            if (function_exists('krepling_wc_session_forget')) {
                krepling_wc_session_forget('krepling_post_payment_ephemeral_auth');
            }
            return;
        }

        if (krepling_new_legacy_checkout_is_order_received_context()) {
            $currentOrder = krepling_new_legacy_checkout_current_thankyou_order();
            $currentOrderId = $currentOrder && is_object($currentOrder) ? absint($currentOrder->get_id()) : 0;

            if ($currentOrderId === $markerOrderId) {
                return;
            }
        }

        krepling_new_legacy_checkout_thankyou_phone_prompt_log('session_preserve', [
            'reason' => 'non_matching_request_keeps_marker',
            'marker_order_id' => $markerOrderId,
            'request_uri' => krepling_new_legacy_checkout_thankyou_request_uri(),
            'is_order_received_context' => krepling_new_legacy_checkout_is_order_received_context(),
        ]);
    }

    add_action('template_redirect', 'krepling_new_legacy_checkout_maybe_clear_ephemeral_post_payment_auth', 5);
}

if (!function_exists('krepling_new_legacy_checkout_current_thankyou_order')) {
    function krepling_new_legacy_checkout_current_thankyou_order()
    {
        $orderId = krepling_new_legacy_checkout_resolve_thankyou_order_id();

        if ($orderId < 1 || !function_exists('wc_get_order')) {
            return null;
        }

        return wc_get_order($orderId);
    }
}

if (!function_exists('krepling_new_legacy_checkout_get_thankyou_phone_prompt_context')) {
    function krepling_new_legacy_checkout_get_thankyou_phone_prompt_context($order = null)
    {
        $userDetail = null;
        $wallet = [];
        $token = '';
        $loginEmail = '';
        $verifiedIdentifierState = [];
        $verifiedIdentifierType = '';

        if (!krepling_new_legacy_checkout_enabled()) {
            krepling_new_legacy_checkout_thankyou_phone_prompt_log('gate', [
                'reason' => 'legacy_checkout_disabled',
            ]);
            return null;
        }

        if (is_admin() && !wp_doing_ajax()) {
            krepling_new_legacy_checkout_thankyou_phone_prompt_log('gate', [
                'reason' => 'admin_request',
            ]);
            return null;
        }

        if (is_numeric($order)) {
            $order = function_exists('wc_get_order') ? wc_get_order(absint($order)) : null;
        }

        if (!$order) {
            if (!krepling_new_legacy_checkout_is_order_received_context()) {
                krepling_new_legacy_checkout_thankyou_phone_prompt_log('gate', [
                    'reason' => 'not_order_received_context',
                ]);
                return null;
            }

            $order = krepling_new_legacy_checkout_current_thankyou_order();
        }

        if (!$order || !is_object($order) || !method_exists($order, 'get_payment_method')) {
            krepling_new_legacy_checkout_thankyou_phone_prompt_log('gate', [
                'reason' => 'order_missing_or_invalid',
            ]);
            return null;
        }

        if ((string) $order->get_payment_method() !== 'krepling') {
            krepling_new_legacy_checkout_thankyou_phone_prompt_log('gate', [
                'reason' => 'non_krepling_payment_method',
                'order_id' => absint($order->get_id()),
                'payment_method' => (string) $order->get_payment_method(),
            ]);
            return null;
        }

        $userDetail = function_exists('krepling_wc_session_user_detail')
            ? krepling_wc_session_user_detail()
            : null;
        $token = function_exists('krepling_wc_session_get')
            ? (string) krepling_wc_session_get('token_info', '')
            : '';
        $loginEmail = function_exists('krepling_wc_session_login_email')
            ? sanitize_email((string) krepling_wc_session_login_email())
            : '';
        $verifiedIdentifierState = function_exists('krepling_wc_session_get')
            ? krepling_wc_session_get('krepling_verified_smart_identifier', [])
            : [];
        $verifiedIdentifierType = is_array($verifiedIdentifierState)
            ? sanitize_key((string) ($verifiedIdentifierState['identifier_type'] ?? $verifiedIdentifierState['type'] ?? ''))
            : '';

        if (
            $token === '' ||
            !is_email($loginEmail) ||
            !is_object($userDetail) ||
            !isset($userDetail->userVM) ||
            !is_object($userDetail->userVM)
        ) {
            $postPaymentMarker = function_exists('krepling_wc_session_get')
                ? krepling_wc_session_get('krepling_post_payment_ephemeral_auth', [])
                : [];
            $postPaymentMarker = is_array($postPaymentMarker) ? $postPaymentMarker : [];
            $markerOrderId = absint($postPaymentMarker['order_id'] ?? 0);
            $canRestoreFromMarker = (
                $markerOrderId > 0 &&
                $markerOrderId === absint($order->get_id()) &&
                !empty($postPaymentMarker['session_token']) &&
                is_email((string) ($postPaymentMarker['login_email'] ?? '')) &&
                function_exists('krepling_new_legacy_checkout_restore_signup_session_from_marker')
            );

            if ($canRestoreFromMarker) {
                krepling_new_legacy_checkout_thankyou_phone_prompt_log('session_restore_attempt', [
                    'order_id' => absint($order->get_id()),
                    'source' => sanitize_key((string) ($postPaymentMarker['source'] ?? '')),
                    'login_email' => sanitize_email((string) ($postPaymentMarker['login_email'] ?? '')),
                    'token_present' => !empty($postPaymentMarker['session_token']),
                ]);

                $restoreResult = krepling_new_legacy_checkout_restore_signup_session_from_marker(
                    $postPaymentMarker,
                    'thankyou_phone_prompt'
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
                    if (function_exists('krepling_wc_session_commit')) {
                        krepling_wc_session_commit();
                    }
                }

                $userDetail = function_exists('krepling_wc_session_user_detail')
                    ? krepling_wc_session_user_detail()
                    : null;
                $token = function_exists('krepling_wc_session_get')
                    ? (string) krepling_wc_session_get('token_info', '')
                    : '';
                $loginEmail = function_exists('krepling_wc_session_login_email')
                    ? sanitize_email((string) krepling_wc_session_login_email())
                    : '';
                $verifiedIdentifierState = function_exists('krepling_wc_session_get')
                    ? krepling_wc_session_get('krepling_verified_smart_identifier', [])
                    : [];
                $verifiedIdentifierType = is_array($verifiedIdentifierState)
                    ? sanitize_key((string) ($verifiedIdentifierState['identifier_type'] ?? $verifiedIdentifierState['type'] ?? ''))
                    : '';

                krepling_new_legacy_checkout_thankyou_phone_prompt_log('session_restore_result', [
                    'order_id' => absint($order->get_id()),
                    'status' => is_array($restoreResult) ? (string) ($restoreResult['status'] ?? '') : '',
                    'method' => is_array($restoreResult) ? (string) ($restoreResult['method'] ?? '') : '',
                    'token_present' => $token !== '',
                    'login_email' => $loginEmail,
                    'user_detail_present' => is_object($userDetail),
                    'has_user_vm' => is_object($userDetail) && isset($userDetail->userVM) && is_object($userDetail->userVM),
                ]);
            }
        }

        if (
            $token === '' ||
            !is_email($loginEmail) ||
            !is_object($userDetail) ||
            !isset($userDetail->userVM) ||
            !is_object($userDetail->userVM)
        ) {
            krepling_new_legacy_checkout_thankyou_phone_prompt_log('gate', [
                'reason' => 'missing_authenticated_session_state',
                'order_id' => absint($order->get_id()),
                'token_present' => $token !== '',
                'login_email' => $loginEmail,
                'user_detail_present' => is_object($userDetail),
                'has_user_vm' => is_object($userDetail) && isset($userDetail->userVM) && is_object($userDetail->userVM),
            ]);
            return null;
        }

        if (
            method_exists($order, 'get_billing_email') &&
            is_email((string) $order->get_billing_email()) &&
            strcasecmp($loginEmail, sanitize_email((string) $order->get_billing_email())) !== 0
        ) {
            krepling_new_legacy_checkout_thankyou_phone_prompt_log('gate', [
                'reason' => 'billing_email_mismatch',
                'order_id' => absint($order->get_id()),
                'login_email' => $loginEmail,
                'billing_email' => sanitize_email((string) $order->get_billing_email()),
            ]);
            return null;
        }

        if (function_exists('krepling_new_legacy_checkout_wallet_summary')) {
            $wallet = krepling_new_legacy_checkout_wallet_summary($userDetail, $loginEmail);
        }

        $phoneNumber = preg_replace('/\D+/', '', (string) ($wallet['phone_number'] ?? ''));
        if ($phoneNumber === '' && isset($userDetail->userVM) && is_object($userDetail->userVM)) {
            $phoneNumber = preg_replace(
                '/\D+/',
                '',
                (string) (($userDetail->userVM->phone ?? '') ?: ($userDetail->userVM->phoneNumber ?? ''))
            );
        }
        $hasPhoneNumber = $phoneNumber !== '';
        $shouldRender = !$hasPhoneNumber;
        $customerId = function_exists('krepling_authenticated_customer_id_from_user_detail')
            ? krepling_authenticated_customer_id_from_user_detail($userDetail, $postPaymentMarker ?? [])
            : '';
        $nativeUserId = function_exists('krepling_authenticated_native_user_id_from_user_detail')
            ? krepling_authenticated_native_user_id_from_user_detail($userDetail, $postPaymentMarker ?? [])
            : '';

        krepling_new_legacy_checkout_thankyou_phone_prompt_log('context', [
            'order_id' => absint($order->get_id()),
            'payment_method' => (string) $order->get_payment_method(),
            'login_email' => $loginEmail,
            'token_info_source' => function_exists('krepling_wc_session_get')
                ? sanitize_text_field((string) krepling_wc_session_get('token_info_source', ''))
                : '',
            'verified_identifier_state' => is_array($verifiedIdentifierState) ? $verifiedIdentifierState : [],
            'verified_identifier_type' => $verifiedIdentifierType,
            'wallet' => $wallet,
            'user_vm' => isset($userDetail->userVM) && is_object($userDetail->userVM)
                ? json_decode(wp_json_encode($userDetail->userVM), true)
                : [],
            'native_user_id_present' => $nativeUserId !== '',
            'customer_id_present' => $customerId !== '',
            'derived_phone_number' => $phoneNumber,
            'has_phone_number' => $hasPhoneNumber,
            'should_render' => $shouldRender,
        ]);

        if (!$shouldRender) {
            krepling_new_legacy_checkout_thankyou_phone_prompt_log('gate', [
                'reason' => 'phone_number_present',
                'order_id' => absint($order->get_id()),
                'derived_phone_number' => $phoneNumber,
            ]);
            return null;
        }

        return [
            'order_id' => absint($order->get_id()),
            'user_id' => absint($userDetail->userVM->userId ?? 0),
            'native_user_id' => $nativeUserId,
            'customer_id' => $customerId,
            'email' => sanitize_email((string) ($wallet['email'] ?? $loginEmail)),
            'phone_country_code' => sanitize_text_field((string) ($wallet['phone_country_code'] ?? '+1')),
            'phone_number' => preg_replace('/\D+/', '', (string) ($wallet['phone_number'] ?? '')),
            'phone_display' => sanitize_text_field((string) ($wallet['phone'] ?? '')),
        ];
    }
}

if (!function_exists('krepling_new_legacy_checkout_enqueue_thankyou_phone_prompt_assets')) {
    function krepling_new_legacy_checkout_enqueue_thankyou_phone_prompt_assets()
    {
        $context = krepling_new_legacy_checkout_get_thankyou_phone_prompt_context();

        if (!$context) {
            krepling_new_legacy_checkout_thankyou_phone_prompt_log('enqueue_skipped', [
                'reason' => 'empty_context',
            ]);
            return;
        }

        krepling_frontend_fonts_enqueue_style();

        wp_enqueue_style(
            'krepling-new-legacy-checkout-intltelinput',
            KREPLING_PLUGIN_URL . krepling_new_legacy_checkout_shared_css_relative_path('intlTelInput.css'),
            [],
            krepling_new_legacy_checkout_asset_version(
                krepling_new_legacy_checkout_shared_css_relative_path('intlTelInput.css')
            )
        );

        wp_enqueue_style(
            'krepling-new-legacy-checkout-thankyou-phone-prompt',
            KREPLING_PLUGIN_URL . 'assets/css/legacy-checkout/components/thankyou-phone-prompt.css',
            ['krepling-fonts', 'krepling-new-legacy-checkout-intltelinput'],
            krepling_new_legacy_checkout_asset_version('assets/css/legacy-checkout/components/thankyou-phone-prompt.css')
        );

        wp_enqueue_script(
            'krepling-new-legacy-checkout-api',
            KREPLING_PLUGIN_URL . 'assets/js/legacy-checkout/api.js',
            ['jquery'],
            krepling_new_legacy_checkout_asset_version('assets/js/legacy-checkout/api.js'),
            true
        );

        wp_enqueue_script(
            'krepling-new-legacy-checkout-analytics',
            KREPLING_PLUGIN_URL . 'assets/js/legacy-checkout/analytics.js',
            ['krepling-new-legacy-checkout-api'],
            krepling_new_legacy_checkout_asset_version('assets/js/legacy-checkout/analytics.js'),
            true
        );

        wp_enqueue_script(
            'krepling-new-legacy-checkout-inputmask',
            KREPLING_PLUGIN_URL . krepling_new_legacy_checkout_shared_js_relative_path('inputmask.bundle.min.js'),
            ['jquery'],
            krepling_new_legacy_checkout_asset_version(
                krepling_new_legacy_checkout_shared_js_relative_path('inputmask.bundle.min.js')
            ),
            true
        );

        wp_enqueue_script(
            'krepling-new-legacy-checkout-utils',
            KREPLING_PLUGIN_URL . krepling_new_legacy_checkout_shared_js_relative_path('utils.js'),
            ['jquery'],
            krepling_new_legacy_checkout_asset_version(
                krepling_new_legacy_checkout_shared_js_relative_path('utils.js')
            ),
            true
        );

        wp_enqueue_script(
            'krepling-new-legacy-checkout-intltelinput',
            KREPLING_PLUGIN_URL . krepling_new_legacy_checkout_shared_js_relative_path('intlTelInput-jquery.min.js'),
            [
                'jquery',
                'krepling-new-legacy-checkout-utils',
            ],
            krepling_new_legacy_checkout_asset_version(
                krepling_new_legacy_checkout_shared_js_relative_path('intlTelInput-jquery.min.js')
            ),
            true
        );

        wp_enqueue_script(
            'krepling-new-legacy-checkout-thankyou-phone-prompt',
            KREPLING_PLUGIN_URL . 'assets/js/legacy-checkout/thankyou-phone-prompt.js',
            [
                'krepling-new-legacy-checkout-api',
                'krepling-new-legacy-checkout-analytics',
                'krepling-new-legacy-checkout-inputmask',
                'krepling-new-legacy-checkout-intltelinput',
            ],
            krepling_new_legacy_checkout_asset_version('assets/js/legacy-checkout/thankyou-phone-prompt.js'),
            true
        );

        if (function_exists('krepling_get_frontend_script_data')) {
            wp_add_inline_script(
                'krepling-new-legacy-checkout-api',
                'window.kreplingNewLegacyConfig = ' . wp_json_encode(krepling_get_frontend_script_data()) . ';',
                'before'
            );
        }

        wp_add_inline_script(
            'krepling-new-legacy-checkout-thankyou-phone-prompt',
            'window.kreplingThankYouPhonePromptConfig = ' . wp_json_encode($context) . ';',
            'before'
        );

        krepling_new_legacy_checkout_thankyou_phone_prompt_log('assets_enqueued', [
            'order_id' => absint($context['order_id'] ?? 0),
        ]);
    }

    add_action('wp_enqueue_scripts', 'krepling_new_legacy_checkout_enqueue_thankyou_phone_prompt_assets', 41);
}

if (!function_exists('krepling_new_legacy_checkout_thankyou_phone_prompt_mark_rendered')) {
    function krepling_new_legacy_checkout_thankyou_phone_prompt_mark_rendered($mark = true)
    {
        static $rendered = false;

        if ($mark !== null) {
            $rendered = (bool) $mark;
        }

        return $rendered;
    }
}

if (!function_exists('krepling_new_legacy_checkout_render_thankyou_phone_prompt_markup')) {
    function krepling_new_legacy_checkout_render_thankyou_phone_prompt_markup(array $context, $source = '')
    {
        $templatePath = KREPLING_PLUGIN_DIR . 'inc/legacy-checkout/templates/thankyou-phone-prompt.php';

        if (!file_exists($templatePath)) {
            krepling_new_legacy_checkout_thankyou_phone_prompt_log('render_skipped', [
                'order_id' => absint($context['order_id'] ?? 0),
                'has_context' => true,
                'template_exists' => false,
                'source' => sanitize_key((string) $source),
            ]);
            return;
        }

        if (krepling_new_legacy_checkout_thankyou_phone_prompt_mark_rendered(null)) {
            krepling_new_legacy_checkout_thankyou_phone_prompt_log('render_skipped', [
                'order_id' => absint($context['order_id'] ?? 0),
                'has_context' => true,
                'template_exists' => true,
                'source' => sanitize_key((string) $source),
                'reason' => 'already_rendered',
            ]);
            return;
        }

        krepling_new_legacy_checkout_thankyou_phone_prompt_mark_rendered(true);
        krepling_new_legacy_checkout_thankyou_phone_prompt_log('rendered', [
            'order_id' => absint($context['order_id'] ?? 0),
            'source' => sanitize_key((string) $source),
        ]);
        include $templatePath;
    }
}

if (!function_exists('krepling_new_legacy_checkout_render_thankyou_phone_prompt')) {
    function krepling_new_legacy_checkout_render_thankyou_phone_prompt($orderId)
    {
        $context = krepling_new_legacy_checkout_get_thankyou_phone_prompt_context($orderId);

        if (!$context) {
            krepling_new_legacy_checkout_thankyou_phone_prompt_log('render_skipped', [
                'order_id' => absint($orderId),
                'has_context' => false,
                'template_exists' => file_exists(KREPLING_PLUGIN_DIR . 'inc/legacy-checkout/templates/thankyou-phone-prompt.php'),
                'source' => 'woocommerce_thankyou',
            ]);
            return;
        }

        krepling_new_legacy_checkout_render_thankyou_phone_prompt_markup($context, 'woocommerce_thankyou');
    }

    add_action('woocommerce_thankyou', 'krepling_new_legacy_checkout_render_thankyou_phone_prompt', 25);
}

if (!function_exists('krepling_new_legacy_checkout_render_thankyou_phone_prompt_footer_fallback')) {
    function krepling_new_legacy_checkout_render_thankyou_phone_prompt_footer_fallback()
    {
        $context = krepling_new_legacy_checkout_get_thankyou_phone_prompt_context();

        if (!$context) {
            krepling_new_legacy_checkout_thankyou_phone_prompt_log('render_skipped', [
                'order_id' => 0,
                'has_context' => false,
                'template_exists' => file_exists(KREPLING_PLUGIN_DIR . 'inc/legacy-checkout/templates/thankyou-phone-prompt.php'),
                'source' => 'wp_footer',
            ]);
            return;
        }

        krepling_new_legacy_checkout_render_thankyou_phone_prompt_markup($context, 'wp_footer');
    }

    add_action('wp_footer', 'krepling_new_legacy_checkout_render_thankyou_phone_prompt_footer_fallback', 5);
}
