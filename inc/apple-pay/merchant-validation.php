<?php

defined('ABSPATH') || exit;

if (!function_exists('krepling_extract_service_error_message')) {
    function krepling_extract_service_error_message($payload, $fallback)
    {
        if (is_array($payload)) {
            foreach (['message', 'detail', 'error'] as $key) {
                if (!empty($payload[$key]) && is_string($payload[$key])) {
                    return $payload[$key];
                }
            }
        }

        if (is_string($payload) && trim($payload) !== '') {
            return trim($payload);
        }

        return $fallback;
    }
}

if (!function_exists('krepling_request_apple_pay_merchant_session')) {
    function krepling_request_apple_pay_merchant_session($validation_url)
    {
        if (!krepling_is_apple_pay_merchant_validation_ready()) {
            return new WP_Error(
                'krepling_apple_pay_session_unavailable',
                __('Apple Pay merchant validation is not configured yet. Add your merchant credentials before using the native Apple Pay button.', 'krepling-pay-for-woocommerce'),
                ['status' => 501]
            );
        }

        if (!krepling_is_valid_apple_pay_validation_url($validation_url)) {
            return new WP_Error(
                'krepling_apple_pay_invalid_validation_url',
                __('Apple Pay returned an invalid merchant validation URL.', 'krepling-pay-for-woocommerce'),
                ['status' => 400]
            );
        }

        $initiative_context = krepling_get_apple_pay_initiative_context();

        if ($initiative_context === '') {
            return new WP_Error(
                'krepling_apple_pay_missing_initiative_context',
                __('Unable to determine the Apple Pay merchant domain for this store.', 'krepling-pay-for-woocommerce'),
                ['status' => 500]
            );
        }

        // Mirror the script flow: use the merchant Bearer token, then request the
        // Apple Pay merchant session from krepling-services.
        $response = krepling_services_json_request(
            'POST',
            '/apple-pay/merchant-session',
            [
                'validation_url' => $validation_url,
                'initiative_context' => $initiative_context,
                'display_name' => krepling_get_apple_pay_display_name(),
            ],
            true
        );

        if (is_wp_error($response)) {
            return new WP_Error(
                'krepling_apple_pay_session_request_failed',
                $response->get_error_message(),
                ['status' => 502]
            );
        }

        $status_code = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $decoded = json_decode($body, true);
        $now_ms = (int) round(microtime(true) * 1000);

        if (function_exists('krepling_wc_block_debug_log')) {
            krepling_wc_block_debug_log('applePay merchant-session response_code', $status_code);
        }

        if (function_exists('krepling_wc_block_debug_log')) {
            krepling_wc_block_debug_log('applePay merchant-session response_code', $status_code);
        }

        if ($status_code >= 400) {
            // krepling-services answers 500 "APPLE_PAY_… is not configured" when the
            // platform's Apple Pay merchant identity isn't set up for this
            // environment. Remember that so the button stays hidden (an hour,
            // then it is tried again) rather than failing for every shopper.
            $detail = is_array($decoded) && isset($decoded['detail']) && is_string($decoded['detail']) ? $decoded['detail'] : '';
            if ($status_code >= 500 && preg_match('/^APPLE_PAY_[A-Z0-9_]+ (is not configured|does not point to a readable file)/', $detail)) {
                set_transient('krepling_apple_pay_backend_unconfigured', $detail, HOUR_IN_SECONDS);
            }

            return new WP_Error(
                'krepling_apple_pay_session_failed',
                krepling_extract_service_error_message(
                    $decoded ?: $body,
                    __('Apple Pay merchant validation failed. Please try again or use another payment method.', 'krepling-pay-for-woocommerce')
                ),
                [
                    'status' => $status_code ?: 502,
                    'body' => $decoded ?: $body,
                ]
            );
        }

        if (function_exists('krepling_wc_block_debug_log') && is_array($decoded)) {
            $expires_at = isset($decoded['expiresAt']) ? (int) $decoded['expiresAt'] : 0;
            $remaining_ms = $expires_at > 0 ? $expires_at - $now_ms : null;
            krepling_wc_block_debug_log('applePay merchant-session timing', [
                'epochTimestamp' => isset($decoded['epochTimestamp']) ? (int) $decoded['epochTimestamp'] : 0,
                'expiresAt' => $expires_at,
                'now' => $now_ms,
                'remaining_ms' => $remaining_ms,
            ]);

            if ($remaining_ms !== null && $remaining_ms <= 0) {
                krepling_wc_block_debug_log('applePay payment-code-expired', [
                    'expiresAt' => $expires_at,
                    'now' => $now_ms,
                    'remaining_ms' => $remaining_ms,
                    'forced' => false,
                ]);
            } elseif ($remaining_ms !== null && $remaining_ms <= 5000) {
                krepling_wc_block_debug_log('applePay payment-code-expiring-soon', [
                    'expiresAt' => $expires_at,
                    'now' => $now_ms,
                    'remaining_ms' => $remaining_ms,
                ]);
            }
        }

        if (krepling_debug_force_apple_pay_payment_code_expired() && function_exists('krepling_wc_block_debug_log')) {
            krepling_wc_block_debug_log('applePay payment-code-expired', [
                'expiresAt' => is_array($decoded) && isset($decoded['expiresAt']) ? (int) $decoded['expiresAt'] : 0,
                'now' => $now_ms,
                'remaining_ms' => 0,
                'forced' => true,
            ]);
            krepling_wc_block_debug_log('applePay payment-code-expiry-test-enabled', true);
        }

        if (!is_array($decoded) || empty($decoded['merchantSessionIdentifier'])) {
            return new WP_Error(
                'krepling_apple_pay_invalid_session_response',
                __('Apple Pay merchant validation returned an invalid session.', 'krepling-pay-for-woocommerce'),
                [
                    'status' => 502,
                    'body' => $decoded ?: $body,
                ]
            );
        }

        $raw_merchant_session_dump_path = krepling_dump_raw_apple_pay_merchant_session($decoded);
        if ($raw_merchant_session_dump_path !== '' && function_exists('krepling_wc_block_debug_log')) {
            krepling_wc_block_debug_log(
                'applePay merchant-session raw response dump path',
                $raw_merchant_session_dump_path
            );
        }

        return $decoded;
    }
}

