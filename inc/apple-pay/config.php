<?php

defined('ABSPATH') || exit;

if (!function_exists('krepling_is_apple_pay_frontend_available')) {
    function krepling_is_apple_pay_frontend_available()
    {
        $settings = get_option('woocommerce_krepling_settings', []);

        if (($settings['enabled'] ?? 'no') !== 'yes') {
            return false;
        }

        if (!krepling_is_express_checkout_enabled()) {
            return false;
        }

        return krepling_is_apple_pay_merchant_validation_ready();
    }
}

if (!function_exists('krepling_get_apple_pay_country_code')) {
    function krepling_get_apple_pay_country_code()
    {
        $country = '';

        if (function_exists('wc_get_base_location')) {
            $location = wc_get_base_location();
            $country = isset($location['country']) ? strtoupper((string) $location['country']) : '';
        }

        return preg_match('/^[A-Z]{2}$/', $country) ? $country : 'CA';
    }
}

if (!function_exists('krepling_get_apple_pay_locale')) {
    function krepling_get_apple_pay_locale()
    {
        $locale = function_exists('determine_locale') ? (string) determine_locale() : 'en_US';
        $locale = str_replace('_', '-', trim($locale));

        return $locale !== '' ? $locale : 'en-US';
    }
}

if (!function_exists('krepling_apple_pay_debug_log')) {
    function krepling_apple_pay_debug_log($label, $data = null)
    {
        if (!function_exists('krepling_debug_enabled') || !krepling_debug_enabled()) {
            return;
        }

        $encoded = function_exists('krepling_debug_build_log_suffix')
            ? krepling_debug_build_log_suffix($data)
            : (is_scalar($data) ? (string) $data : wp_json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        // TODO: remove Apple Pay subscription debug logging after the recurring subscription rollout is stable.
        krepling_log_debug_message(
            '[KREPLING APPLE PAY DEBUG] ' . $label . ($encoded !== '' ? ' => ' . $encoded : '')
        );
    }
}

if (!function_exists('krepling_apple_pay_subscriptions_enabled')) {
    function krepling_apple_pay_subscriptions_enabled()
    {
        if (
            !function_exists('krepling_subscriptions_is_active') ||
            !krepling_subscriptions_is_active()
        ) {
            return false;
        }

        if (defined('KREPLING_APPLE_PAY_SUBSCRIPTIONS_ENABLED')) {
            return (bool) KREPLING_APPLE_PAY_SUBSCRIPTIONS_ENABLED;
        }

        $value = getenv('KREPLING_APPLE_PAY_SUBSCRIPTIONS_ENABLED');
        if (is_string($value) && trim($value) !== '') {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
        }

        $settings = get_option('woocommerce_krepling_settings', []);
        $defaultEnabled = (($settings['enabled'] ?? 'no') === 'yes');

        if (function_exists('krepling_is_express_checkout_enabled')) {
            $defaultEnabled = $defaultEnabled && krepling_is_express_checkout_enabled();
        }

        return (bool) apply_filters(
            'krepling_apple_pay_subscriptions_enabled',
            $defaultEnabled
        );
    }
}

if (!function_exists('krepling_get_apple_pay_subscription_management_url')) {
    function krepling_get_apple_pay_subscription_management_url()
    {
        if (function_exists('wc_get_account_endpoint_url')) {
            return esc_url_raw((string) wc_get_account_endpoint_url('subscriptions'));
        }

        return esc_url_raw(home_url('/my-account/subscriptions/'));
    }
}

if (!function_exists('krepling_get_apple_pay_token_notification_url')) {
    function krepling_get_apple_pay_token_notification_url()
    {
        $configured = '';

        if (defined('KREPLING_APPLE_PAY_TOKEN_NOTIFICATION_URL')) {
            $configured = (string) KREPLING_APPLE_PAY_TOKEN_NOTIFICATION_URL;
        }

        if ($configured === '') {
            $configured = (string) getenv('KREPLING_APPLE_PAY_TOKEN_NOTIFICATION_URL');
        }

        $configured = (string) apply_filters(
            'krepling_apple_pay_token_notification_url',
            $configured
        );

        return $configured !== '' ? esc_url_raw($configured) : '';
    }
}

if (!function_exists('krepling_apple_pay_format_recurring_date')) {
    function krepling_apple_pay_format_recurring_date($date_string)
    {
        $timestamp = is_string($date_string) && $date_string !== ''
            ? strtotime($date_string)
            : false;

        if (!$timestamp) {
            return '';
        }

        return gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }
}

if (!function_exists('krepling_apple_pay_get_subscription_interval_phrase')) {
    function krepling_apple_pay_get_subscription_interval_phrase($period, $interval = 1)
    {
        $period = sanitize_key((string) $period);
        $interval = max(1, absint($interval));

        $singular = [
            'day' => __('day', 'krepling-pay-for-woocommerce'),
            'week' => __('week', 'krepling-pay-for-woocommerce'),
            'month' => __('month', 'krepling-pay-for-woocommerce'),
            'year' => __('year', 'krepling-pay-for-woocommerce'),
        ];

        $plural = [
            'day' => __('days', 'krepling-pay-for-woocommerce'),
            'week' => __('weeks', 'krepling-pay-for-woocommerce'),
            'month' => __('months', 'krepling-pay-for-woocommerce'),
            'year' => __('years', 'krepling-pay-for-woocommerce'),
        ];

        if (!isset($singular[$period])) {
            $period = 'month';
        }

        if ($interval === 1) {
            return sprintf(
                /* translators: %s: recurring billing period, e.g. "month". */
                __('every %s', 'krepling-pay-for-woocommerce'),
                $singular[$period]
            );
        }

        return sprintf(
            /* translators: 1: recurring interval count, 2: plural billing period, e.g. "months". */
            __('every %1$d %2$s', 'krepling-pay-for-woocommerce'),
            $interval,
            $plural[$period]
        );
    }
}

if (!function_exists('krepling_apple_pay_build_subscription_billing_agreement')) {
    function krepling_apple_pay_build_subscription_billing_agreement(
        $label,
        $amount_display,
        $interval_phrase,
        $start_date_label = '',
        $has_trial = false
    ) {
        $label = sanitize_text_field((string) $label);
        $amount_display = sanitize_text_field((string) $amount_display);
        $interval_phrase = sanitize_text_field((string) $interval_phrase);
        $start_date_label = sanitize_text_field((string) $start_date_label);

        if ($has_trial && $start_date_label !== '') {
            return sprintf(
                /* translators: 1: subscription label, 2: recurring amount, 3: recurring interval phrase, 4: first renewal date. */
                __(
                    'After the trial, %1$s renews at %2$s %3$s starting %4$s until canceled. Manage this subscription in My Account > Subscriptions.',
                    'krepling-pay-for-woocommerce'
                ),
                $label,
                $amount_display,
                $interval_phrase,
                $start_date_label
            );
        }

        if ($start_date_label !== '') {
            return sprintf(
                /* translators: 1: subscription label, 2: recurring amount, 3: recurring interval phrase, 4: first renewal date. */
                __(
                    '%1$s renews at %2$s %3$s starting %4$s until canceled. Manage this subscription in My Account > Subscriptions.',
                    'krepling-pay-for-woocommerce'
                ),
                $label,
                $amount_display,
                $interval_phrase,
                $start_date_label
            );
        }

        return sprintf(
            /* translators: 1: subscription label, 2: recurring amount, 3: recurring interval phrase. */
            __(
                '%1$s renews at %2$s %3$s until canceled. Manage this subscription in My Account > Subscriptions.',
                'krepling-pay-for-woocommerce'
            ),
            $label,
            $amount_display,
            $interval_phrase
        );
    }
}

if (!function_exists('krepling_debug_force_apple_pay_payment_code_expired')) {
    function krepling_debug_force_apple_pay_payment_code_expired()
    {
        if (defined('KREPLING_DEBUG_APPLE_PAY_FORCE_PAYMENT_CODE_EXPIRED')) {
            return (bool) KREPLING_DEBUG_APPLE_PAY_FORCE_PAYMENT_CODE_EXPIRED;
        }

        $value = getenv('KREPLING_DEBUG_APPLE_PAY_FORCE_PAYMENT_CODE_EXPIRED');
        if (is_string($value) && trim($value) !== '') {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
        }

        return (bool) apply_filters(
            'krepling_debug_force_apple_pay_payment_code_expired',
            false
        );
    }
}

if (!function_exists('krepling_debug_capture_apple_pay_payment_only_enabled')) {
    function krepling_debug_capture_apple_pay_payment_only_enabled()
    {
        if (defined('KREPLING_DEBUG_APPLE_PAY_CAPTURE_ONLY')) {
            return (bool) KREPLING_DEBUG_APPLE_PAY_CAPTURE_ONLY;
        }

        $value = getenv('KREPLING_DEBUG_APPLE_PAY_CAPTURE_ONLY');
        if (is_string($value) && trim($value) !== '') {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
        }

        return (bool) apply_filters(
            'krepling_debug_apple_pay_capture_only',
            false
        );
    }
}

if (!function_exists('krepling_get_apple_pay_supported_networks')) {
    function krepling_get_apple_pay_supported_networks()
    {
        return ['visa', 'masterCard', 'amex', 'discover'];
    }
}

if (!function_exists('krepling_get_apple_pay_button_type')) {
    function krepling_get_apple_pay_button_type($context = 'default')
    {
        return 'plain';
    }
}

if (!function_exists('krepling_get_apple_pay_display_name')) {
    function krepling_get_apple_pay_display_name()
    {
        $display_name = wp_strip_all_tags(get_bloginfo('name'));

        if ($display_name === '') {
            $display_name = krepling_get_gateway_button_title();
        }

        return $display_name !== '' ? $display_name : 'Krepling';
    }
}

if (!function_exists('krepling_is_apple_pay_merchant_validation_ready')) {
    function krepling_is_apple_pay_merchant_validation_ready()
    {
        if (!krepling_is_gateway_frontend_available()) {
            return false;
        }

        if (!function_exists('krepling_services_get_base')) {
            return false;
        }

        // Krepling's Apple Pay backend said it has no merchant ID/certificate
        // (see krepling_request_apple_pay_merchant_session): hide the button for
        // a while instead of showing one that can only fail (KRPL-445).
        if (get_transient('krepling_apple_pay_backend_unconfigured')) {
            return false;
        }

        return krepling_services_get_base() !== '';
    }
}

if (!function_exists('krepling_get_apple_pay_initiative_context')) {
    function krepling_get_apple_pay_initiative_context()
    {
        $host = wp_parse_url(home_url('/'), PHP_URL_HOST);

        if (!is_string($host) || $host === '') {
            $host = wp_parse_url(site_url('/'), PHP_URL_HOST);
        }

        return is_string($host) ? strtolower(trim($host)) : '';
    }
}

if (!function_exists('krepling_is_valid_apple_pay_validation_url')) {
    function krepling_is_valid_apple_pay_validation_url($validation_url)
    {
        $validation_url = trim((string) $validation_url);

        if ($validation_url === '' || !wp_http_validate_url($validation_url)) {
            return false;
        }

        $scheme = strtolower((string) wp_parse_url($validation_url, PHP_URL_SCHEME));
        $host = strtolower((string) wp_parse_url($validation_url, PHP_URL_HOST));

        if ($scheme !== 'https' || $host === '') {
            return false;
        }

        return (bool) preg_match('/(^|\\.)apple\\.com$/', $host);
    }
}
