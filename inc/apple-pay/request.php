<?php

defined('ABSPATH') || exit;

if (!function_exists('krepling_apple_pay_verify_rest_request')) {
    function krepling_apple_pay_verify_rest_request($request)
    {
        $nonce = $request->get_header('X-WP-Nonce');

        if ($nonce === '') {
            $nonce = $request->get_param('_wpnonce');
        }

        if (
            !$nonce ||
            (!wp_verify_nonce($nonce, 'wp_rest') && !wp_verify_nonce($nonce, 'krepling_action_nonce'))
        ) {
            return new WP_Error(
                'krepling_apple_pay_invalid_nonce',
                __('Apple Pay security validation failed. Refresh the page and try again.', 'krepling-pay-for-woocommerce'),
                ['status' => 403]
            );
        }

        return true;
    }
}

if (!function_exists('krepling_apple_pay_rest_permission_callback')) {
    function krepling_apple_pay_rest_permission_callback($request)
    {
        return krepling_apple_pay_verify_rest_request($request);
    }
}

if (!function_exists('krepling_sanitize_apple_pay_source')) {
    function krepling_sanitize_apple_pay_source($source)
    {
        $source = is_array($source) ? $source : [];
        $variation = [];

        if (isset($source['variation']) && is_array($source['variation'])) {
            foreach ($source['variation'] as $key => $value) {
                $variation[sanitize_key((string) $key)] = sanitize_text_field((string) $value);
            }
        }

        return [
            'mode' => sanitize_key((string) ($source['mode'] ?? 'cart')),
            'context' => sanitize_key((string) ($source['context'] ?? 'default')),
            'product_id' => absint($source['product_id'] ?? 0),
            'variation_id' => absint($source['variation_id'] ?? 0),
            'quantity' => max(1, absint($source['quantity'] ?? 1)),
            'product_name' => sanitize_text_field((string) ($source['product_name'] ?? '')),
            'product_type' => sanitize_text_field((string) ($source['product_type'] ?? '')),
            'product_url' => esc_url_raw((string) ($source['product_url'] ?? '')),
            'display_total' => krepling_format_apple_pay_amount($source['display_total'] ?? 0),
            'currency_code' => sanitize_text_field((string) ($source['currency_code'] ?? '')),
            'order_id' => absint($source['order_id'] ?? 0),
            'order_key' => sanitize_text_field((string) ($source['order_key'] ?? '')),
            'variation' => $variation,
        ];
    }
}

if (!function_exists('krepling_apple_pay_contact_defaults')) {
    function krepling_apple_pay_contact_defaults()
    {
        $customer = function_exists('WC') ? WC()->customer : null;

        $defaults = [
            'billing_first_name' => '',
            'billing_last_name' => '',
            'billing_address_1' => '',
            'billing_address_2' => '',
            'billing_city' => '',
            'billing_state' => '',
            'billing_postcode' => '',
            'billing_country' => krepling_get_apple_pay_country_code(),
            'billing_email' => '',
            'billing_phone' => '',
            'shipping_first_name' => '',
            'shipping_last_name' => '',
            'shipping_address_1' => '',
            'shipping_address_2' => '',
            'shipping_city' => '',
            'shipping_state' => '',
            'shipping_postcode' => '',
            'shipping_country' => krepling_get_apple_pay_country_code(),
        ];

        if (!$customer) {
            return $defaults;
        }

        $mapped = [
            'billing_first_name' => (string) $customer->get_billing_first_name(),
            'billing_last_name' => (string) $customer->get_billing_last_name(),
            'billing_address_1' => (string) $customer->get_billing_address_1(),
            'billing_address_2' => (string) $customer->get_billing_address_2(),
            'billing_city' => (string) $customer->get_billing_city(),
            'billing_state' => (string) $customer->get_billing_state(),
            'billing_postcode' => (string) $customer->get_billing_postcode(),
            'billing_country' => (string) $customer->get_billing_country(),
            'billing_email' => (string) $customer->get_billing_email(),
            'billing_phone' => (string) $customer->get_billing_phone(),
            'shipping_first_name' => (string) $customer->get_shipping_first_name(),
            'shipping_last_name' => (string) $customer->get_shipping_last_name(),
            'shipping_address_1' => (string) $customer->get_shipping_address_1(),
            'shipping_address_2' => (string) $customer->get_shipping_address_2(),
            'shipping_city' => (string) $customer->get_shipping_city(),
            'shipping_state' => (string) $customer->get_shipping_state(),
            'shipping_postcode' => (string) $customer->get_shipping_postcode(),
            'shipping_country' => (string) $customer->get_shipping_country(),
        ];

        foreach ($mapped as $key => $value) {
            if ($value !== '') {
                $defaults[$key] = $key === 'billing_email'
                    ? sanitize_email($value)
                    : sanitize_text_field($value);
            }
        }

        return $defaults;
    }
}

