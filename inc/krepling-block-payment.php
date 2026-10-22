<?php

defined('ABSPATH') || exit;

if (!function_exists('krepling_wc_block_debug_enabled')) {
    function krepling_wc_block_debug_enabled()
    {
        if (function_exists('krepling_debug_enabled')) {
            return krepling_debug_enabled();
        }

        if (defined('KREPLING_DEBUG_API_LOGS') && KREPLING_DEBUG_API_LOGS) {
            return true;
        }

        $value = getenv('KREPLING_DEBUG_API_LOGS');
        $envEnabled = is_string($value) && $value !== ''
            ? in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true)
            : false;

        return $envEnabled;
    }
}

if (!function_exists('krepling_wc_block_mask_sensitive')) {
    function krepling_wc_block_mask_sensitive($data)
    {
        if (function_exists('krepling_mask_sensitive')) {
            return krepling_mask_sensitive($data);
        }

        if (is_array($data)) {
            $masked = [];

            foreach ($data as $key => $value) {
                $lowerKey = strtolower((string) $key);

                if (
                    strpos($lowerKey, 'cardnumber') !== false ||
                    strpos($lowerKey, 'card_number') !== false ||
                    strpos($lowerKey, 'cvv') !== false ||
                    strpos($lowerKey, 'secret') !== false ||
                    strpos($lowerKey, 'token') !== false ||
                    strpos($lowerKey, 'password') !== false
                ) {
                    $masked[$key] = '***redacted***';
                    continue;
                }

                $masked[$key] = krepling_wc_block_mask_sensitive($value);
            }

            return $masked;
        }

        if (is_object($data)) {
            return krepling_wc_block_mask_sensitive((array) $data);
        }

        return $data;
    }
}

if (!function_exists('krepling_wc_block_debug_log')) {
    function krepling_wc_block_debug_log($label, $data = null)
    {
        if (function_exists('krepling_debug_log')) {
            krepling_debug_log($label, $data);
            return;
        }

        if (!krepling_wc_block_debug_enabled()) {
            return;
        }

        $encoded = function_exists('krepling_debug_build_log_suffix')
            ? krepling_debug_build_log_suffix($data)
            : (is_scalar($data) ? (string) $data : wp_json_encode(krepling_wc_block_mask_sensitive($data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        krepling_log_debug_message('[KREPLING BLOCK DEBUG] ' . $label . ($encoded !== '' ? ' => ' . $encoded : ''));
    }
}

if (!function_exists('krepling_wc_block_payment_is_valid_name')) {
    function krepling_wc_block_payment_is_valid_name($name)
    {
        if (function_exists('krepling_is_valid_name')) {
            return krepling_is_valid_name($name);
        }

        return preg_match("/^[A-Za-z][A-Za-z' -]* [A-Za-z][A-Za-z' -]*$/", (string) $name) === 1;
    }
}

if (!function_exists('krepling_wc_block_payment_detect_card_type')) {
    function krepling_wc_block_payment_detect_card_type($cardNumber)
    {
        if (function_exists('krepling_detect_card_type')) {
            return krepling_detect_card_type($cardNumber);
        }

        $cardNumber = preg_replace('/\D+/', '', (string) $cardNumber);
        $patterns = [
            'visa' => '/^4\d{12}(\d{3})?(\d{3})?$/',
            'mastercard' => '/^(5[1-5]\d{14}|2(2[2-9]\d{12}|[3-6]\d{13}|7([01]\d{12}|20\d{12})))$/',
            'discover' => '/^6(?:011|5\d{2})\d{12}$/',
            'amex' => '/^3[47]\d{13}$/',
            'diners' => '/^3(?:0[0-5]|[68]\d)\d{11}$/',
            'jcb' => '/^(?:2131|1800|35\d{3})\d{11}$/',
        ];

        foreach ($patterns as $type => $pattern) {
            if (preg_match($pattern, $cardNumber)) {
                return $type;
            }
        }

        return '';
    }
}

if (!function_exists('krepling_wc_block_payment_passes_luhn')) {
    function krepling_wc_block_payment_passes_luhn($cardNumber)
    {
        if (function_exists('krepling_passes_luhn')) {
            return krepling_passes_luhn($cardNumber);
        }

        $cardNumber = preg_replace('/\D+/', '', (string) $cardNumber);
        $sum = 0;
        $alternate = false;

        for ($index = strlen($cardNumber) - 1; $index >= 0; $index--) {
            $digit = (int) $cardNumber[$index];

            if ($alternate) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }

            $sum += $digit;
            $alternate = !$alternate;
        }

        return $cardNumber !== '' && $sum % 10 === 0;
    }
}

if (!function_exists('krepling_wc_block_payment_is_valid_expiry')) {
    function krepling_wc_block_payment_is_valid_expiry($expiry)
    {
        if (function_exists('krepling_is_valid_expiry')) {
            return krepling_is_valid_expiry($expiry);
        }

        $expiry = preg_replace('/\s+/', '', trim((string) $expiry));
        $matches = [];

        if (!preg_match('/^(\d{2})(?:\/)?(\d{2})$/', $expiry, $matches)) {
            return false;
        }

        $month = (int) $matches[1];
        $year = (int) $matches[2];
        $currentMonth = (int) gmdate('n');
        $currentYear = (int) gmdate('y');
        $maxYear = $currentYear + 25;

        if ($month < 1 || $month > 12) {
            return false;
        }

        if ($year < $currentYear || $year > $maxYear) {
            return false;
        }

        if ($year === $currentYear && $month < $currentMonth) {
            return false;
        }

        return true;
    }
}

if (!function_exists('krepling_wc_block_payment_validate_expiry_parts')) {
    function krepling_wc_block_payment_validate_expiry_parts($monthValue, $yearValue)
    {
        if (function_exists('krepling_is_valid_expiry_parts')) {
            return krepling_is_valid_expiry_parts($monthValue, $yearValue);
        }

        $monthValue = preg_replace('/\D+/', '', trim((string) $monthValue));
        $yearValue = preg_replace('/\D+/', '', trim((string) $yearValue));

        if ($monthValue === '' || $yearValue === '') {
            return false;
        }

        $month = (int) $monthValue;
        $fullYear = 0;

        if (strlen($yearValue) === 2) {
            $fullYear = 2000 + (int) $yearValue;
        } elseif (strlen($yearValue) === 4) {
            $fullYear = (int) $yearValue;
        } else {
            return false;
        }

        $currentMonth = (int) gmdate('n');
        $currentYear = (int) gmdate('Y');
        $maxYear = $currentYear + 25;

        if ($month < 1 || $month > 12) {
            return false;
        }

        if ($fullYear < $currentYear || $fullYear > $maxYear) {
            return false;
        }

        if ($fullYear === $currentYear && $month < $currentMonth) {
            return false;
        }

        return true;
    }
}

if (!function_exists('krepling_wc_block_payment_first_product_name')) {
    function krepling_wc_block_payment_first_product_name($order = null)
    {
        if ($order instanceof WC_Order) {
            foreach ($order->get_items('line_item') as $item) {
                if ($item instanceof WC_Order_Item_Product) {
                    return trim((string) $item->get_name());
                }
            }
        }

        if (function_exists('WC')) {
            $wc = WC();
            if ($wc && isset($wc->cart) && $wc->cart) {
                foreach ($wc->cart->get_cart() as $cartItem) {
                    if (
                        isset($cartItem['data']) &&
                        is_object($cartItem['data']) &&
                        method_exists($cartItem['data'], 'get_name')
                    ) {
                        return trim((string) $cartItem['data']->get_name());
                    }
                }
            }
        }

        return '';
    }
}

if (!function_exists('krepling_wc_block_payment_country_dial_code')) {
    function krepling_wc_block_payment_country_dial_code($country)
    {
        $country = strtoupper(trim((string) $country));

        if ($country === '' || !function_exists('WC')) {
            return '';
        }

        $wc = WC();
        if (
            !$wc ||
            !isset($wc->countries) ||
            !is_object($wc->countries) ||
            !method_exists($wc->countries, 'get_country_calling_code')
        ) {
            return '';
        }

        $callingCode = $wc->countries->get_country_calling_code($country);

        if (is_array($callingCode)) {
            $callingCode = reset($callingCode);
        }

        $callingCode = preg_replace('/[^\d+]/', '', (string) $callingCode);

        if ($callingCode === '') {
            return '';
        }

        if ($callingCode[0] !== '+') {
            $callingCode = '+' . $callingCode;
        }

        return $callingCode;
    }
}

if (!function_exists('krepling_wc_block_payment_region_name')) {
    function krepling_wc_block_payment_region_name($country, $state)
    {
        $country = strtoupper(trim((string) $country));
        $state = trim((string) $state);

        if ($country === '' || $state === '' || !function_exists('WC')) {
            return $state;
        }

        $wc = WC();
        if (
            !$wc ||
            !isset($wc->countries) ||
            !is_object($wc->countries) ||
            !method_exists($wc->countries, 'get_states')
        ) {
            return $state;
        }

        $states = $wc->countries->get_states($country);

        if (!is_array($states) || $states === []) {
            return $state;
        }

        return isset($states[$state]) ? (string) $states[$state] : $state;
    }
}

if (!function_exists('krepling_wc_block_payment_data_value')) {
    function krepling_wc_block_payment_data_value(array $paymentData, array $keys)
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $paymentData)) {
                continue;
            }

            $value = is_string($paymentData[$key])
                ? trim($paymentData[$key])
                : $paymentData[$key];

            if ($value !== '' && $value !== null) {
                return $paymentData[$key];
            }
        }

        return '';
    }
}

if (!function_exists('krepling_wc_block_payment_validate_card_payload')) {
    function krepling_wc_block_payment_validate_card_payload(array $paymentData)
    {
        $cardNumber = preg_replace('/\D+/', '', (string) ($paymentData['card_number'] ?? ''));
        $expiry = preg_replace('/\s+/', '', trim((string) ($paymentData['card_validity_date'] ?? '')));
        $cvv = preg_replace('/\D+/', '', (string) ($paymentData['card_cvv_number'] ?? ''));
        $cardHolderName = trim(
            sanitize_text_field(
                (string) krepling_wc_block_payment_data_value(
                    $paymentData,
                    ['card_holder_name', 'cardHolderName', 'cardholdername']
                )
            )
        );
        $providedCardType = sanitize_key(
            (string) krepling_wc_block_payment_data_value(
                $paymentData,
                ['payment_card_type', 'paymentCardType', 'paymentcardtype']
            )
        );

        if ($cardNumber === '') {
            return new WP_Error('krepling_block_payment_invalid_card_number', 'Enter a valid card number', ['status' => 422, 'card_details_status' => 1]);
        }

        if (!krepling_wc_block_payment_is_valid_expiry($expiry)) {
            return new WP_Error('krepling_block_payment_invalid_expiry', 'Enter a valid expiration date', ['status' => 422, 'card_details_status' => 1]);
        }

        if (!preg_match('/^\d{3,4}$/', $cvv)) {
            return new WP_Error('krepling_block_payment_invalid_cvv', 'Enter a valid CVV or security code', ['status' => 422, 'card_details_status' => 1]);
        }

        if (!krepling_wc_block_payment_is_valid_name($cardHolderName)) {
            return new WP_Error('krepling_block_payment_invalid_cardholder', "Enter your name exactly as it's written on your card", ['status' => 422, 'card_details_status' => 1]);
        }

        $detectedCardType = krepling_wc_block_payment_detect_card_type($cardNumber);

        krepling_wc_block_debug_log('wcBlockPayment validation_summary', [
            'card_number_length' => strlen($cardNumber),
            'expiry_present' => $expiry !== '',
            'cvv_length' => strlen($cvv),
            'cardholder_present' => $cardHolderName !== '',
            'provided_card_type' => $providedCardType,
            'detected_card_type' => $detectedCardType,
        ]);

        if ($detectedCardType === '' || !krepling_wc_block_payment_passes_luhn($cardNumber)) {
            return new WP_Error('krepling_block_payment_unsupported_card', 'We accept only: Visa, American Express, MasterCard, Discover, JCB, Diners Club.', ['status' => 422, 'card_details_status' => 0]);
        }

        if ($providedCardType !== '' && $providedCardType !== $detectedCardType) {
            return new WP_Error('krepling_block_payment_mismatched_card_type', 'We accept only: Visa, American Express, MasterCard, Discover, JCB, Diners Club.', ['status' => 422, 'card_details_status' => 0]);
        }

        return [
            'number' => $cardNumber,
            'expiry' => $expiry,
            'cvv' => $cvv,
            'card_holder_name' => $cardHolderName,
            'card_type' => $detectedCardType,
        ];
    }
}

