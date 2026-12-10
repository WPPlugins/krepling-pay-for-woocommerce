<?php

defined('ABSPATH') || exit;

if (!function_exists('krepling_subscriptions_is_active')) {
    function krepling_subscriptions_is_active()
    {
        return class_exists('WC_Subscriptions') || function_exists('wcs_order_contains_subscription');
    }
}

if (!function_exists('krepling_subscriptions_debug_renewal_override_enabled')) {
    function krepling_subscriptions_debug_renewal_override_enabled()
    {
        if (!krepling_subscriptions_is_active()) {
            return false;
        }

        if (defined('KREPLING_SUBSCRIPTIONS_ENABLE_DEBUG_RENEWAL_OVERRIDE')) {
            return (bool) KREPLING_SUBSCRIPTIONS_ENABLE_DEBUG_RENEWAL_OVERRIDE;
        }

        if (function_exists('wp_get_environment_type') && wp_get_environment_type() !== 'production') {
            return true;
        }

        return (bool) apply_filters(
            'krepling_subscriptions_enable_debug_renewal_override',
            false
        );
    }
}

if (!function_exists('krepling_get_gateway_supports')) {
    function krepling_get_gateway_supports()
    {
        // 'refunds': WooCommerce → Refund via Krepling (inc/refunds.php).
        // 'add_payment_method': My account → Payment methods → Add payment method with the secure
        // card fields (inc/account-payment-methods.php).
        $supports = ['products', 'refunds', 'add_payment_method'];

        if (!krepling_subscriptions_is_active()) {
            return $supports;
        }

        return array_values(array_unique(array_merge(
            $supports,
            [
                'subscriptions',
                'subscription_cancellation',
                'subscription_suspension',
                'subscription_reactivation',
                'subscription_amount_changes',
                'subscription_date_changes',
                'subscription_payment_method_change',
                'subscription_payment_method_change_customer',
                'subscription_payment_method_change_admin',
                'multiple_subscriptions',
            ]
        )));
    }
}

if (!function_exists('krepling_get_block_gateway_supports')) {
    function krepling_get_block_gateway_supports(array $supports)
    {
        if (
            function_exists('krepling_apple_pay_subscriptions_enabled') &&
            krepling_apple_pay_subscriptions_enabled()
        ) {
            return array_values(array_diff($supports, ['gateway_scheduled_payments']));
        }

        $unsupported = [
            'subscriptions',
            'subscription_cancellation',
            'subscription_suspension',
            'subscription_reactivation',
            'subscription_amount_changes',
            'subscription_date_changes',
            'subscription_payment_method_change',
            'subscription_payment_method_change_customer',
            'subscription_payment_method_change_admin',
            'multiple_subscriptions',
            'gateway_scheduled_payments',
        ];

        $supports = array_values(array_diff($supports, $unsupported));

        if (empty($supports)) {
            $supports = ['products'];
        }

        return $supports;
    }
}

if (!function_exists('krepling_subscriptions_post_value')) {
    function krepling_subscriptions_post_value($key, $default = '')
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Shared sanitized accessor used by handlers that verify nonces before processing.
        if (!isset($_POST[$key]) || is_array($_POST[$key])) {
            return $default;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Shared sanitized accessor used by handlers that verify nonces before processing.
        return trim(sanitize_text_field(wp_unslash((string) $_POST[$key])));
    }
}

if (!function_exists('krepling_subscriptions_post_email')) {
    function krepling_subscriptions_post_email($key, $default = '')
    {
        return sanitize_email((string) krepling_subscriptions_post_value($key, $default));
    }
}

if (!function_exists('krepling_subscriptions_post_digits')) {
    function krepling_subscriptions_post_digits($key, $default = '')
    {
        return preg_replace('/\D+/', '', (string) krepling_subscriptions_post_value($key, $default));
    }
}

if (!function_exists('krepling_subscriptions_post_absint')) {
    function krepling_subscriptions_post_absint($key, $default = 0)
    {
        return absint((string) krepling_subscriptions_post_value($key, (string) $default));
    }
}

if (!function_exists('krepling_subscriptions_change_payment_notice_query_arg')) {
    function krepling_subscriptions_change_payment_notice_query_arg()
    {
        return 'krepling_payment_method_updated';
    }
}

if (!function_exists('krepling_subscriptions_get_change_payment_redirect_url')) {
    function krepling_subscriptions_get_change_payment_redirect_url(WC_Order $order)
    {
        $redirectUrl = method_exists($order, 'get_view_order_url')
            ? $order->get_view_order_url()
            : wc_get_account_endpoint_url('subscriptions');

        return add_query_arg(
            krepling_subscriptions_change_payment_notice_query_arg(),
            '1',
            $redirectUrl
        );
    }
}