if (!function_exists('krepling_map_apple_pay_contact')) {
    function krepling_map_apple_pay_contact($contact, $type = 'billing')
    {
        $contact = is_array($contact) ? $contact : [];
        $prefix = $type === 'shipping' ? 'shipping_' : 'billing_';
        $lines = isset($contact['addressLines']) && is_array($contact['addressLines'])
            ? array_values(array_map('sanitize_text_field', $contact['addressLines']))
            : [];

        $mapped = [
            $prefix . 'first_name' => sanitize_text_field((string) ($contact['givenName'] ?? '')),
            $prefix . 'last_name' => sanitize_text_field((string) ($contact['familyName'] ?? '')),
            $prefix . 'address_1' => $lines[0] ?? '',
            $prefix . 'address_2' => $lines[1] ?? '',
            $prefix . 'city' => sanitize_text_field((string) ($contact['locality'] ?? '')),
            $prefix . 'state' => sanitize_text_field((string) ($contact['administrativeArea'] ?? '')),
            $prefix . 'postcode' => sanitize_text_field((string) ($contact['postalCode'] ?? '')),
            $prefix . 'country' => sanitize_text_field((string) ($contact['countryCode'] ?? '')),
        ];

        if ($type !== 'shipping') {
            $mapped['billing_email'] = sanitize_email((string) ($contact['emailAddress'] ?? ''));
            $mapped['billing_phone'] = sanitize_text_field((string) ($contact['phoneNumber'] ?? ''));
        }

        return $mapped;
    }
}

if (!function_exists('krepling_build_apple_pay_checkout_data')) {
    function krepling_build_apple_pay_checkout_data($payment)
    {
        $payment = is_array($payment) ? $payment : [];
        $defaults = krepling_apple_pay_contact_defaults();
        $billing = krepling_map_apple_pay_contact($payment['billingContact'] ?? [], 'billing');
        $shipping = krepling_map_apple_pay_contact($payment['shippingContact'] ?? [], 'shipping');
        $shipping_contact = is_array($payment['shippingContact'] ?? null) ? $payment['shippingContact'] : [];
        $data = array_merge($defaults, array_filter($billing), array_filter($shipping));

        if ($data['billing_first_name'] === '' && $data['shipping_first_name'] !== '') {
            $data['billing_first_name'] = $data['shipping_first_name'];
        }

        if ($data['billing_last_name'] === '' && $data['shipping_last_name'] !== '') {
            $data['billing_last_name'] = $data['shipping_last_name'];
        }

        if ($data['shipping_first_name'] === '') {
            $data['shipping_first_name'] = $data['billing_first_name'];
        }

        if ($data['shipping_last_name'] === '') {
            $data['shipping_last_name'] = $data['billing_last_name'];
        }

        foreach (['address_1', 'address_2', 'city', 'state', 'postcode', 'country'] as $field) {
            $shipping_key = 'shipping_' . $field;
            $billing_key = 'billing_' . $field;

            if ($data[$billing_key] === '') {
                $data[$billing_key] = $data[$shipping_key];
            }

            if ($data[$shipping_key] === '') {
                $data[$shipping_key] = $data[$billing_key];
            }
        }

        if ($data['billing_email'] === '') {
            $data['billing_email'] = sanitize_email((string) ($shipping_contact['emailAddress'] ?? ''));
        }

        if ($data['billing_phone'] === '') {
            $data['billing_phone'] = sanitize_text_field((string) ($shipping_contact['phoneNumber'] ?? ''));
        }

        $data['payment_method'] = 'krepling';

        return $data;
    }
}