if (!function_exists('krepling_wc_block_payment_tokenized_payload')) {
    function krepling_wc_block_payment_tokenized_payload(array $paymentData)
    {
        $customerId = sanitize_text_field((string) krepling_wc_block_payment_data_value(
            $paymentData,
            ['customerId', 'customer_id', 'krepling_customer_id']
        ));
        $paymentMethodId = sanitize_text_field((string) krepling_wc_block_payment_data_value(
            $paymentData,
            ['paymentMethodId', 'payment_method_id', 'krepling_payment_method_id']
        ));
        $cardHolderName = trim(
            sanitize_text_field((string) krepling_wc_block_payment_data_value(
                $paymentData,
                ['card_holder_name', 'cardHolderName', 'krepling_customer_card_name']
            ))
        );
        $expiryMonth = sanitize_text_field((string) krepling_wc_block_payment_data_value(
            $paymentData,
            ['card_expiry_month']
        ));
        $expiryYear = sanitize_text_field((string) krepling_wc_block_payment_data_value(
            $paymentData,
            ['card_expiry_year']
        ));
        $rawCardBrand = sanitize_key((string) krepling_wc_block_payment_data_value(
            $paymentData,
            ['card_brand', 'payment_card_type']
        ));
        $normalizedCardBrand = function_exists('krepling_subscriptions_normalize_card_type')
            ? krepling_subscriptions_normalize_card_type($rawCardBrand)
            : $rawCardBrand;
        $normalizedCardType = function_exists('krepling_subscriptions_gateway_card_type_from_token')
            ? krepling_subscriptions_gateway_card_type_from_token($normalizedCardBrand)
            : $normalizedCardBrand;

        if ($customerId === '' || $paymentMethodId === '') {
            return null;
        }

        if (
            function_exists('krepling_subscriptions_is_payment_method_id') &&
            !krepling_subscriptions_is_payment_method_id($paymentMethodId)
        ) {
            return new WP_Error(
                'krepling_block_payment_invalid_payment_method_id',
                'Secure card tokenization returned an invalid payment method.',
                ['status' => 422, 'card_details_status' => 1]
            );
        }

        if (
            $cardHolderName !== '' &&
            !krepling_wc_block_payment_is_valid_name($cardHolderName)
        ) {
            return new WP_Error(
                'krepling_block_payment_invalid_cardholder',
                "Enter your name exactly as it's written on your card",
                ['status' => 422, 'card_details_status' => 1]
            );
        }

        if (!krepling_wc_block_payment_validate_expiry_parts($expiryMonth, $expiryYear)) {
            return new WP_Error(
                'krepling_block_payment_invalid_expiry',
                'Enter a valid expiration date',
                ['status' => 422, 'card_details_status' => 1]
            );
        }

        return [
            'customer_id' => $customerId,
            'payment_method_id' => $paymentMethodId,
            'card_holder_name' => $cardHolderName,
            'card_brand' => sanitize_text_field((string) $normalizedCardBrand),
            'card_type' => sanitize_key((string) $normalizedCardType),
            'card_last4' => sanitize_text_field((string) krepling_wc_block_payment_data_value(
                $paymentData,
                ['card_last4']
            )),
            'card_expiry_month' => $expiryMonth,
            'card_expiry_year' => $expiryYear,
        ];
    }
}

if (!function_exists('krepling_wc_block_payment_card_type_status')) {
    function krepling_wc_block_payment_card_type_status($cardType)
    {
        $cardType = sanitize_key((string) $cardType);
        $supportedCardTypes = [
            'visa',
            'mastercard',
            'discover',
            'amex',
            'diners',
            'jcb',
        ];

        krepling_wc_block_debug_log('wcBlockPayment card_type_local_check', [
            'card_type' => $cardType,
            'supported_card_types' => $supportedCardTypes,
        ]);

        if ($cardType === '' || !in_array($cardType, $supportedCardTypes, true)) {
            return new WP_Error('krepling_block_payment_card_type_rejected', 'We accept only: Visa, American Express, MasterCard, Discover, JCB, Diners Club.', ['status' => 422, 'card_details_status' => 0]);
        }

        return 1;
    }
}

if (!function_exists('krepling_wc_block_payment_encrypt_value')) {
    function krepling_wc_block_payment_encrypt_value($plaintext, $merchantId)
    {
        $encryptionKey = hash('sha256', (string) $merchantId, true);
        $ivLength = openssl_cipher_iv_length('AES-256-CBC');
        $iv = openssl_random_pseudo_bytes($ivLength);
        $cipherText = openssl_encrypt((string) $plaintext, 'AES-256-CBC', $encryptionKey, OPENSSL_RAW_DATA, $iv);

        return base64_encode($iv . $cipherText);
    }
}

if (!function_exists('krepling_wc_block_payment_order_totals')) {
    function krepling_wc_block_payment_order_totals(WC_Order $order)
    {
        $krepling_subtotal = 0.0;
        $quantity = 0;

        foreach ($order->get_items('line_item') as $item) {
            if (!($item instanceof WC_Order_Item_Product)) {
                continue;
            }

            $krepling_subtotal += (float) $item->get_subtotal();
            $quantity += (int) $item->get_quantity();
        }

        return [
            'total' => number_format((float) $order->get_total(), 2, '.', ''),
            'shipping' => number_format((float) $order->get_shipping_total(), 2, '.', ''),
            'subtotal' => number_format($krepling_subtotal, 2, '.', ''),
            'quantity' => $quantity,
        ];
    }
}

if (!function_exists('krepling_wc_block_payment_order_full_name')) {
    function krepling_wc_block_payment_order_full_name(WC_Order $order, array $validatedCard)
    {
        $candidates = [
            trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
            trim($order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name()),
            trim((string) ($validatedCard['card_holder_name'] ?? '')),
        ];

        foreach ($candidates as $candidate) {
            if ($candidate !== '') {
                return sanitize_text_field($candidate);
            }
        }

        return '';
    }
}

if (!function_exists('krepling_wc_block_payment_store_api_address_meta_key')) {
    function krepling_wc_block_payment_store_api_address_meta_key($type = 'billing')
    {
        return strtolower((string) $type) === 'billing'
            ? '_krepling_store_api_billing_address'
            : '_krepling_store_api_shipping_address';
    }
}

if (!function_exists('krepling_wc_block_payment_normalize_store_api_address')) {
    function krepling_wc_block_payment_normalize_store_api_address($address)
    {
        if (is_object($address)) {
            $address = (array) $address;
        }

        if (!is_array($address)) {
            return [];
        }

        return [
            'first_name' => sanitize_text_field((string) ($address['first_name'] ?? '')),
            'last_name' => sanitize_text_field((string) ($address['last_name'] ?? '')),
            'company' => sanitize_text_field((string) ($address['company'] ?? '')),
            'address_1' => sanitize_text_field((string) ($address['address_1'] ?? '')),
            'address_2' => sanitize_text_field((string) ($address['address_2'] ?? '')),
            'city' => sanitize_text_field((string) ($address['city'] ?? '')),
            'state' => sanitize_text_field((string) ($address['state'] ?? '')),
            'postcode' => sanitize_text_field((string) ($address['postcode'] ?? '')),
            'country' => strtoupper(sanitize_text_field((string) ($address['country'] ?? ''))),
            'email' => sanitize_email((string) ($address['email'] ?? '')),
            'phone' => sanitize_text_field((string) ($address['phone'] ?? '')),
        ];
    }
}

if (!function_exists('krepling_wc_block_payment_store_api_sync_order_from_request')) {
    function krepling_wc_block_payment_store_api_sync_order_from_request($order, $request)
    {
        if (!($order instanceof WC_Order) || !($request instanceof WP_REST_Request)) {
            return;
        }

        $billing = krepling_wc_block_payment_normalize_store_api_address($request['billing_address'] ?? []);
        $shipping = krepling_wc_block_payment_normalize_store_api_address($request['shipping_address'] ?? []);

        if (empty(array_filter($shipping, static function ($value) {
            return $value !== '';
        }))) {
            $shipping = $billing;
        }

        if (!empty(array_filter($billing, static function ($value) {
            return $value !== '';
        }))) {
            $order->set_billing_first_name((string) ($billing['first_name'] ?? ''));
            $order->set_billing_last_name((string) ($billing['last_name'] ?? ''));
            $order->set_billing_company((string) ($billing['company'] ?? ''));
            $order->set_billing_address_1((string) ($billing['address_1'] ?? ''));
            $order->set_billing_address_2((string) ($billing['address_2'] ?? ''));
            $order->set_billing_city((string) ($billing['city'] ?? ''));
            $order->set_billing_state((string) ($billing['state'] ?? ''));
            $order->set_billing_postcode((string) ($billing['postcode'] ?? ''));
            $order->set_billing_country((string) ($billing['country'] ?? ''));

            if (!empty($billing['email'])) {
                $order->set_billing_email((string) $billing['email']);
            }

            if (!empty($billing['phone'])) {
                $order->set_billing_phone((string) $billing['phone']);
            }

            $order->update_meta_data(
                krepling_wc_block_payment_store_api_address_meta_key('billing'),
                $billing
            );
        }

        if (!empty(array_filter($shipping, static function ($value) {
            return $value !== '';
        }))) {
            $order->set_shipping_first_name((string) ($shipping['first_name'] ?? ''));
            $order->set_shipping_last_name((string) ($shipping['last_name'] ?? ''));
            $order->set_shipping_company((string) ($shipping['company'] ?? ''));
            $order->set_shipping_address_1((string) ($shipping['address_1'] ?? ''));
            $order->set_shipping_address_2((string) ($shipping['address_2'] ?? ''));
            $order->set_shipping_city((string) ($shipping['city'] ?? ''));
            $order->set_shipping_state((string) ($shipping['state'] ?? ''));
            $order->set_shipping_postcode((string) ($shipping['postcode'] ?? ''));
            $order->set_shipping_country((string) ($shipping['country'] ?? ''));

            if (is_callable([$order, 'set_shipping_phone']) && !empty($shipping['phone'])) {
                $order->set_shipping_phone((string) $shipping['phone']);
            }

            $order->update_meta_data(
                krepling_wc_block_payment_store_api_address_meta_key('shipping'),
                $shipping
            );
        }
    }
}

if (!function_exists('krepling_wc_block_payment_order_address')) {
    function krepling_wc_block_payment_order_address(WC_Order $order, $type = 'shipping')
    {
        $type = strtolower((string) $type) === 'billing' ? 'billing' : 'shipping';

        $primary = [
            'address1' => trim((string) ($type === 'billing' ? $order->get_billing_address_1() : $order->get_shipping_address_1())),
            'address2' => trim((string) ($type === 'billing' ? $order->get_billing_address_2() : $order->get_shipping_address_2())),
            'city' => trim((string) ($type === 'billing' ? $order->get_billing_city() : $order->get_shipping_city())),
            'state' => trim((string) ($type === 'billing' ? $order->get_billing_state() : $order->get_shipping_state())),
            'postcode' => trim((string) ($type === 'billing' ? $order->get_billing_postcode() : $order->get_shipping_postcode())),
            'country' => strtoupper(trim((string) ($type === 'billing' ? $order->get_billing_country() : $order->get_shipping_country()))),
        ];

        $fallback = [
            'address1' => trim((string) ($type === 'billing' ? $order->get_shipping_address_1() : $order->get_billing_address_1())),
            'address2' => trim((string) ($type === 'billing' ? $order->get_shipping_address_2() : $order->get_billing_address_2())),
            'city' => trim((string) ($type === 'billing' ? $order->get_shipping_city() : $order->get_billing_city())),
            'state' => trim((string) ($type === 'billing' ? $order->get_shipping_state() : $order->get_billing_state())),
            'postcode' => trim((string) ($type === 'billing' ? $order->get_shipping_postcode() : $order->get_billing_postcode())),
            'country' => strtoupper(trim((string) ($type === 'billing' ? $order->get_shipping_country() : $order->get_billing_country()))),
        ];

        foreach ($primary as $key => $value) {
            if ($value === '' && $fallback[$key] !== '') {
                $primary[$key] = $fallback[$key];
            }
        }

        if (function_exists('WC')) {
            $wc = WC();
            if ($wc && isset($wc->customer) && is_object($wc->customer)) {
                $customerFallback = [
                    'address1' => trim((string) ($type === 'billing' ? $wc->customer->get_billing_address_1() : $wc->customer->get_shipping_address_1())),
                    'address2' => trim((string) ($type === 'billing' ? $wc->customer->get_billing_address_2() : $wc->customer->get_shipping_address_2())),
                    'city' => trim((string) ($type === 'billing' ? $wc->customer->get_billing_city() : $wc->customer->get_shipping_city())),
                    'state' => trim((string) ($type === 'billing' ? $wc->customer->get_billing_state() : $wc->customer->get_shipping_state())),
                    'postcode' => trim((string) ($type === 'billing' ? $wc->customer->get_billing_postcode() : $wc->customer->get_shipping_postcode())),
                    'country' => strtoupper(trim((string) ($type === 'billing' ? $wc->customer->get_billing_country() : $wc->customer->get_shipping_country()))),
                ];

                foreach ($primary as $key => $value) {
                    if ($value === '' && $customerFallback[$key] !== '') {
                        $primary[$key] = $customerFallback[$key];
                    }
                }
            }
        }

        $storedAddress = krepling_wc_block_payment_normalize_store_api_address(
            $order->get_meta(krepling_wc_block_payment_store_api_address_meta_key($type), true)
        );
        if (!empty($storedAddress)) {
            $storedFallback = [
                'address1' => trim((string) ($storedAddress['address_1'] ?? '')),
                'address2' => trim((string) ($storedAddress['address_2'] ?? '')),
                'city' => trim((string) ($storedAddress['city'] ?? '')),
                'state' => trim((string) ($storedAddress['state'] ?? '')),
                'postcode' => trim((string) ($storedAddress['postcode'] ?? '')),
                'country' => strtoupper(trim((string) ($storedAddress['country'] ?? ''))),
            ];

            foreach ($primary as $key => $value) {
                if ($value === '' && $storedFallback[$key] !== '') {
                    $primary[$key] = $storedFallback[$key];
                }
            }
        }

        $primary['region'] = krepling_wc_block_payment_region_name($primary['country'], $primary['state']);

        return $primary;
    }
}