if (!function_exists('krepling_subscriptions_maybe_show_change_payment_success_notice')) {
    function krepling_subscriptions_maybe_show_change_payment_success_notice()
    {
        if (is_admin() || wp_doing_ajax()) {
            return;
        }

        $queryArg = krepling_subscriptions_change_payment_notice_query_arg();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only success flag from our own redirect URL.
        if (!isset($_GET[$queryArg]) || is_array($_GET[$queryArg])) {
            return;
        }

        if (function_exists('is_account_page') && !is_account_page()) {
            return;
        }

        $requestMethod = isset($_SERVER['REQUEST_METHOD']) && !is_array($_SERVER['REQUEST_METHOD'])
            ? strtoupper(sanitize_text_field(wp_unslash((string) $_SERVER['REQUEST_METHOD'])))
            : '';
        if ($requestMethod !== '' && $requestMethod !== 'GET') {
            return;
        }

        wc_add_notice(
            __('Subscription payment method updated successfully.', 'krepling-pay-for-woocommerce'),
            'success'
        );

        wp_safe_redirect(remove_query_arg($queryArg));
        exit;
    }
}

if (!function_exists('krepling_subscriptions_debug_log')) {
    function krepling_subscriptions_debug_log($label, $data = null)
    {
        if (!function_exists('krepling_debug_enabled') || !krepling_debug_enabled()) {
            return;
        }

        $encoded = function_exists('krepling_debug_build_log_suffix')
            ? krepling_debug_build_log_suffix($data)
            : (is_scalar($data) ? (string) $data : wp_json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        // TODO: remove subscription checkout debug logging after the subscription implementation is stable.
        krepling_log_debug_message(
            '[KREPLING SUBSCRIPTIONS DEBUG] ' . $label . ($encoded !== '' ? ' => ' . $encoded : '')
        );
    }
}

if (!function_exists('krepling_subscriptions_transport_debug_sanitize_scalar')) {
    function krepling_subscriptions_transport_debug_sanitize_scalar($key, $value)
    {
        if (!is_scalar($value) && $value !== null) {
            return $value;
        }

        $stringValue = (string) $value;
        $lowerKey = strtolower((string) $key);

        if (strpos($lowerKey, 'authorization') !== false) {
            return '***redacted***';
        }

        if (
            strpos($lowerKey, 'cardnumber') !== false ||
            strpos($lowerKey, 'card_number') !== false
        ) {
            $digits = preg_replace('/\D+/', '', $stringValue);

            return sprintf(
                '***redacted*** [len:%d last4:%s]',
                strlen($digits),
                $digits !== '' && strlen($digits) >= 4 ? substr($digits, -4) : 'none'
            );
        }

        if (strpos($lowerKey, 'cvv') !== false) {
            $digits = preg_replace('/\D+/', '', $stringValue);

            return sprintf(
                '***redacted*** [len:%d]',
                strlen($digits)
            );
        }

        if (
            strpos($lowerKey, 'secret') !== false ||
            strpos($lowerKey, 'token') !== false ||
            strpos($lowerKey, 'password') !== false
        ) {
            return '***redacted***';
        }

        return $value;
    }
}

if (!function_exists('krepling_subscriptions_transport_debug_sanitize')) {
    function krepling_subscriptions_transport_debug_sanitize($data, $key = '')
    {
        if (is_array($data)) {
            $sanitized = [];

            foreach ($data as $childKey => $childValue) {
                $sanitized[$childKey] = krepling_subscriptions_transport_debug_sanitize(
                    $childValue,
                    is_scalar($childKey) ? (string) $childKey : ''
                );
            }

            return $sanitized;
        }

        if (is_object($data)) {
            return krepling_subscriptions_transport_debug_sanitize((array) $data, $key);
        }

        return krepling_subscriptions_transport_debug_sanitize_scalar($key, $data);
    }
}

if (!function_exists('krepling_subscriptions_transport_debug_log')) {
    function krepling_subscriptions_transport_debug_log($label, $data = null)
    {
        if (!function_exists('krepling_debug_enabled') || !krepling_debug_enabled()) {
            return;
        }

        if (is_array($data) || is_object($data)) {
            $data = krepling_subscriptions_transport_debug_sanitize($data);
            $encoded = wp_json_encode(
                $data,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            );
        } else {
            $encoded = (string) krepling_subscriptions_transport_debug_sanitize($data);
        }

        // TODO: remove verbose subscription API transport logging after the staging subscription integration is stable.
        krepling_log_debug_message(
            '[KREPLING SUBSCRIPTIONS TRANSPORT DEBUG] ' . $label . ($encoded !== '' ? ' => ' . $encoded : '')
        );
    }
}

if (!function_exists('krepling_subscriptions_emit_transport_debug_event')) {
    function krepling_subscriptions_emit_transport_debug_event($event, array $context)
    {
        $event = sanitize_key((string) $event);
        if ($event === '') {
            return;
        }

        // TODO: remove subscription transport debug hooks after the staging subscription integration is stable.
        do_action('krepling_subscriptions_transport_debug_event', $event, $context);
        // TODO: remove subscription transport debug hooks after the staging subscription integration is stable.
        do_action('krepling_subscriptions_transport_debug_event_' . $event, $context);
    }
}

if (!function_exists('krepling_subscriptions_debug_http_body')) {
    function krepling_subscriptions_debug_http_body($body, $limit = 4000)
    {
        if (is_array($body) || is_object($body)) {
            $body = wp_json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        $body = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags((string) $body)));
        $limit = absint($limit);

        if ($body === '' || $limit < 1) {
            return '';
        }

        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            if (mb_strlen($body) > $limit) {
                return sanitize_text_field(mb_substr($body, 0, $limit - 3) . '...');
            }

            return sanitize_text_field($body);
        }

        if (strlen($body) > $limit) {
            return sanitize_text_field(substr($body, 0, $limit - 3) . '...');
        }

        return sanitize_text_field($body);
    }
}