if (!function_exists('krepling_is_placeholder_apple_pay_payment')) {
    function krepling_is_placeholder_apple_pay_payment($payment)
    {
        $payment = is_array($payment) ? $payment : [];
        $transaction_identifier = (string) ($payment['transactionIdentifier'] ?? '');
        $payment_data = $payment['token']['paymentData'] ?? [];
        $token_data = is_array($payment_data) ? (string) ($payment_data['data'] ?? '') : '';
        $token_signature = is_array($payment_data) ? (string) ($payment_data['signature'] ?? '') : '';

        return strpos($transaction_identifier, 'apmock-') === 0 ||
            $token_data === 'mock-apple-pay-data' ||
            $token_signature === 'mock-apple-pay-signature';
    }
}

if (!function_exists('krepling_sanitize_apple_pay_details')) {
    function krepling_sanitize_apple_pay_details($details)
    {
        $details = is_array($details) ? $details : [];

        return [
            'token_requester_id' => sanitize_text_field((string) ($details['token_requester_id'] ?? '')),
            'directory_server_transaction_id' => sanitize_text_field((string) ($details['directory_server_transaction_id'] ?? '')),
            'ucaf_collection_indicator' => sanitize_text_field((string) ($details['ucaf_collection_indicator'] ?? '')),
            'authorization_indicator' => sanitize_text_field((string) ($details['authorization_indicator'] ?? '')),
            'registered_user_indicator' => sanitize_text_field((string) ($details['registered_user_indicator'] ?? '')),
            'last_registered_change_date' => sanitize_text_field((string) ($details['last_registered_change_date'] ?? '')),
        ];
    }
}

if (!function_exists('krepling_has_apple_pay_details')) {
    function krepling_has_apple_pay_details(array $details)
    {
        foreach ($details as $value) {
            if (is_string($value) && $value !== '') {
                return true;
            }
        }

        return false;
    }
}