if (!function_exists('krepling_wc_block_payment_expiry_parts')) {
    function krepling_wc_block_payment_expiry_parts($expiry)
    {
        $expiry = preg_replace('/\s+/', '', trim((string) $expiry));
        $matches = [];

        if (!preg_match('/^(\d{2})(?:\/)?(\d{2})$/', $expiry, $matches)) {
            return [
                'month' => '',
                'year' => '',
            ];
        }

        return [
            'month' => $matches[1],
            'year' => '20' . $matches[2],
        ];
    }
}

if (!function_exists('krepling_wc_block_payment_service_payload_base')) {
    function krepling_wc_block_payment_service_payload_base(WC_Order $order, $fallbackCustomerName = '')
    {
        $billingAddress = krepling_wc_block_payment_order_address($order, 'billing');
        $totals = krepling_wc_block_payment_order_totals($order);
        $customerEmail = sanitize_email((string) $order->get_billing_email());
        $customerPhone = preg_replace('/\D+/', '', (string) $order->get_billing_phone());
        $customerName = krepling_wc_block_payment_order_full_name($order, [
            'card_holder_name' => $fallbackCustomerName,
            'card_name' => $fallbackCustomerName,
        ]);
        $orderReference = (string) ($order->get_order_key() ?: $order->get_id());

        if (!is_email($customerEmail)) {
            return new WP_Error(
                'krepling_block_payment_missing_email',
                'Enter a valid email address.',
                ['status' => 422, 'card_details_status' => 1]
            );
        }

        if ($customerName === '') {
            return new WP_Error(
                'krepling_block_payment_missing_name',
                'Enter your full name.',
                ['status' => 422, 'card_details_status' => 1]
            );
        }

        if (
            $billingAddress['address1'] === '' ||
            $billingAddress['city'] === '' ||
            $billingAddress['postcode'] === '' ||
            $billingAddress['country'] === ''
        ) {
            return new WP_Error(
                'krepling_block_payment_missing_billing_address',
                'Enter a complete billing address.',
                ['status' => 422, 'card_details_status' => 1]
            );
        }

        return [
            'order_reference' => $orderReference,
            'order_id' => (string) $order->get_id(),
            'amount' => (string) $totals['total'],
            'currency' => (string) ($order->get_currency() ?: get_woocommerce_currency()),
            'customer_email' => $customerEmail,
            'customer_name' => $customerName,
            'customer_phone' => $customerPhone,
            'billing_address_line1' => (string) $billingAddress['address1'],
            'billing_address_line2' => (string) $billingAddress['address2'],
            'billing_city' => (string) $billingAddress['city'],
            'billing_state' => (string) $billingAddress['state'],
            'billing_postcode' => (string) $billingAddress['postcode'],
            'billing_country' => (string) $billingAddress['country'],
        ];
    }
}

if (!function_exists('krepling_wc_block_payment_service_payload')) {
    function krepling_wc_block_payment_service_payload(WC_Order $order, array $validatedCard)
    {
        $expiryParts = krepling_wc_block_payment_expiry_parts($validatedCard['expiry']);
        $basePayload = krepling_wc_block_payment_service_payload_base(
            $order,
            (string) ($validatedCard['card_holder_name'] ?? ($validatedCard['card_name'] ?? ''))
        );

        if (is_wp_error($basePayload)) {
            return $basePayload;
        }

        if ($expiryParts['month'] === '' || $expiryParts['year'] === '') {
            return new WP_Error(
                'krepling_block_payment_invalid_expiry',
                'Enter a valid expiration date.',
                ['status' => 422, 'card_details_status' => 1]
            );
        }

        return array_merge($basePayload, [
            'card_number' => (string) $validatedCard['number'],
            'expiry_month' => (string) $expiryParts['month'],
            'expiry_year' => (string) $expiryParts['year'],
            'cvv' => (string) $validatedCard['cvv'],
        ]);
    }
}

if (!function_exists('krepling_wc_block_payment_tokenized_service_payload')) {
    function krepling_wc_block_payment_tokenized_service_payload(WC_Order $order, array $tokenizedCard)
    {
        $basePayload = krepling_wc_block_payment_service_payload_base(
            $order,
            (string) ($tokenizedCard['card_holder_name'] ?? '')
        );

        if (is_wp_error($basePayload)) {
            return $basePayload;
        }

        return array_merge($basePayload, [
            'customerId' => sanitize_text_field((string) ($tokenizedCard['customer_id'] ?? '')),
            'paymentMethodId' => sanitize_text_field((string) ($tokenizedCard['payment_method_id'] ?? '')),
        ]);
    }
}

if (!function_exists('krepling_wc_block_payment_tokenized_meta')) {
    function krepling_wc_block_payment_tokenized_meta(WC_Order $order, array $tokenizedCard)
    {
        $paymentMethodId = sanitize_text_field((string) ($tokenizedCard['payment_method_id'] ?? ''));
        $identifiers = function_exists('krepling_subscriptions_split_payment_identifier')
            ? krepling_subscriptions_split_payment_identifier($paymentMethodId)
            : [
                'payment_method_id' => $paymentMethodId,
                'card_id' => '',
            ];
        $normalizedCardBrand = function_exists('krepling_subscriptions_normalize_card_type')
            ? krepling_subscriptions_normalize_card_type((string) ($tokenizedCard['card_brand'] ?? $tokenizedCard['card_type'] ?? ''))
            : sanitize_text_field((string) ($tokenizedCard['card_brand'] ?? $tokenizedCard['card_type'] ?? ''));
        $normalizedCardType = function_exists('krepling_subscriptions_gateway_card_type_from_token')
            ? krepling_subscriptions_gateway_card_type_from_token($normalizedCardBrand)
            : sanitize_key((string) ($tokenizedCard['card_type'] ?? ''));

        return [
            'user_id' => absint($order->get_customer_id()),
            'email' => sanitize_email((string) $order->get_billing_email()),
            'customer_id' => sanitize_text_field((string) ($tokenizedCard['customer_id'] ?? '')),
            'payment_method_id' => sanitize_text_field((string) ($identifiers['payment_method_id'] ?? '')),
            'card_id' => sanitize_text_field((string) ($identifiers['card_id'] ?? '')),
            'card_name' => sanitize_text_field((string) ($tokenizedCard['card_holder_name'] ?? '')),
            'card_type' => sanitize_key((string) $normalizedCardType),
            'card_brand' => sanitize_text_field((string) $normalizedCardBrand),
            'card_expiry_month' => sanitize_text_field((string) ($tokenizedCard['card_expiry_month'] ?? '')),
            'card_expiry_year' => sanitize_text_field((string) ($tokenizedCard['card_expiry_year'] ?? '')),
            'card_expiry' => (
                !empty($tokenizedCard['card_expiry_month']) &&
                !empty($tokenizedCard['card_expiry_year'])
            )
                ? sprintf(
                    '%02d/%02d',
                    absint($tokenizedCard['card_expiry_month']),
                    absint(substr((string) $tokenizedCard['card_expiry_year'], -2))
                )
                : '',
            'masked_card' => !empty($tokenizedCard['card_last4'])
                ? '**** **** **** ' . sanitize_text_field((string) $tokenizedCard['card_last4'])
                : '',
            'card_last4' => sanitize_text_field((string) ($tokenizedCard['card_last4'] ?? '')),
            'payment_source' => 'wc_token',
        ];
    }
}

if (!function_exists('krepling_wc_block_payment_store_tokenized_payment_token')) {
    function krepling_wc_block_payment_store_tokenized_payment_token(WC_Order $order, array $tokenizedCard)
    {
        if (
            !function_exists('krepling_subscriptions_upsert_payment_token') ||
            !function_exists('krepling_subscriptions_attach_payment_token_to_order')
        ) {
            return 0;
        }

        $tokenMeta = krepling_wc_block_payment_tokenized_meta($order, $tokenizedCard);
        $paymentTokenId = absint(krepling_subscriptions_upsert_payment_token($order, $tokenMeta));

        if (
            $paymentTokenId > 0 &&
            function_exists('krepling_subscriptions_get_payment_token_object')
        ) {
            $paymentToken = krepling_subscriptions_get_payment_token_object($paymentTokenId);
            if ($paymentToken instanceof WC_Payment_Token) {
                krepling_subscriptions_attach_payment_token_to_order($order, $paymentToken);
            }
        }

        krepling_wc_block_debug_log('wcBlockPayment tokenized_token_sync', [
            'order_id' => $order->get_id(),
            'customer_id' => absint($order->get_customer_id()),
            'payment_token_id' => $paymentTokenId,
            'customer_identifier_present' => !empty($tokenMeta['customer_id']),
            'payment_method_identifier_present' => !empty($tokenMeta['payment_method_id']),
        ]);

        return $paymentTokenId;
    }
}

if (!function_exists('krepling_wc_block_payment_saved_method_meta')) {
    function krepling_wc_block_payment_saved_method_meta(WC_Order $order, WC_Payment_Token $paymentToken)
    {
        $tokenMeta = function_exists('krepling_subscriptions_payment_token_to_meta')
            ? krepling_subscriptions_payment_token_to_meta(
                $paymentToken,
                [
                    'user_id' => absint($order->get_customer_id()),
                    'email' => sanitize_email((string) $order->get_billing_email()),
                    'payment_source' => 'wc_token',
                ]
            )
            : [];

        if (function_exists('krepling_subscriptions_enrich_recurring_meta_from_customer_tokens')) {
            $tokenMeta = krepling_subscriptions_enrich_recurring_meta_from_customer_tokens($tokenMeta);
        }

        if (function_exists('krepling_subscriptions_normalize_payment_identifiers')) {
            $tokenMeta = krepling_subscriptions_normalize_payment_identifiers($tokenMeta);
        }

        $sessionUserDetail = function_exists('krepling_wc_session_user_detail')
            ? krepling_wc_session_user_detail()
            : null;
        $sessionLoginEmail = function_exists('krepling_wc_session_login_email')
            ? sanitize_email((string) krepling_wc_session_login_email())
            : '';
        $resolvedPaymentMethod = null;
        $tokenValue = method_exists($paymentToken, 'get_token')
            ? sanitize_text_field((string) $paymentToken->get_token())
            : '';

        if (
            is_object($sessionUserDetail) &&
            function_exists('krepling_find_payment_method')
        ) {
            $candidateCardIds = array_values(array_unique(array_filter([
                sanitize_text_field((string) ($tokenMeta['payment_method_id'] ?? '')),
                sanitize_text_field((string) ($tokenMeta['card_id'] ?? '')),
                $tokenValue,
            ], static function ($value) {
                return $value !== '';
            })));

            foreach ($candidateCardIds as $candidateCardId) {
                $resolvedPaymentMethod = krepling_find_payment_method($sessionUserDetail, $candidateCardId);
                if (is_object($resolvedPaymentMethod)) {
                    break;
                }
            }
        }

        if (
            !is_object($resolvedPaymentMethod) &&
            function_exists('krepling_subscriptions_payment_token_to_saved_method')
        ) {
            $resolvedPaymentMethod = krepling_subscriptions_payment_token_to_saved_method(
                $paymentToken,
                $tokenMeta
            );
        }

        if (
            is_object($resolvedPaymentMethod) &&
            function_exists('krepling_subscriptions_payment_method_to_meta')
        ) {
            $resolvedMeta = krepling_subscriptions_payment_method_to_meta(
                $resolvedPaymentMethod,
                [
                    'email' => $sessionLoginEmail !== ''
                        ? $sessionLoginEmail
                        : sanitize_email((string) ($tokenMeta['email'] ?? $order->get_billing_email())),
                    'user_id' => absint($tokenMeta['user_id'] ?? $order->get_customer_id()),
                    'customer_id' => sanitize_text_field((string) ($tokenMeta['customer_id'] ?? '')),
                    'payment_method_id' => sanitize_text_field((string) ($tokenMeta['payment_method_id'] ?? '')),
                    'card_id' => sanitize_text_field((string) ($tokenMeta['card_id'] ?? '')),
                    'payment_source' => 'wc_token',
                ]
            );

            if (function_exists('krepling_subscriptions_merge_selected_payment_meta_with_sources')) {
                $tokenMeta = krepling_subscriptions_merge_selected_payment_meta_with_sources(
                    $resolvedMeta,
                    $tokenMeta,
                    'wc_token'
                );
            } else {
                $tokenMeta = array_merge($tokenMeta, $resolvedMeta);
            }
        }

        if (function_exists('krepling_subscriptions_normalize_payment_identifiers')) {
            $tokenMeta = krepling_subscriptions_normalize_payment_identifiers($tokenMeta);
        }

        $resolvedCustomerId = sanitize_text_field((string) ($tokenMeta['customer_id'] ?? ''));
        if ($resolvedCustomerId === '' && is_object($resolvedPaymentMethod)) {
            $resolvedCustomerId = sanitize_text_field((string) ($resolvedPaymentMethod->customerId ?? ''));
        }

        if (
            $resolvedCustomerId === '' &&
            function_exists('krepling_subscriptions_ensure_customer_id')
        ) {
            $resolvedCustomerId = krepling_subscriptions_ensure_customer_id(
                array_merge($tokenMeta, [
                    'customer_id' => $resolvedCustomerId,
                ]),
                $order
            );
        }

        if ($resolvedCustomerId !== '') {
            $tokenMeta['customer_id'] = $resolvedCustomerId;
        }

        if (
            empty($tokenMeta['card_name']) &&
            is_object($resolvedPaymentMethod)
        ) {
            $tokenMeta['card_name'] = trim(
                sanitize_text_field((string) ($resolvedPaymentMethod->cardHolderFirstName ?? '')) . ' ' .
                sanitize_text_field((string) ($resolvedPaymentMethod->cardHolderLastName ?? ''))
            );
        }

        krepling_wc_block_debug_log('wcBlockPayment saved_method_meta', [
            'order_id' => $order->get_id(),
            'payment_token_id' => absint($paymentToken->get_id()),
            'token_value' => $tokenValue !== '',
            'resolved_from_session' => is_object($resolvedPaymentMethod),
            'customer_id_present' => !empty($tokenMeta['customer_id']),
            'payment_method_id_present' => !empty($tokenMeta['payment_method_id']),
            'card_id_present' => !empty($tokenMeta['card_id']),
        ]);

        return $tokenMeta;
    }
}