if (!function_exists('krepling_subscriptions_extract_api_response_headers')) {
    function krepling_subscriptions_extract_api_response_headers($headers)
    {
        if (!is_object($headers) && !is_array($headers)) {
            return [];
        }

        $selectedHeaders = [];

        foreach ([
            'content-type',
            'x-request-id',
            'request-id',
            'x-correlation-id',
            'correlation-id',
            'trace-id',
            'x-trace-id',
        ] as $key) {
            $value = wp_remote_retrieve_header(['headers' => $headers], $key);
            $value = is_scalar($value) ? trim((string) $value) : '';

            if ($value !== '') {
                $selectedHeaders[$key] = sanitize_text_field($value);
            }
        }

        return $selectedHeaders;
    }
}

if (!function_exists('krepling_subscriptions_clear_last_api_failure')) {
    function krepling_subscriptions_clear_last_api_failure()
    {
        $GLOBALS['krepling_subscriptions_last_api_failure'] = null;
    }
}

if (!function_exists('krepling_subscriptions_set_last_api_failure')) {
    function krepling_subscriptions_set_last_api_failure(array $context)
    {
        $GLOBALS['krepling_subscriptions_last_api_failure'] = $context;
    }
}

if (!function_exists('krepling_subscriptions_get_last_api_failure')) {
    function krepling_subscriptions_get_last_api_failure()
    {
        $context = $GLOBALS['krepling_subscriptions_last_api_failure'] ?? null;

        return is_array($context) ? $context : [];
    }
}

if (!function_exists('krepling_subscriptions_build_api_failure_order_note')) {
    function krepling_subscriptions_build_api_failure_order_note($prefix, $fallbackMessage = '')
    {
        $prefix = trim((string) $prefix);
        $fallbackMessage = trim((string) $fallbackMessage);
        $context = krepling_subscriptions_get_last_api_failure();
        $parts = [];

        if ($prefix !== '') {
            $parts[] = $prefix;
        }

        $message = trim((string) ($context['message'] ?? ''));
        if ($message === '') {
            $message = $fallbackMessage;
        }

        if ($message !== '') {
            $parts[] = $message;
        }

        $endpoint = trim((string) ($context['endpoint'] ?? ''));
        if ($endpoint !== '') {
            $parts[] = 'endpoint: ' . $endpoint;
        }

        $httpStatus = absint($context['http_status'] ?? 0);
        if ($httpStatus > 0) {
            $parts[] = 'http: ' . $httpStatus;
        }

        $detail = $context['detail'] ?? '';
        if (is_array($detail) || is_object($detail)) {
            $detail = krepling_subscriptions_response_detail_message($detail);
        } else {
            $detail = trim(wp_strip_all_tags((string) $detail));
        }

        if ($detail !== '' && $detail !== $message) {
            $parts[] = 'detail: ' . $detail;
        }

        $errorCode = sanitize_key((string) ($context['error_code'] ?? ''));
        if ($errorCode !== '') {
            $parts[] = 'error_code: ' . $errorCode;
        }

        $requestId = sanitize_text_field((string) ($context['request_id'] ?? ''));
        if ($requestId !== '') {
            $parts[] = 'request_id: ' . $requestId;
        }

        $rawBody = trim(wp_strip_all_tags((string) ($context['raw_body'] ?? '')));
        if ($rawBody !== '' && $rawBody !== $message && $rawBody !== $detail) {
            $parts[] = 'raw: ' . $rawBody;
        }

        $requestSummary = $context['request_summary'] ?? [];
        if (is_array($requestSummary) && !empty($requestSummary)) {
            $summaryParts = [];

            foreach ([
                'has_customer_id',
                'has_payment_method_id',
                'has_payment_method',
                'has_new_payment_method',
                'has_billing_address',
            ] as $booleanKey) {
                if (!array_key_exists($booleanKey, $requestSummary)) {
                    continue;
                }

                $summaryParts[] = $booleanKey . '=' . (!empty($requestSummary[$booleanKey]) ? 'yes' : 'no');
            }

            foreach ([
                'customer_keys',
                'payment_method_keys',
                'new_payment_method_keys',
                'billing_address_keys',
                'woo_keys',
            ] as $listKey) {
                if (empty($requestSummary[$listKey]) || !is_array($requestSummary[$listKey])) {
                    continue;
                }

                $summaryParts[] = $listKey . '=' . implode(
                    ',',
                    array_map(
                        static function ($value) {
                            return sanitize_key((string) $value);
                        },
                        $requestSummary[$listKey]
                    )
                );
            }

            if (!empty($summaryParts)) {
                $parts[] = 'request: ' . implode('; ', $summaryParts);
            }
        }

        $debugContext = $context['debug_context'] ?? [];
        $debugSummary = is_array($debugContext)
            ? krepling_subscriptions_format_debug_context($debugContext)
            : '';
        if ($debugSummary !== '') {
            $parts[] = 'debug: ' . $debugSummary;
        }

        return sanitize_text_field(implode(' | ', $parts));
    }
}