if (!function_exists('krepling_debug_raw_apple_pay_enabled')) {
    function krepling_debug_raw_apple_pay_enabled()
    {
        if (defined('KREPLING_DEBUG_RAW_APPLE_PAY')) {
            return (bool) KREPLING_DEBUG_RAW_APPLE_PAY;
        }

        $value = getenv('KREPLING_DEBUG_RAW_APPLE_PAY');
        if ($value === false || $value === '') {
            return false;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }
}

if (!function_exists('krepling_debug_raw_apple_pay_file')) {
    function krepling_debug_raw_apple_pay_file()
    {
        if (defined('KREPLING_DEBUG_RAW_APPLE_PAY_FILE') && KREPLING_DEBUG_RAW_APPLE_PAY_FILE) {
            return (string) KREPLING_DEBUG_RAW_APPLE_PAY_FILE;
        }

        $path = getenv('KREPLING_DEBUG_RAW_APPLE_PAY_FILE');
        if (is_string($path) && trim($path) !== '') {
            return trim($path);
        }

        if (defined('WP_CONTENT_DIR') && WP_CONTENT_DIR) {
            return WP_CONTENT_DIR . '/uploads/krepling-apple-pay-debug/payment-latest.json';
        }

        return '';
    }
}

if (!function_exists('krepling_debug_raw_apple_pay_request_file')) {
    function krepling_debug_raw_apple_pay_request_file()
    {
        if (defined('KREPLING_DEBUG_RAW_APPLE_PAY_REQUEST_FILE') && KREPLING_DEBUG_RAW_APPLE_PAY_REQUEST_FILE) {
            return (string) KREPLING_DEBUG_RAW_APPLE_PAY_REQUEST_FILE;
        }

        $path = getenv('KREPLING_DEBUG_RAW_APPLE_PAY_REQUEST_FILE');
        if (is_string($path) && trim($path) !== '') {
            return trim($path);
        }

        if (defined('WP_CONTENT_DIR') && WP_CONTENT_DIR) {
            return WP_CONTENT_DIR . '/uploads/krepling-apple-pay-debug/one-time-payment-latest.json';
        }

        return '';
    }
}

if (!function_exists('krepling_debug_raw_apple_pay_merchant_session_file')) {
    function krepling_debug_raw_apple_pay_merchant_session_file()
    {
        if (defined('KREPLING_DEBUG_RAW_APPLE_PAY_MERCHANT_SESSION_FILE') && KREPLING_DEBUG_RAW_APPLE_PAY_MERCHANT_SESSION_FILE) {
            return (string) KREPLING_DEBUG_RAW_APPLE_PAY_MERCHANT_SESSION_FILE;
        }

        $path = getenv('KREPLING_DEBUG_RAW_APPLE_PAY_MERCHANT_SESSION_FILE');
        if (is_string($path) && trim($path) !== '') {
            return trim($path);
        }

        if (defined('WP_CONTENT_DIR') && WP_CONTENT_DIR) {
            return WP_CONTENT_DIR . '/uploads/krepling-apple-pay-debug/merchant-session-latest.json';
        }

        return '';
    }
}

if (!function_exists('krepling_dump_raw_apple_pay_json')) {
    function krepling_dump_raw_apple_pay_json($path, $data)
    {
        if (!krepling_debug_raw_apple_pay_enabled()) {
            return '';
        }

        if ($path === '') {
            return '';
        }

        $data = json_decode(wp_json_encode($data), true);
        if (!is_array($data)) {
            return '';
        }

        $directory = dirname($path);
        if (!is_dir($directory) && function_exists('wp_mkdir_p') && !wp_mkdir_p($directory)) {
            return '';
        }

        $json = wp_json_encode(
            $data,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );

        if (!is_string($json) || $json === '') {
            return '';
        }

        $written = @file_put_contents($path, $json);

        return $written === false ? '' : $path;
    }
}

if (!function_exists('krepling_dump_raw_apple_pay_payment')) {
    function krepling_dump_raw_apple_pay_payment($payment)
    {
        return krepling_dump_raw_apple_pay_json(
            krepling_debug_raw_apple_pay_file(),
            $payment
        );
    }
}

if (!function_exists('krepling_dump_raw_apple_pay_request_payload')) {
    function krepling_dump_raw_apple_pay_request_payload($payload)
    {
        return krepling_dump_raw_apple_pay_json(
            krepling_debug_raw_apple_pay_request_file(),
            $payload
        );
    }
}

if (!function_exists('krepling_dump_raw_apple_pay_merchant_session')) {
    function krepling_dump_raw_apple_pay_merchant_session($session)
    {
        return krepling_dump_raw_apple_pay_json(
            krepling_debug_raw_apple_pay_merchant_session_file(),
            $session
        );
    }
}

if (!function_exists('krepling_get_loaded_apple_pay_cart')) {
    function krepling_get_loaded_apple_pay_cart()
    {
        if (!function_exists('WC')) {
            return null;
        }

        if (!did_action('woocommerce_load_cart_from_session') && function_exists('wc_load_cart')) {
            wc_load_cart();
        }

        $woocommerce = WC();

        if (!$woocommerce) {
            return null;
        }

        if ((!isset($woocommerce->session) || !is_object($woocommerce->session)) && method_exists($woocommerce, 'initialize_session')) {
            $woocommerce->initialize_session();
        }

        if ((!isset($woocommerce->cart) || !is_object($woocommerce->cart)) && method_exists($woocommerce, 'initialize_cart')) {
            $woocommerce->initialize_cart();
        }

        if (!isset($woocommerce->cart) || !is_object($woocommerce->cart)) {
            return null;
        }

        $woocommerce->cart->get_cart();

        return $woocommerce->cart;
    }
}