if (!function_exists('krepling_wc_block_payment_saved_method_payload')) {
    function krepling_wc_block_payment_saved_method_payload(WC_Order $order, WC_Payment_Token $paymentToken)
    {
        $tokenMeta = function_exists('krepling_wc_block_payment_saved_method_meta')
            ? krepling_wc_block_payment_saved_method_meta($order, $paymentToken)
            : [];

        $customerId = sanitize_text_field((string) ($tokenMeta['customer_id'] ?? ''));
        $paymentMethodId = sanitize_text_field((string) ($tokenMeta['payment_method_id'] ?? ''));

        if ($customerId === '' || $paymentMethodId === '') {
            return new WP_Error(
                'krepling_block_payment_missing_saved_method_identifiers',
                'This saved payment method is missing the reusable Krepling identifiers required for one-time payment. Enter the card details again once to reconnect it.',
                ['status' => 422, 'card_details_status' => 1]
            );
        }

        $basePayload = krepling_wc_block_payment_service_payload_base(
            $order,
            (string) ($tokenMeta['card_name'] ?? '')
        );

        if (is_wp_error($basePayload)) {
            return $basePayload;
        }

        return array_merge($basePayload, [
            'payment_method_type' => 'card',
            'customerId' => $customerId,
            'paymentMethodId' => $paymentMethodId,
        ]);
    }
}

if (!function_exists('krepling_wc_block_payment_payload')) {
    function krepling_wc_block_payment_payload(WC_Order $order, array $validatedCard)
    {
        $settings = get_option('woocommerce_krepling_settings', []);
        $merchantId = trim((string) ($settings['merchant_id'] ?? ''));
        $secretId = trim((string) ($settings['secret_id'] ?? ''));

        if ($merchantId === '' || $secretId === '') {
            return new WP_Error('krepling_block_payment_not_configured', 'Krepling payment is not configured correctly. Please contact the store administrator.', ['status' => 500, 'card_details_status' => 1]);
        }

        $email = sanitize_email((string) $order->get_billing_email());
        $phone = preg_replace('/\D+/', '', (string) $order->get_billing_phone());
        $countryCode = krepling_wc_block_payment_country_dial_code($order->get_billing_country());
        $fullName = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
        $totals = krepling_wc_block_payment_order_totals($order);
        $productName = krepling_wc_block_payment_first_product_name($order);
        $currency = $order->get_currency() ?: get_woocommerce_currency();
        $currencySymbol = get_woocommerce_currency_symbol($currency);
        $identifierState = krepling_resolve_account_identifier_state($email, $phone, $countryCode);

        if ($fullName === '') {
            $fullName = $validatedCard['card_holder_name'];
        }

        return array_merge([
            'Id' => 0,
            'EmailId' => null,
            'Phone' => null,
            'CountryCode' => null,
            'FullName' => $fullName,
            'CompanyFullName' => '',
            'CardHolderName' => $validatedCard['card_holder_name'],
            'CardNumber' => krepling_wc_block_payment_encrypt_value($validatedCard['number'], $merchantId),
            'CardValidityDate' => krepling_wc_block_payment_encrypt_value($validatedCard['expiry'], $merchantId),
            'CardCVVNumber' => krepling_wc_block_payment_encrypt_value($validatedCard['cvv'], $merchantId),
            'Password' => null,
            'MerchantId' => $merchantId,
            'SecretKey' => $secretId,
            'SwitchStatus' => false,
            'UserName' => null,
            'Address' => '',
            'Address2' => '',
            'Email' => null,
            'Currency' => $currency,
            'Amount' => (string) $totals['total'],
            'IsDefault' => false,
            'AddressId' => null,
            'CardType' => $validatedCard['card_type'],
            'Price' => (float) $totals['total'],
            'Size' => 0,
            'ProductName' => $productName,
            'Quantity' => (int) $totals['quantity'],
            'CheckoutAddress' => null,
            'StreetAddress1' => '',
            'SecondAddress1' => '',
            'Country1' => '',
            'StreetAddress2' => '',
            'SecondAddress2' => '',
            'Country2' => '',
            'StreetAddress3' => '',
            'SecondAddress3' => '',
            'Country3' => '',
            'CardHolderFullName' => $validatedCard['card_holder_name'],
            'SubTotal' => (float) $totals['subtotal'],
            'Shipping' => (float) $totals['shipping'],
            'Total' => (float) $totals['total'],
            'FromLogin' => 'No',
            'DeliveryAddress1' => '',
            'DeliveryAddress2' => '',
            'City' => '',
            'State' => '',
            'ZipCode' => '',
            'Country' => '',
            'BillingAddress' => false,
            'BillingAddress1' => '',
            'BillingAddress2' => '',
            'BillingZip' => '',
            'BillingCity' => '',
            'BillingState' => '',
            'BillingCountry' => '',
            'IsPhoneVerified' => false,
            'IsEmailVerified' => true,
            'PhoneSetDefault' => false,
            'EmailSetDefault' => false,
            'CurrencySymbol' => $currencySymbol,
        ], krepling_account_identifier_payload_fields($identifierState));
    }
}

if (!function_exists('krepling_wc_block_payment_authorization_payload')) {
    function krepling_wc_block_payment_authorization_payload(WC_Order $order, array $validatedCard)
    {
        $settings = get_option('woocommerce_krepling_settings', []);
        $merchantId = trim((string) ($settings['merchant_id'] ?? ''));

        if ($merchantId === '') {
            return new WP_Error(
                'krepling_block_payment_not_configured',
                'Krepling payment is not configured correctly. Please contact the store administrator.',
                ['status' => 500, 'card_details_status' => 1]
            );
        }

        $deliveryAddress = krepling_wc_block_payment_order_address($order, 'shipping');
        $billingAddress = krepling_wc_block_payment_order_address($order, 'billing');
        $totals = krepling_wc_block_payment_order_totals($order);
        $currency = $order->get_currency() ?: get_woocommerce_currency();
        $currencySymbol = get_woocommerce_currency_symbol($currency);
        $email = sanitize_email((string) $order->get_billing_email());
        $phone = preg_replace('/\D+/', '', (string) $order->get_billing_phone());
        $countryCode = krepling_wc_block_payment_country_dial_code(
            $order->get_billing_country() ?: $billingAddress['country']
        );
        $fullName = krepling_wc_block_payment_order_full_name($order, $validatedCard);

        if (!is_email($email)) {
            return new WP_Error(
                'krepling_block_payment_missing_email',
                'Enter a valid email address.',
                ['status' => 422, 'card_details_status' => 1]
            );
        }

        if ($fullName === '') {
            return new WP_Error(
                'krepling_block_payment_missing_name',
                'Enter your full name.',
                ['status' => 422, 'card_details_status' => 1]
            );
        }

        if (
            $deliveryAddress['address1'] === '' ||
            $deliveryAddress['city'] === '' ||
            $deliveryAddress['postcode'] === '' ||
            $deliveryAddress['country'] === '' ||
            $deliveryAddress['region'] === ''
        ) {
            return new WP_Error(
                'krepling_block_payment_missing_address',
                'Enter a complete address before placing the order.',
                ['status' => 422, 'card_details_status' => 1]
            );
        }

        if ($phone === '') {
            return new WP_Error(
                'krepling_block_payment_missing_phone',
                'Enter a valid phone number.',
                ['status' => 422, 'card_details_status' => 1]
            );
        }

        $cardHolderName = preg_split('/\s+/', trim((string) $validatedCard['card_holder_name']), 2);

        $eCom = [];
        if ($validatedCard['cvv'] !== '') {
            $eCom['cvc2'] = krepling_wc_block_payment_encrypt_value($validatedCard['cvv'], $merchantId);
        }

        return [
            'data' => [
                'id' => null,
                'type' => 'authorisations',
                'attributes' => [
                    'amount' => [
                        'currency' => $currency,
                        'value' => $totals['total'],
                        'symbol' => $currencySymbol,
                    ],
                    'transactionDate' => gmdate('Y-m-d\TH:i:s\Z'),
                    'expiryDate' => krepling_wc_block_payment_encrypt_value($validatedCard['expiry'], $merchantId),
                    'transactionType' => '00',
                    'externalReference' => 'US123550023',
                    // Do not send placeholder 3DS fields on the legacy authorisation path.
                    'eCom' => $eCom,
                    'pos' => ['posCondition' => '59'],
                    'messageTypeId' => '0200',
                    'cardNumber' => krepling_wc_block_payment_encrypt_value($validatedCard['number'], $merchantId),
                    'avs' => [
                        'postCode' => $deliveryAddress['postcode'],
                        'streetAddress' => $deliveryAddress['address1'],
                    ],
                    'CardHolderFirstName' => $cardHolderName[0] ?? '',
                    'CardHolderLastName' => $cardHolderName[1] ?? '',
                    'CardHolderFullName' => $validatedCard['card_holder_name'],
                    'Email' => $email,
                    'Phone' => $phone,
                    'CountryCode' => $countryCode,
                    'FullName' => $fullName,
                    'Address' => $deliveryAddress['address1'],
                    'Address1' => $deliveryAddress['address2'],
                    'City' => $deliveryAddress['city'],
                    'State' => $deliveryAddress['region'],
                    'ZipCode' => $deliveryAddress['postcode'],
                    'Country' => $deliveryAddress['country'],
                    'BillingAddress' => $billingAddress['address1'],
                    'BillingAddress1' => $billingAddress['address2'],
                    'BillingCity' => $billingAddress['city'],
                    'BillingState' => $billingAddress['region'],
                    'BillingZipCode' => $billingAddress['postcode'],
                    'BillingCountry' => $billingAddress['country'],
                    'UserId' => '',
                    'AddressId' => '0',
                    'CardType' => $validatedCard['card_type'],
                    'PaymentStatus' => false,
                    'CardId' => '',
                    'CardToken' => null,
                    'MaskedCardNumber' => null,
                    'TransactionStatus' => 'Pending',
                    'TransactionId' => null,
                ],
                'links' => null,
                'relationships' => [
                    'merchant' => [
                        'data' => [
                            'type' => 'merchants',
                            'id' => $merchantId,
                        ],
                        'links' => null,
                    ],
                    'originalAuth' => null,
                ],
            ],
        ];
    }
}

if (!function_exists('krepling_wc_block_payment_normalize_payment_data')) {
    function krepling_wc_block_payment_normalize_payment_data(array $paymentData)
    {
        if (function_exists('krepling_subscriptions_normalize_store_api_payment_data')) {
            return krepling_subscriptions_normalize_store_api_payment_data($paymentData);
        }

        return $paymentData;
    }
}

if (!function_exists('krepling_wc_block_payment_token_id')) {
    function krepling_wc_block_payment_token_id(array $paymentData, $gatewayId = 'krepling')
    {
        $paymentData = krepling_wc_block_payment_normalize_payment_data($paymentData);

        if (function_exists('krepling_subscriptions_block_payment_token_id')) {
            return absint(krepling_subscriptions_block_payment_token_id($paymentData, $gatewayId));
        }

        $gatewayId = sanitize_key((string) $gatewayId);
        $candidateKeys = [
            'wc-' . $gatewayId . '-payment-token',
            'payment_token',
            'wc_payment_token',
            'token',
        ];

        foreach ($candidateKeys as $key) {
            if (!isset($paymentData[$key]) || is_array($paymentData[$key])) {
                continue;
            }

            $tokenId = absint($paymentData[$key]);
            if ($tokenId > 0) {
                return $tokenId;
            }
        }

        return 0;
    }
}