if (!function_exists('krepling_subscriptions_debug_identifier_summary')) {
    function krepling_subscriptions_debug_identifier_summary($value)
    {
        $value = trim((string) $value);

        if ($value === '') {
            return 'none';
        }

        if (krepling_subscriptions_is_uuid($value)) {
            return 'uuid:' . substr($value, 0, 8);
        }

        $suffix = strlen($value) > 4 ? substr($value, -4) : $value;

        return 'legacy:' . $suffix . ':len' . strlen($value);
    }
}

if (!function_exists('krepling_subscriptions_debug_meta_summary')) {
    function krepling_subscriptions_debug_meta_summary(array $meta)
    {
        $meta = krepling_subscriptions_normalize_payment_identifiers($meta);

        return [
            'token_id' => absint($meta['wc_payment_token_id'] ?? 0),
            'has_customer_id' => !empty($meta['customer_id']) ? 'yes' : 'no',
            'payment_method_id' => krepling_subscriptions_debug_identifier_summary($meta['payment_method_id'] ?? ''),
            'card_id' => krepling_subscriptions_debug_identifier_summary($meta['card_id'] ?? ''),
            'brand' => sanitize_key((string) ($meta['card_brand'] ?? $meta['card_type'] ?? '')),
            'last4' => sanitize_text_field((string) ($meta['card_last4'] ?? '')),
            'expiry' => sanitize_text_field((string) ($meta['card_expiry'] ?? '')),
            'source' => sanitize_key((string) ($meta['payment_source'] ?? '')),
            'fingerprint' => sanitize_text_field((string) krepling_subscriptions_meta_card_fingerprint($meta)),
        ];
    }
}

if (!function_exists('krepling_subscriptions_format_debug_context')) {
    function krepling_subscriptions_format_debug_context(array $context)
    {
        $parts = [];

        foreach ($context as $key => $value) {
            $key = sanitize_key((string) $key);

            if ($key === '') {
                continue;
            }

            if (is_array($value)) {
                $childParts = [];

                foreach ($value as $childKey => $childValue) {
                    if (is_array($childValue) || is_object($childValue)) {
                        continue;
                    }

                    $childParts[] = sanitize_key((string) $childKey) . '=' . sanitize_text_field((string) $childValue);
                }

                if (!empty($childParts)) {
                    $parts[] = $key . '{' . implode(',', $childParts) . '}';
                }

                continue;
            }

            if (is_bool($value)) {
                $value = $value ? 'yes' : 'no';
            }

            if (!is_scalar($value)) {
                continue;
            }

            $parts[] = $key . '=' . sanitize_text_field((string) $value);
        }

        return implode('; ', $parts);
    }
}

if (!function_exists('krepling_subscriptions_with_request_data')) {
    function krepling_subscriptions_with_request_data(array $requestData, callable $callback)
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Temporary request shim for internal normalized payment processing.
        $originalPost = $_POST;

        foreach ($requestData as $key => $value) {
            if (is_scalar($value)) {
                $_POST[$key] = (string) $value;
            }
        }

        try {
            return $callback();
        } finally {
            $_POST = $originalPost;
        }
    }
}