if (!function_exists('krepling_wc_block_payment_source')) {
    function krepling_wc_block_payment_source(array $paymentData)
    {
        $paymentData = krepling_wc_block_payment_normalize_payment_data($paymentData);

        if (function_exists('krepling_subscriptions_get_block_payment_source')) {
            return sanitize_key((string) krepling_subscriptions_get_block_payment_source($paymentData));
        }

        $source = sanitize_key((string) ($paymentData['payment_source'] ?? ''));
        if (in_array($source, ['saved_card', 'new_card'], true)) {
            return $source;
        }

        if (krepling_wc_block_payment_token_id($paymentData) > 0) {
            return 'saved_card';
        }

        $cardId = sanitize_text_field((string) krepling_wc_block_payment_data_value($paymentData, ['cardIdNum', 'card_id']));
        if ($cardId !== '') {
            return 'saved_card';
        }

        $cardNumber = preg_replace('/\D+/', '', (string) ($paymentData['card_number'] ?? ''));

        return $cardNumber !== '' ? 'new_card' : '';
    }
}

if (!function_exists('krepling_wc_block_payment_resolve_token')) {
    function krepling_wc_block_payment_resolve_token(WC_Order $order, array $paymentData, $gatewayId = 'krepling')
    {
        $paymentTokenId = krepling_wc_block_payment_token_id($paymentData, $gatewayId);

        if ($paymentTokenId < 1) {
            return null;
        }

        if (function_exists('krepling_subscriptions_resolve_wc_payment_token_for_order')) {
            return krepling_subscriptions_resolve_wc_payment_token_for_order($order, $paymentTokenId, $gatewayId);
        }

        if (!class_exists('WC_Payment_Tokens')) {
            return null;
        }

        $paymentToken = WC_Payment_Tokens::get($paymentTokenId);
        if (!($paymentToken instanceof WC_Payment_Token)) {
            return null;
        }

        return $paymentToken;
    }
}

if (!function_exists('krepling_wc_block_payment_saved_card_id')) {
    function krepling_wc_block_payment_saved_card_id(array $paymentData, ?WC_Order $order = null, $paymentToken = null)
    {
        $paymentData = krepling_wc_block_payment_normalize_payment_data($paymentData);
        $cardId = sanitize_text_field((string) krepling_wc_block_payment_data_value($paymentData, ['cardIdNum', 'card_id']));

        if ($cardId !== '') {
            return $cardId;
        }

        if (!($paymentToken instanceof WC_Payment_Token) && $order instanceof WC_Order) {
            $paymentToken = krepling_wc_block_payment_resolve_token($order, $paymentData);
        }

        if ($paymentToken instanceof WC_Payment_Token) {
            if (function_exists('krepling_subscriptions_payment_token_to_saved_method')) {
                $savedMethod = krepling_subscriptions_payment_token_to_saved_method($paymentToken);
                if (is_object($savedMethod) && !empty($savedMethod->cardId)) {
                    return sanitize_text_field((string) $savedMethod->cardId);
                }
            }

            if (function_exists('krepling_subscriptions_payment_token_to_meta')) {
                $tokenMeta = krepling_subscriptions_payment_token_to_meta($paymentToken);
                $cardId = sanitize_text_field((string) ($tokenMeta['card_id'] ?? ''));
                if ($cardId !== '') {
                    return $cardId;
                }

                $paymentMethodId = sanitize_text_field((string) ($tokenMeta['payment_method_id'] ?? ''));
                if ($paymentMethodId !== '') {
                    return $paymentMethodId;
                }
            }
        }

        return '';
    }
}

if (!function_exists('krepling_wc_block_payment_saved_card_selection')) {
    function krepling_wc_block_payment_saved_card_selection(array $paymentData, ?WC_Order $order = null)
    {
        $paymentData = krepling_wc_block_payment_normalize_payment_data($paymentData);
        $paymentToken = $order instanceof WC_Order
            ? krepling_wc_block_payment_resolve_token($order, $paymentData)
            : null;
        $cardId = krepling_wc_block_payment_saved_card_id($paymentData, $order, $paymentToken);
        $cvv = preg_replace(
            '/\D+/',
            '',
            (string) krepling_wc_block_payment_data_value($paymentData, ['userCardCvv', 'txtCVVNumberId', 'card_cvv_number'])
        );

        if ($cardId === '') {
            return new WP_Error(
                'krepling_block_payment_invalid_saved_card',
                'Invalid payment card selected.',
                ['status' => 422, 'card_details_status' => 1]
            );
        }

        if (!($paymentToken instanceof WC_Payment_Token) && !preg_match('/^\d{3,4}$/', $cvv)) {
            return new WP_Error(
                'krepling_block_payment_invalid_saved_card_cvv',
                'Fill in your security code',
                ['status' => 422, 'card_details_status' => 1]
            );
        }

        return [
            'card_id' => $cardId,
            'cvv' => $cvv,
            'payment_token' => $paymentToken,
        ];
    }
}

if (!function_exists('krepling_wc_block_payment')) {
    function krepling_wc_block_payment(WC_Order $order, array $paymentData = [])
    {
        $paymentData = krepling_wc_block_payment_normalize_payment_data($paymentData);
        $buildResponse = static function (array $args = []) use ($order) {
            return [
                'status' => isset($args['status']) ? (int) $args['status'] : 500,
                'message' => isset($args['message']) ? (string) $args['message'] : 'Payment failed',
                'card_details_status' => isset($args['card_details_status']) ? (int) $args['card_details_status'] : 1,
                'thankyou_url' => $args['thankyou_url'] ?? null,
                'order_id' => $order->get_id(),
                'order_key' => $order->get_order_key(),
                'result_type' => isset($args['result_type']) ? sanitize_key((string) $args['result_type']) : '',
                'retryable' => !empty($args['retryable']),
                'error_code' => isset($args['error_code']) ? sanitize_key((string) $args['error_code']) : '',
                'payment_status' => isset($args['payment_status']) ? sanitize_key((string) $args['payment_status']) : '',
                'provider_response_code' => isset($args['provider_response_code']) ? sanitize_text_field((string) $args['provider_response_code']) : '',
            ];
        };
        // A retry after a dropped connection must not charge the same cart twice.
        $alreadyPaid = krepling_already_paid_response($order);
        if ($alreadyPaid !== null) {
            return $buildResponse($alreadyPaid);
        }

        $sanitizeMessage = static function ($message, $fallback = 'Payment failed') {
            $message = is_scalar($message) ? trim(wp_strip_all_tags((string) $message)) : '';
            return $message !== '' ? $message : $fallback;
        };
        $extractRemoteSummary = static function (array $decodedResponse) use ($sanitizeMessage) {
            return [
                'payment_id' => isset($decodedResponse['payment']['id'])
                    ? sanitize_text_field((string) $decodedResponse['payment']['id'])
                    : '',
                'provider_transaction_id' => isset($decodedResponse['provider']['transaction_id'])
                    ? sanitize_text_field((string) $decodedResponse['provider']['transaction_id'])
                    : '',
                'reference' => isset($decodedResponse['payment']['external_order_reference'])
                    ? sanitize_text_field((string) $decodedResponse['payment']['external_order_reference'])
                    : '',
                'payment_status' => isset($decodedResponse['payment']['status'])
                    ? sanitize_key((string) $decodedResponse['payment']['status'])
                    : '',
                'provider_response_code' => isset($decodedResponse['provider']['response_code'])
                    ? sanitize_text_field((string) $decodedResponse['provider']['response_code'])
                    : '',
                'message' => $sanitizeMessage(
                    $decodedResponse['message'] ?? '',
                    ''
                ),
            ];
        };
        $persistResultState = static function ($resultType, $message, array $remoteSummary = [], array $extra = []) use ($order) {
            $order->update_meta_data('_krepling_wc_block_last_result_type', sanitize_key((string) $resultType));
            $order->update_meta_data('_krepling_wc_block_last_message', sanitize_text_field((string) $message));
            $order->update_meta_data('_krepling_wc_block_last_error_code', sanitize_key((string) ($extra['error_code'] ?? '')));
            $order->update_meta_data('_krepling_wc_block_last_http_code', (int) ($extra['http_code'] ?? 0));
            $order->update_meta_data('_krepling_wc_block_last_retryable', !empty($extra['retryable']) ? 'yes' : 'no');
            $order->update_meta_data('_krepling_wc_block_last_payment_status', sanitize_key((string) ($remoteSummary['payment_status'] ?? '')));
            $order->update_meta_data('_krepling_wc_block_last_provider_response_code', sanitize_text_field((string) ($remoteSummary['provider_response_code'] ?? '')));

            if (!empty($remoteSummary['reference'])) {
                $order->update_meta_data('_krepling_wc_block_payment_reference', $remoteSummary['reference']);
            }

            if (!empty($remoteSummary['payment_id'])) {
                $order->update_meta_data('_krepling_wc_block_payment_id', $remoteSummary['payment_id']);
            }

            if (!empty($remoteSummary['provider_transaction_id'])) {
                $order->update_meta_data('_krepling_wc_block_provider_transaction_id', $remoteSummary['provider_transaction_id']);
            }
        };
        $addInternalNote = static function ($message) use ($order) {
            $message = trim((string) $message);

            if ($message !== '') {
                $order->add_order_note($message);
            }
        };
        $paymentSource = krepling_wc_block_payment_source($paymentData);
        $selectedPaymentToken = krepling_wc_block_payment_resolve_token($order, $paymentData);
        $selectedCardId = krepling_wc_block_payment_saved_card_id($paymentData, $order, $selectedPaymentToken);

        krepling_wc_block_debug_log('wcBlockPayment begin', [
            'order_id' => $order->get_id(),
            'payment_data_keys' => array_keys($paymentData),
            'payment_data' => krepling_wc_block_mask_sensitive($paymentData),
            'billing_email_present' => $order->get_billing_email() !== '',
            'billing_phone_present' => $order->get_billing_phone() !== '',
            'payment_source' => $paymentSource,
            'selected_card_id_present' => $selectedCardId !== '',
            'payment_token_id' => $selectedPaymentToken instanceof WC_Payment_Token ? absint($selectedPaymentToken->get_id()) : 0,
        ]);

        if ($order->is_paid()) {
            return $buildResponse([
                'status' => 1,
                'message' => 'Payment already processed for this order.',
                'thankyou_url' => $order->get_checkout_order_received_url(),
                'result_type' => 'already_paid',
            ]);
        }

        if ('processing' === sanitize_key((string) $order->get_meta('_krepling_wc_block_last_result_type', true))) {
            return $buildResponse([
                'status' => 1,
                'message' => 'Payment is already processing for this order.',
                'thankyou_url' => $order->get_checkout_order_received_url(),
                'result_type' => 'processing',
            ]);
        }

        $paymentRequest = null;
        $paymentMode = 'services_one_time_payment';
        $paymentEndpointPath = '/checkout/one-time-payment';
        $paymentConfirmationNote = 'Krepling block payment confirmed via services one-time payment.';
        $tokenizedCard = null;
        if ($selectedPaymentToken instanceof WC_Payment_Token) {
            $paymentRequest = krepling_wc_block_payment_saved_method_payload($order, $selectedPaymentToken);

            if (is_wp_error($paymentRequest)) {
                $persistResultState(
                    'validation_error',
                    $paymentRequest->get_error_message(),
                    [],
                    [
                        'error_code' => $paymentRequest->get_error_code(),
                        'http_code' => (int) ($paymentRequest->get_error_data()['status'] ?? 422),
                    ]
                );
                $order->save();
                krepling_wc_block_debug_log('wcBlockPayment saved_method_payload_error', [
                    'order_id' => $order->get_id(),
                    'code' => $paymentRequest->get_error_code(),
                    'message' => $paymentRequest->get_error_message(),
                    'payment_token_id' => absint($selectedPaymentToken->get_id()),
                ]);

                return $buildResponse([
                    'status' => (int) ($paymentRequest->get_error_data()['status'] ?? 422),
                    'message' => $paymentRequest->get_error_message(),
                    'card_details_status' => (int) ($paymentRequest->get_error_data()['card_details_status'] ?? 1),
                    'result_type' => 'validation_error',
                    'error_code' => $paymentRequest->get_error_code(),
                ]);
            }

            $paymentMode = 'services_saved_method';
            $paymentConfirmationNote = 'Krepling block payment confirmed via services saved payment method.';
        } elseif ('saved_card' === $paymentSource || $selectedCardId !== '') {
            $auth = function_exists('krepling_subscriptions_get_auth_context')
                ? krepling_subscriptions_get_auth_context()
                : null;

            if (!is_array($auth)) {
                $persistResultState(
                    'authentication_required',
                    'Sign in to your Krepling account before using a saved payment method.',
                    [],
                    [
                        'error_code' => 'krepling_block_payment_auth_required',
                        'http_code' => 401,
                    ]
                );
                $order->save();

                return $buildResponse([
                    'status' => 401,
                    'message' => 'Sign in to your Krepling account before using a saved payment method.',
                    'result_type' => 'authentication_required',
                    'error_code' => 'krepling_block_payment_auth_required',
                ]);
            }

            $savedCardSelection = krepling_wc_block_payment_saved_card_selection($paymentData, $order);
            if (is_wp_error($savedCardSelection)) {
                $persistResultState(
                    'validation_error',
                    $savedCardSelection->get_error_message(),
                    [],
                    [
                        'error_code' => $savedCardSelection->get_error_code(),
                        'http_code' => (int) ($savedCardSelection->get_error_data()['status'] ?? 422),
                    ]
                );
                $order->save();
                krepling_wc_block_debug_log('wcBlockPayment saved_card_validation_error', [
                    'order_id' => $order->get_id(),
                    'code' => $savedCardSelection->get_error_code(),
                    'message' => $savedCardSelection->get_error_message(),
                ]);

                return $buildResponse([
                    'status' => (int) ($savedCardSelection->get_error_data()['status'] ?? 422),
                    'message' => $savedCardSelection->get_error_message(),
                    'card_details_status' => (int) ($savedCardSelection->get_error_data()['card_details_status'] ?? 1),
                    'result_type' => 'validation_error',
                    'error_code' => $savedCardSelection->get_error_code(),
                ]);
            }

            $selectedPaymentMethod = (
                $savedCardSelection['payment_token'] instanceof WC_Payment_Token &&
                function_exists('krepling_subscriptions_payment_token_to_saved_method')
            )
                ? krepling_subscriptions_payment_token_to_saved_method($savedCardSelection['payment_token'])
                : null;

            if (!is_object($selectedPaymentMethod) && function_exists('krepling_find_payment_method')) {
                $selectedPaymentMethod = krepling_find_payment_method($auth['user_detail'], $savedCardSelection['card_id']);
            }

            if (!is_object($selectedPaymentMethod)) {
                $persistResultState(
                    'validation_error',
                    'Invalid payment card selected.',
                    [],
                    [
                        'error_code' => 'krepling_block_payment_invalid_saved_card',
                        'http_code' => 422,
                    ]
                );
                $order->save();

                return $buildResponse([
                    'status' => 422,
                    'message' => 'Invalid payment card selected.',
                    'result_type' => 'validation_error',
                    'error_code' => 'krepling_block_payment_invalid_saved_card',
                ]);
            }

            try {
                $meta = (
                    $savedCardSelection['payment_token'] instanceof WC_Payment_Token &&
                    function_exists('krepling_subscriptions_payment_token_to_meta')
                )
                    ? krepling_subscriptions_payment_token_to_meta(
                        $savedCardSelection['payment_token'],
                        [
                            'email' => sanitize_email((string) ($auth['login_email'] ?? '')),
                            'user_id' => absint($auth['user_id'] ?? 0),
                            'payment_source' => 'wc_token',
                        ]
                    )
                    : null;

                if (!is_array($meta)) {
                    $meta = function_exists('krepling_subscriptions_payment_method_to_meta')
                        ? krepling_subscriptions_payment_method_to_meta(
                            $selectedPaymentMethod,
                            [
                                'email' => sanitize_email((string) ($auth['login_email'] ?? '')),
                                'user_id' => absint($auth['user_id'] ?? 0),
                                'payment_source' => 'saved_card',
                            ]
                        )
                        : [
                            'card_id' => sanitize_text_field((string) ($savedCardSelection['card_id'] ?? '')),
                            'card_type' => sanitize_key((string) ($selectedPaymentMethod->cardType ?? '')),
                            'card_name' => trim(((string) ($selectedPaymentMethod->cardHolderFirstName ?? '')) . ' ' . ((string) ($selectedPaymentMethod->cardHolderLastName ?? ''))),
                            'card_expiry' => sanitize_text_field((string) ($selectedPaymentMethod->expiryDate ?? '')),
                            'email' => sanitize_email((string) ($auth['login_email'] ?? '')),
                            'user_id' => absint($auth['user_id'] ?? 0),
                            'payment_source' => 'saved_card',
                        ];
                }

                if (
                    $savedCardSelection['payment_token'] instanceof WC_Payment_Token &&
                    function_exists('krepling_subscriptions_payment_method_to_meta') &&
                    function_exists('krepling_subscriptions_merge_selected_payment_meta_with_sources')
                ) {
                    $meta = krepling_subscriptions_merge_selected_payment_meta_with_sources(
                        krepling_subscriptions_payment_method_to_meta(
                            $selectedPaymentMethod,
                            [
                                'email' => sanitize_email((string) ($auth['login_email'] ?? '')),
                                'user_id' => absint($auth['user_id'] ?? 0),
                                'payment_source' => 'wc_token',
                            ]
                        ),
                        $meta,
                        'wc_token'
                    );
                }

                if (empty($meta['card_id']) && !empty($savedCardSelection['card_id'])) {
                    $meta['card_id'] = sanitize_text_field((string) $savedCardSelection['card_id']);
                }

                if (empty($meta['card_name'])) {
                    $meta['card_name'] = trim(
                        ((string) ($selectedPaymentMethod->cardHolderFirstName ?? '')) . ' ' .
                        ((string) ($selectedPaymentMethod->cardHolderLastName ?? ''))
                    );
                }
            } catch (Throwable $throwable) {
                $persistResultState(
                    'service_unavailable',
                    $throwable->getMessage(),
                    [],
                    [
                        'error_code' => 'krepling_block_payment_saved_card_exception',
                        'http_code' => 500,
                        'retryable' => true,
                    ]
                );
                $addInternalNote('Krepling block saved-card payment setup failed: ' . trim($throwable->getMessage()));
                $order->save();

                return $buildResponse([
                    'status' => 500,
                    'message' => 'Unable to process the saved Krepling card right now. Please try again.',
                    'result_type' => 'service_unavailable',
                    'retryable' => true,
                    'error_code' => 'krepling_block_payment_saved_card_exception',
                ]);
            }

            if (function_exists('krepling_subscriptions_normalize_payment_identifiers')) {
                $meta = krepling_subscriptions_normalize_payment_identifiers($meta);
            }

            $savedCardToken = trim((string) ($selectedPaymentMethod->cardToken ?? ($meta['card_token'] ?? '')));
            $savedMethodPaymentMethodId = sanitize_text_field((string) (
                $meta['payment_method_id'] ??
                ($selectedPaymentMethod->paymentMethodId ?? '')
            ));
            $savedMethodCustomerId = sanitize_text_field((string) (
                $selectedPaymentMethod->customerId ??
                ($meta['customer_id'] ?? '')
            ));

            if (
                $savedMethodPaymentMethodId === '' &&
                function_exists('krepling_subscriptions_split_payment_identifier')
            ) {
                $savedMethodIdentifiers = krepling_subscriptions_split_payment_identifier(
                    sanitize_text_field((string) (
                        $selectedPaymentMethod->cardId ??
                        ($meta['card_id'] ?? '')
                    ))
                );
                $savedMethodPaymentMethodId = sanitize_text_field((string) ($savedMethodIdentifiers['payment_method_id'] ?? ''));
            }

            if (
                $savedMethodCustomerId === '' &&
                function_exists('krepling_subscriptions_ensure_customer_id')
            ) {
                $savedMethodCustomerId = krepling_subscriptions_ensure_customer_id(
                    [
                        'customer_id' => $savedMethodCustomerId,
                        'payment_method_id' => $savedMethodPaymentMethodId,
                    ],
                    $order
                );
            }

            $basePayload = krepling_wc_block_payment_service_payload_base(
                $order,
                (string) ($meta['card_name'] ?? '')
            );

            if (is_wp_error($basePayload)) {
                $persistResultState(
                    'validation_error',
                    $basePayload->get_error_message(),
                    [],
                    [
                        'error_code' => $basePayload->get_error_code(),
                        'http_code' => (int) ($basePayload->get_error_data()['status'] ?? 422),
                    ]
                );
                $order->save();

                return $buildResponse([
                    'status' => (int) ($basePayload->get_error_data()['status'] ?? 422),
                    'message' => $basePayload->get_error_message(),
                    'card_details_status' => (int) ($basePayload->get_error_data()['card_details_status'] ?? 1),
                    'result_type' => 'validation_error',
                    'error_code' => $basePayload->get_error_code(),
                ]);
            }

            if ($savedCardToken !== '') {
                $expiryParts = krepling_wc_block_payment_expiry_parts(
                    (string) ($meta['card_expiry'] ?? ($selectedPaymentMethod->expiryDate ?? ''))
                );

                if ($expiryParts['month'] === '' || $expiryParts['year'] === '') {
                    $persistResultState(
                        'validation_error',
                        'This saved card is missing its expiry date. Please remove it and save it again before paying.',
                        [],
                        [
                            'error_code' => 'krepling_block_payment_missing_saved_card_expiry',
                            'http_code' => 422,
                        ]
                    );
                    $order->save();

                    return $buildResponse([
                        'status' => 422,
                        'message' => 'This saved card is missing its expiry date. Please remove it and save it again before paying.',
                        'result_type' => 'validation_error',
                        'error_code' => 'krepling_block_payment_missing_saved_card_expiry',
                    ]);
                }

                $paymentRequest = array_merge($basePayload, [
                    'card_token' => $savedCardToken,
                    'expiry_month' => (string) $expiryParts['month'],
                    'expiry_year' => (string) $expiryParts['year'],
                    'cvv' => (string) ($savedCardSelection['cvv'] ?? ''),
                ]);
                $paymentMode = 'services_saved_card_legacy_ecommerce';
                $paymentEndpointPath = '/checkout/legacy-ecommerce';
                $paymentConfirmationNote = 'Krepling block payment confirmed via services legacy ecommerce saved card.';
            } elseif ($savedMethodCustomerId !== '' && $savedMethodPaymentMethodId !== '') {
                $paymentRequest = array_merge($basePayload, [
                    'customerId' => $savedMethodCustomerId,
                    'paymentMethodId' => $savedMethodPaymentMethodId,
                ]);
                $paymentMode = 'services_saved_card_method';
                $paymentEndpointPath = '/checkout/one-time-payment';
                $paymentConfirmationNote = 'Krepling block payment confirmed via services saved card payment method.';
            } else {
                $persistResultState(
                    'validation_error',
                    'This saved card is missing its vault token. Please remove it and save it again before paying.',
                    [],
                    [
                        'error_code' => 'krepling_block_payment_missing_saved_card_identifiers',
                        'http_code' => 422,
                    ]
                );
                $order->save();

                return $buildResponse([
                    'status' => 422,
                    'message' => 'This saved card is missing its vault token. Please remove it and save it again before paying.',
                    'result_type' => 'validation_error',
                    'error_code' => 'krepling_block_payment_missing_saved_card_identifiers',
                ]);
            }

            // TODO: remove block saved-card services selection logging after the saved-card checkout flow is stable.
            krepling_wc_block_debug_log('wcBlockPayment saved_card_services_selection', [
                'order_id' => $order->get_id(),
                'selected_card_id' => sanitize_text_field((string) ($meta['card_id'] ?? ($savedCardSelection['card_id'] ?? ''))),
                'card_type' => sanitize_key((string) ($meta['card_type'] ?? '')),
                'masked_card' => sanitize_text_field((string) ($meta['masked_card'] ?? '')),
                'payment_source' => sanitize_key((string) ($meta['payment_source'] ?? '')),
                'payment_token_id' => $savedCardSelection['payment_token'] instanceof WC_Payment_Token
                    ? absint($savedCardSelection['payment_token']->get_id())
                    : 0,
                'legacy_card_token_present' => $savedCardToken !== '',
                'customer_id' => $savedMethodCustomerId,
                'payment_method_id' => $savedMethodPaymentMethodId,
                'endpoint' => $paymentEndpointPath,
                'payment_mode' => $paymentMode,
            ]);
        }

        if ($paymentRequest === null) {
            $tokenizedCard = krepling_wc_block_payment_tokenized_payload($paymentData);

            if (is_wp_error($tokenizedCard)) {
                $persistResultState(
                    'validation_error',
                    $tokenizedCard->get_error_message(),
                    [],
                    [
                        'error_code' => $tokenizedCard->get_error_code(),
                        'http_code' => (int) ($tokenizedCard->get_error_data()['status'] ?? 422),
                    ]
                );
                $order->save();
                krepling_wc_block_debug_log('wcBlockPayment validation_error', [
                    'order_id' => $order->get_id(),
                    'code' => $tokenizedCard->get_error_code(),
                    'message' => $tokenizedCard->get_error_message(),
                    'data' => $tokenizedCard->get_error_data(),
                ]);
                return $buildResponse([
                    'status' => (int) ($tokenizedCard->get_error_data()['status'] ?? 422),
                    'message' => $tokenizedCard->get_error_message(),
                    'card_details_status' => (int) ($tokenizedCard->get_error_data()['card_details_status'] ?? 1),
                    'result_type' => 'validation_error',
                    'error_code' => $tokenizedCard->get_error_code(),
                ]);
            }

            if (is_array($tokenizedCard)) {
                $paymentMode = 'services_tokenized_method';
                $paymentConfirmationNote = 'Krepling block payment confirmed via hosted-fields tokenized payment method.';
                $paymentRequest = krepling_wc_block_payment_tokenized_service_payload($order, $tokenizedCard);
            } else {
                $validatedCard = krepling_wc_block_payment_validate_card_payload($paymentData);
                if (is_wp_error($validatedCard)) {
                    $persistResultState(
                        'validation_error',
                        $validatedCard->get_error_message(),
                        [],
                        [
                            'error_code' => $validatedCard->get_error_code(),
                            'http_code' => (int) ($validatedCard->get_error_data()['status'] ?? 422),
                        ]
                    );
                    $order->save();
                    krepling_wc_block_debug_log('wcBlockPayment validation_error', [
                        'order_id' => $order->get_id(),
                        'code' => $validatedCard->get_error_code(),
                        'message' => $validatedCard->get_error_message(),
                        'data' => $validatedCard->get_error_data(),
                    ]);
                    return $buildResponse([
                        'status' => (int) ($validatedCard->get_error_data()['status'] ?? 422),
                        'message' => $validatedCard->get_error_message(),
                        'card_details_status' => (int) ($validatedCard->get_error_data()['card_details_status'] ?? 1),
                        'result_type' => 'validation_error',
                        'error_code' => $validatedCard->get_error_code(),
                    ]);
                }

                $cardStatus = krepling_wc_block_payment_card_type_status($validatedCard['card_type']);
                if (is_wp_error($cardStatus)) {
                    $persistResultState(
                        'card_type_error',
                        $cardStatus->get_error_message(),
                        [],
                        [
                            'error_code' => $cardStatus->get_error_code(),
                            'http_code' => (int) ($cardStatus->get_error_data()['status'] ?? 422),
                        ]
                    );
                    $order->save();
                    krepling_wc_block_debug_log('wcBlockPayment card_type_error', [
                        'order_id' => $order->get_id(),
                        'code' => $cardStatus->get_error_code(),
                        'message' => $cardStatus->get_error_message(),
                        'data' => $cardStatus->get_error_data(),
                    ]);
                    return $buildResponse([
                        'status' => (int) ($cardStatus->get_error_data()['status'] ?? 422),
                        'message' => $cardStatus->get_error_message(),
                        'card_details_status' => (int) ($cardStatus->get_error_data()['card_details_status'] ?? 0),
                        'result_type' => 'card_type_error',
                        'error_code' => $cardStatus->get_error_code(),
                    ]);
                }

                $paymentRequest = krepling_wc_block_payment_service_payload($order, $validatedCard);
            }

            if (is_wp_error($paymentRequest)) {
                $persistResultState(
                    'payload_error',
                    $paymentRequest->get_error_message(),
                    [],
                    [
                        'error_code' => $paymentRequest->get_error_code(),
                        'http_code' => (int) ($paymentRequest->get_error_data()['status'] ?? 422),
                    ]
                );
                $order->save();
                krepling_wc_block_debug_log('wcBlockPayment payload_error', [
                    'order_id' => $order->get_id(),
                    'code' => $paymentRequest->get_error_code(),
                    'message' => $paymentRequest->get_error_message(),
                    'data' => $paymentRequest->get_error_data(),
                ]);
                return $buildResponse([
                    'status' => (int) ($paymentRequest->get_error_data()['status'] ?? 500),
                    'message' => $paymentRequest->get_error_message(),
                    'card_details_status' => (int) ($paymentRequest->get_error_data()['card_details_status'] ?? 1),
                    'result_type' => 'payload_error',
                    'error_code' => $paymentRequest->get_error_code(),
                ]);
            }
        }

        // tag one-time-payment charges with the passwordless
        // auth funnel outcome so the gateway can emit AuthFlowStarted /
        // ContinuedAsGuest. Additive, non-PII boolean flags only; scoped to the
        // one-time-payment endpoint.
        if ($paymentEndpointPath === '/checkout/one-time-payment' && is_array($paymentRequest)) {
            $passwordlessAuthStarted = function_exists('krepling_wc_session_get')
                ? (bool) krepling_wc_session_get('krepling_passwordless_auth_started', false)
                : false;
            $passwordlessAuthContext = function_exists('krepling_subscriptions_get_auth_context')
                ? krepling_subscriptions_get_auth_context()
                : null;
            $paymentRequest['passwordless_auth_started'] = $passwordlessAuthStarted;
            $paymentRequest['passwordless_authenticated'] = is_array($passwordlessAuthContext);

            // Debug: log the actual flag values. Key names avoid "password" so the
            // sensitive-data masker doesn't redact them (the real payload field
            // names contain "password" -> masked as ***redacted*** in payload logs).
            krepling_wc_block_debug_log('wcBlockPayment passwordless_flags', [
                'order_id' => $order->get_id(),
                'pwl_auth_started' => $paymentRequest['passwordless_auth_started'] ? 'true' : 'false',
                'pwl_authenticated' => $paymentRequest['passwordless_authenticated'] ? 'true' : 'false',
            ]);
        }

        krepling_wc_block_debug_log('wcBlockPayment payment_payload', [
            'order_id' => $order->get_id(),
            'mode' => $paymentMode,
            'payload' => krepling_wc_block_mask_sensitive($paymentRequest),
        ]);

        $servicesBase = function_exists('krepling_services_get_base')
            ? krepling_services_get_base()
            : '';
        $endpoint = $servicesBase !== ''
            ? $servicesBase . $paymentEndpointPath
            : $paymentEndpointPath;
        krepling_wc_block_debug_log('wcBlockPayment payment_endpoint', [
            'method' => 'POST',
            'url' => $endpoint,
            'path' => $paymentEndpointPath,
            'has_authorization' => true,
        ]);

        $response = krepling_services_json_request(
            'POST',
            $paymentEndpointPath,
            $paymentRequest,
            true
        );

        $decodedResponse = [];
        $responseCode = 500;
        $responseBody = '';
        $remoteSummary = [];

        if (is_wp_error($response)) {
            $errorCode = sanitize_key((string) $response->get_error_code());
            $customerMessage = in_array(
                $errorCode,
                [
                    'krepling_missing_credentials',
                    'krepling_missing_service_base',
                    'krepling_invalid_service_token_response',
                ],
                true
            )
                ? 'Krepling payment is not configured correctly. Please contact the store administrator.'
                : 'Unable to contact Krepling payment service. Please try again.';

            $persistResultState(
                'service_unavailable',
                $customerMessage,
                [],
                [
                    'error_code' => $errorCode,
                    'http_code' => 502,
                    'retryable' => !in_array($errorCode, ['krepling_missing_credentials', 'krepling_missing_service_base'], true),
                ]
            );
            $addInternalNote(
                'Krepling block payment request failed before a payment response was received: ' .
                $sanitizeMessage($response->get_error_message(), 'Service request failed.')
            );
            $order->save();
            krepling_wc_block_debug_log('wcBlockPayment wp_error', [
                'message' => $response->get_error_message(),
                'code' => $response->get_error_code(),
            ]);
            return $buildResponse([
                'status' => 502,
                'message' => $customerMessage,
                'result_type' => 'service_unavailable',
                'retryable' => !in_array($errorCode, ['krepling_missing_credentials', 'krepling_missing_service_base'], true),
                'error_code' => $errorCode,
            ]);
        } else {
            $responseCode = wp_remote_retrieve_response_code($response);
            $responseBody = wp_remote_retrieve_body($response);

            krepling_wc_block_debug_log('wcBlockPayment final_http_code', $responseCode);
            krepling_wc_block_debug_log('wcBlockPayment final_body', $responseBody);

            $decodedResponse = json_decode($responseBody, true);
            $remoteSummary = is_array($decodedResponse)
                ? $extractRemoteSummary($decodedResponse)
                : [];
        }

        if ($responseBody !== '' && !is_array($decodedResponse)) {
            $persistResultState(
                'invalid_response',
                'Received an invalid response from Krepling payment service.',
                [],
                [
                    'http_code' => $responseCode,
                    'retryable' => $responseCode >= 500 || $responseCode === 0,
                ]
            );
            $addInternalNote(
                'Krepling block payment returned an invalid response body' .
                ($responseCode ? ' (HTTP ' . (int) $responseCode . ').' : '.')
            );
            $order->save();

            return $buildResponse([
                'status' => $responseCode ?: 502,
                'message' => 'Received an invalid response from Krepling payment service. Please try again.',
                'result_type' => 'invalid_response',
                'retryable' => $responseCode >= 500 || $responseCode === 0,
            ]);
        }

        $paymentStatus = strtolower((string) ($remoteSummary['payment_status'] ?? ''));
        $isLegacyEcommerceResponse = $paymentEndpointPath === '/checkout/legacy-ecommerce';
        $apiSucceeded = (
            is_array($decodedResponse) &&
            !empty($decodedResponse['success']) &&
            ($isLegacyEcommerceResponse || $paymentStatus === 'succeeded')
        );

        if (is_array($decodedResponse)) {
            $customerMessage = $sanitizeMessage(
                $remoteSummary['message'],
                'Payment failed. Please try again.'
            );

            if (in_array($paymentStatus, ['processing', 'pending', 'authorized', 'submitted'], true)) {
                $persistResultState(
                    'processing',
                    $customerMessage,
                    $remoteSummary,
                    [
                        'http_code' => $responseCode,
                    ]
                );

                if (!$order->is_paid() && !in_array($order->get_status(), ['on-hold', 'processing', 'completed'], true)) {
                    $order->update_status(
                        'on-hold',
                        'Krepling block payment is processing' .
                        (!empty($remoteSummary['payment_id']) ? ' (payment id ' . $remoteSummary['payment_id'] . ')' : '') .
                        '.'
                    );
                } else {
                    $addInternalNote(
                        'Krepling block payment remains in a processing state' .
                        ($paymentStatus !== '' ? ' (' . $paymentStatus . ')' : '') .
                        '.'
                    );
                }

                $order->save();

                return $buildResponse([
                    'status' => 1,
                    'message' => $customerMessage !== '' ? $customerMessage : 'Payment is processing.',
                    'thankyou_url' => $order->get_checkout_order_received_url(),
                    'result_type' => 'processing',
                    'payment_status' => $remoteSummary['payment_status'] ?? '',
                    'provider_response_code' => $remoteSummary['provider_response_code'] ?? '',
                ]);
            }
        }

        if ($apiSucceeded) {
            $paymentId = $remoteSummary['payment_id'] ?? '';
            $providerTransactionId = $remoteSummary['provider_transaction_id'] ?? '';
            $transactionId = $providerTransactionId !== '' ? $providerTransactionId : $paymentId;
            $successMessage = $sanitizeMessage(
                $remoteSummary['message'],
                'Payment Successful'
            );

            $order->update_meta_data('_krepling_wc_block_payment', 'yes');
            $order->update_meta_data('_krepling_wc_block_payment_mode', $paymentMode);
            $persistResultState(
                'succeeded',
                $successMessage,
                $remoteSummary,
                [
                    'http_code' => $responseCode,
                ]
            );

            try {
                if ($transactionId !== '') {
                    $order->set_transaction_id($transactionId);
                }

                if (!$order->is_paid()) {
                    $order->payment_complete($transactionId);
                }

                if (
                    $paymentMode === 'services_tokenized_method' &&
                    is_array($tokenizedCard)
                ) {
                    try {
                        krepling_wc_block_payment_store_tokenized_payment_token($order, $tokenizedCard);
                    } catch (Throwable $tokenSyncThrowable) {
                        krepling_wc_block_debug_log('wcBlockPayment tokenized_token_sync_error', [
                            'order_id' => $order->get_id(),
                            'message' => $tokenSyncThrowable->getMessage(),
                        ]);
                    }
                }

                $addInternalNote($paymentConfirmationNote);
                $order->save();

                // Empty the shopper's cart now that the order is paid. WooCommerce's own
                // clear on the order-received page skips it (the order has no WooCommerce
                // cart hash), and the checkout page's fallback keeps a logged-in shopper's
                // saved cart, which WooCommerce then reloads, so their cart came back.
                // empty_cart() with its default also deletes that saved cart.
                if (function_exists('WC') && WC()->cart && (!is_admin() || wp_doing_ajax())) {
                    WC()->cart->empty_cart();
                }
            } catch (Throwable $throwable) {
                $persistResultState(
                    'finalization_warning',
                    'Payment succeeded upstream but the order could not be finalized automatically.',
                    $remoteSummary,
                    [
                        'error_code' => 'krepling_block_payment_finalize_failed',
                        'http_code' => $responseCode,
                    ]
                );

                if (!$order->is_paid() && !in_array($order->get_status(), ['on-hold', 'processing', 'completed'], true)) {
                    $order->update_status(
                        'on-hold',
                        'Krepling block payment succeeded upstream but order finalization needs review.'
                    );
                } else {
                    $addInternalNote('Krepling block payment succeeded upstream but order finalization needs review.');
                }

                $order->save();
                krepling_wc_block_debug_log('wcBlockPayment finalization_warning', [
                    'order_id' => $order->get_id(),
                    'message' => $throwable->getMessage(),
                ]);

                return $buildResponse([
                    'status' => 1,
                    'message' => $successMessage,
                    'thankyou_url' => $order->get_checkout_order_received_url(),
                    'result_type' => 'finalization_warning',
                    'error_code' => 'krepling_block_payment_finalize_failed',
                    'payment_status' => $remoteSummary['payment_status'] ?? '',
                    'provider_response_code' => $remoteSummary['provider_response_code'] ?? '',
                ]);
            }
        }

        if (!$apiSucceeded) {
            $paymentStatus = is_array($decodedResponse)
                ? strtolower((string) ($remoteSummary['payment_status'] ?? ''))
                : '';
            $customerMessage = $sanitizeMessage(
                is_array($decodedResponse) ? ($remoteSummary['message'] ?? '') : '',
                $responseCode >= 500
                    ? 'Krepling payment service is temporarily unavailable. Please try again.'
                    : 'Payment failed. Please try again.'
            );
            $resultType = $responseCode >= 500 ? 'service_unavailable' : 'payment_failed';
            $retryable = $responseCode >= 500 || $responseCode === 0;

            if (in_array($paymentStatus, ['failed', 'declined', 'rejected', 'cancelled', 'canceled'], true)) {
                $resultType = 'declined';
                $retryable = false;
            }

            // The gateway reports processor declines as a 400 ("… authorisation was
            // declined.") without a payment status.
            if ($paymentStatus === 'declined' || stripos((string) wp_json_encode($decodedResponse), 'declined') !== false) {
                $customerMessage = 'Your card was declined. Please try a different card or contact your bank.';
            }

            $persistResultState(
                $resultType,
                $customerMessage,
                $remoteSummary,
                [
                    'http_code' => $responseCode,
                    'retryable' => $retryable,
                ]
            );

            if (
                !$retryable &&
                !$order->is_paid() &&
                !in_array($order->get_status(), ['failed', 'cancelled', 'refunded', 'completed'], true)
            ) {
                $order->update_status('failed', 'Krepling block payment failed: ' . $customerMessage);
            } else {
                $addInternalNote(
                    'Krepling block payment attempt failed' .
                    ($responseCode ? ' (HTTP ' . (int) $responseCode . ')' : '') .
                    ': ' . $customerMessage
                );
            }

            $order->save();
        }

        krepling_wc_block_debug_log('wcBlockPayment result', [
            'order_id' => $order->get_id(),
            'api_succeeded' => $apiSucceeded,
            'response_code' => $responseCode,
            'decoded_status' => is_array($decodedResponse)
                ? ($decodedResponse['payment']['status'] ?? null)
                : null,
            'decoded_message' => is_array($decodedResponse) && isset($decodedResponse['message'])
                ? (string) $decodedResponse['message']
                : '',
            'thankyou_url' => $apiSucceeded ? $order->get_checkout_order_received_url() : null,
        ]);

        return $buildResponse([
            'status' => $apiSucceeded
                ? 1
                : (is_array($decodedResponse) && isset($decodedResponse['status'])
                    ? (int) $decodedResponse['status']
                    : ($responseCode ?: 500)),
            'message' => $apiSucceeded
                ? $sanitizeMessage($remoteSummary['message'] ?? '', 'Payment Successful')
                : ('declined' === strtolower((string) ($remoteSummary['payment_status'] ?? '')) || stripos((string) wp_json_encode($decodedResponse), 'declined') !== false
                    ? 'Your card was declined. Please try a different card or contact your bank.'
                    : $sanitizeMessage(
                    is_array($decodedResponse) ? ($remoteSummary['message'] ?? '') : '',
                    $responseCode >= 500
                        ? 'Krepling payment service is temporarily unavailable. Please try again.'
                        : 'Payment failed. Please try again.'
                )),
            'card_details_status' => 1,
            'thankyou_url' => $apiSucceeded ? $order->get_checkout_order_received_url() : null,
            'result_type' => sanitize_key((string) $order->get_meta('_krepling_wc_block_last_result_type', true)),
            'retryable' => 'yes' === $order->get_meta('_krepling_wc_block_last_retryable', true),
            'payment_status' => $remoteSummary['payment_status'] ?? '',
            'provider_response_code' => $remoteSummary['provider_response_code'] ?? '',
        ]);
    }
}

if (!function_exists('krepling_wc_block_process_payment_with_context')) {
    /**
     * Handle Krepling block payments during the Store API checkout request.
     *
     * This must be registered globally, not only from the Blocks integration
     * class, because the Store API checkout POST can run without that class
     * being initialized for the request.
     *
     * @param object $context Payment context object from WooCommerce Store API.
     * @param object $result  Payment result object from WooCommerce Store API.
     * @throws Exception When the Krepling payment cannot be processed.
     */
    function krepling_wc_block_process_payment_with_context($context, &$result)
    {
        $paymentMethod = is_object($context)
            ? (string) $context->payment_method
            : '';
        $order = is_object($context) ? $context->order : null;
        $paymentData = is_object($context) && is_array($context->payment_data)
            ? $context->payment_data
            : [];

        krepling_wc_block_debug_log('wcBlockPayment hook_invoked', [
            'context_is_object' => is_object($context),
            'context_class' => is_object($context) ? get_class($context) : '',
            'payment_method' => $paymentMethod,
            'order_id' => $order instanceof WC_Order ? $order->get_id() : 0,
            'payment_data_keys' => array_keys($paymentData),
            'payment_data' => krepling_wc_block_mask_sensitive($paymentData),
        ]);

        if (
            !is_object($context) ||
            $paymentMethod !== 'krepling' ||
            !($order instanceof WC_Order)
        ) {
            krepling_wc_block_debug_log('wcBlockPayment hook_skip', [
                'reason' => [
                    'invalid_context' => !is_object($context),
                    'payment_method_mismatch' => is_object($context) && $paymentMethod !== 'krepling',
                    'missing_order' => !($order instanceof WC_Order),
                ],
            ]);
            return;
        }

        krepling_wc_block_debug_log('wcBlockPayment hook_enter', [
            'payment_method' => $paymentMethod,
            'order_id' => $order->get_id(),
            'payment_data_keys' => array_keys($paymentData),
            'payment_data' => krepling_wc_block_mask_sensitive($paymentData),
        ]);

        $hasPostedPaymentToken = function_exists('krepling_wc_block_payment_token_id') &&
            krepling_wc_block_payment_token_id($paymentData) > 0;
        $subscriptionCheckoutContext = function_exists('krepling_subscriptions_should_process_block_checkout_order') &&
            krepling_subscriptions_should_process_block_checkout_order($order);
        $usesSubscriptionFlow = function_exists('krepling_subscriptions_process_block_payment') &&
            $subscriptionCheckoutContext;

        krepling_wc_block_debug_log('wcBlockPayment flow_selection', [
            'order_id' => $order->get_id(),
            'uses_subscription_flow' => $usesSubscriptionFlow,
            'subscription_checkout_context' => $subscriptionCheckoutContext,
            'has_posted_payment_token' => $hasPostedPaymentToken,
        ]);

        $paymentResponse = $usesSubscriptionFlow
            ? krepling_subscriptions_process_block_payment($order, $paymentData)
            : krepling_wc_block_payment($order, $paymentData);

        if (!isset($paymentResponse['status']) || (int) $paymentResponse['status'] !== 1) {
            krepling_wc_block_debug_log('wcBlockPayment hook_failure', [
                'order_id' => $order->get_id(),
                'payment_response' => $paymentResponse,
            ]);
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This message is thrown as plain text and not rendered as HTML in this code path.
            $paymentErrorMessage = !empty($paymentResponse['message'])
                ? sanitize_text_field(wp_strip_all_tags((string) $paymentResponse['message']))
                : esc_html__('Unable to process Krepling block payment.', 'krepling-pay-for-woocommerce');
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text exception message, not direct HTML output.
            throw new Exception($paymentErrorMessage);
        }

        if (is_object($result) && method_exists($result, 'set_status')) {
            $result->set_status('success');
        }

        if (is_object($result) && method_exists($result, 'set_payment_details')) {
            $paymentDetails = is_array($result->payment_details)
                ? $result->payment_details
                : [];

            $result->set_payment_details(
                array_merge(
                    $paymentDetails,
                    [
                        'krepling_action' => 'wcBlockPayment',
                        'order_id' => (int) $order->get_id(),
                        'result_type' => isset($paymentResponse['result_type'])
                            ? sanitize_key((string) $paymentResponse['result_type'])
                            : '',
                        'retryable' => !empty($paymentResponse['retryable']),
                        'error_code' => isset($paymentResponse['error_code'])
                            ? sanitize_key((string) $paymentResponse['error_code'])
                            : '',
                        'payment_status' => isset($paymentResponse['payment_status'])
                            ? sanitize_key((string) $paymentResponse['payment_status'])
                            : '',
                        'provider_response_code' => isset($paymentResponse['provider_response_code'])
                            ? sanitize_text_field((string) $paymentResponse['provider_response_code'])
                            : '',
                    ]
                )
            );
        }

        if (is_object($result) && method_exists($result, 'set_redirect_url')) {
            $result->set_redirect_url(
                !empty($paymentResponse['thankyou_url'])
                    ? (string) $paymentResponse['thankyou_url']
                    : $order->get_checkout_order_received_url()
            );
        }

        krepling_wc_block_debug_log('wcBlockPayment hook_success', [
            'order_id' => $order->get_id(),
            'result_status' => is_object($result) ? (string) $result->status : '',
            'redirect_url' => is_object($result) ? (string) $result->redirect_url : '',
            'payment_response' => $paymentResponse,
        ]);
    }
}

if (!has_action('woocommerce_rest_checkout_process_payment_with_context', 'krepling_wc_block_process_payment_with_context')) {
    add_action(
        'woocommerce_rest_checkout_process_payment_with_context',
        'krepling_wc_block_process_payment_with_context',
        10,
        2
    );
}

if (!has_action('woocommerce_store_api_checkout_update_order_from_request', 'krepling_wc_block_payment_store_api_sync_order_from_request')) {
    add_action(
        'woocommerce_store_api_checkout_update_order_from_request',
        'krepling_wc_block_payment_store_api_sync_order_from_request',
        10,
        2
    );
}

krepling_wc_block_debug_log('wcBlockPayment bootstrap', [
    'hook_registered' => has_action('woocommerce_rest_checkout_process_payment_with_context', 'krepling_wc_block_process_payment_with_context') !== false,
]);

if (!function_exists('krepling_order_purchase_signature')) {
    /**
     * Items, quantities, total, currency and billing email: what makes two orders "the same cart".
     */
    function krepling_order_purchase_signature(WC_Order $order)
    {
        $items = [];
        foreach ($order->get_items() as $item) {
            if (!($item instanceof WC_Order_Item_Product)) {
                continue;
            }
            $items[] = (int) $item->get_product_id() . ':' . (int) $item->get_variation_id() . ':' . (float) $item->get_quantity();
        }
        sort($items);

        return implode('|', [
            // One-time vs subscribe (and which plan) are different purchases of the same cart.
            (string) $order->get_meta('_krepling_checkout_mode'),
            (string) $order->get_meta('_krepling_subscription_plan_id'),
            strtolower(trim((string) $order->get_billing_email())),
            strtoupper((string) $order->get_currency()),
            wc_format_decimal((string) $order->get_total(), 2),
            implode(',', $items),
        ]);
    }
}

if (!function_exists('krepling_find_recently_paid_duplicate_order')) {
    /**
     * A paid Krepling order for the same cart (same email, items, quantities and total)
     * created in the last 10 minutes, or null. Used to stop a retry from charging twice.
     */
    function krepling_find_recently_paid_duplicate_order(WC_Order $order)
    {
        $email = trim((string) $order->get_billing_email());
        if ($email === '' || (float) $order->get_total() <= 0 || !function_exists('wc_get_orders')) {
            return null;
        }

        $candidates = wc_get_orders([
            'billing_email' => $email,
            'payment_method' => 'krepling',
            'status' => ['processing', 'completed', 'on-hold'],
            'date_created' => '>' . (time() - 10 * MINUTE_IN_SECONDS),
            'exclude' => [$order->get_id()],
            'limit' => 10,
            'orderby' => 'date',
            'order' => 'DESC',
        ]);

        $signature = krepling_order_purchase_signature($order);
        foreach ($candidates as $candidate) {
            if (
                $candidate instanceof WC_Order &&
                $candidate->is_paid() &&
                krepling_order_purchase_signature($candidate) === $signature
            ) {
                return $candidate;
            }
        }

        return null;
    }
}

if (!function_exists('krepling_already_paid_response')) {
    /**
     * If this cart was already paid a moment ago (see krepling_find_recently_paid_duplicate_order),
     * cancel $order without charging, empty the cart and return a success response that sends
     * the shopper to the paid order. Otherwise null: carry on and charge.
     */
    function krepling_already_paid_response(WC_Order $order)
    {
        $paidOrder = krepling_find_recently_paid_duplicate_order($order);
        if (!($paidOrder instanceof WC_Order)) {
            return null;
        }

        $order->update_status(
            'cancelled',
            sprintf(
                /* translators: %d: order number that was already paid */
                __('Not charged: the same cart was already paid as order #%d a moment ago.', 'krepling-pay-for-woocommerce'),
                $paidOrder->get_id()
            )
        );
        if (function_exists('WC') && WC()->cart) {
            WC()->cart->empty_cart();
        }
        if (function_exists('krepling_wc_block_debug_log')) {
            krepling_wc_block_debug_log('payment duplicate_already_paid', [
                'order_id' => $order->get_id(),
                'paid_order_id' => $paidOrder->get_id(),
            ]);
        }

        return [
            'status' => 1,
            'message' => 'This order was already paid.',
            'card_details_status' => 1,
            'thankyou_url' => $paidOrder->get_checkout_order_received_url(),
            'result_type' => 'duplicate_already_paid',
            'payment_status' => 'succeeded',
        ];
    }
}
