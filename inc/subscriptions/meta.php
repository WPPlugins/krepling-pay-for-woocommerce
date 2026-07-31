<?php

defined('ABSPATH') || exit;

if (!function_exists('krepling_subscriptions_meta_keys')) {
    function krepling_subscriptions_meta_keys()
    {
        return [
            'email' => '_krepling_recurring_email',
            'user_id' => '_krepling_recurring_user_id',
            'customer_id' => '_krepling_customer_id',
            'payment_method_id' => '_krepling_payment_method_id',
            'card_id' => '_krepling_recurring_card_id',
            'wc_payment_token_id' => '_krepling_wc_payment_token_id',
            'card_type' => '_krepling_recurring_card_type',
            'card_brand' => '_krepling_card_brand',
            'card_expiry' => '_krepling_recurring_card_expiry',
            'card_expiry_month' => '_krepling_card_expiry_month',
            'card_expiry_year' => '_krepling_card_expiry_year',
            'card_name' => '_krepling_recurring_card_name',
            'masked_card' => '_krepling_recurring_masked_card',
            'card_last4' => '_krepling_card_last4',
            'address_id' => '_krepling_recurring_address_id',
            'payment_source' => '_krepling_recurring_payment_source',
            'initial_transaction_id' => '_krepling_initial_transaction_id',
            'network_transaction_id' => '_krepling_network_transaction_id',
            'secret' => '_krepling_recurring_secret',
            'token' => '_krepling_recurring_token',
        ];
    }
}

if (!function_exists('krepling_subscriptions_encryption_key')) {
    function krepling_subscriptions_encryption_key()
    {
        return hash('sha256', (string) wp_salt('auth'), true);
    }
}

if (!function_exists('krepling_subscriptions_encrypt')) {
    function krepling_subscriptions_encrypt($plaintext)
    {
        $plaintext = (string) $plaintext;

        if ($plaintext === '' || !function_exists('openssl_encrypt')) {
            return $plaintext;
        }

        $ivLength = openssl_cipher_iv_length('AES-256-CBC');
        $iv = openssl_random_pseudo_bytes($ivLength);
        $cipher = openssl_encrypt(
            $plaintext,
            'AES-256-CBC',
            krepling_subscriptions_encryption_key(),
            OPENSSL_RAW_DATA,
            $iv
        );

        if ($cipher === false) {
            return '';
        }

        return base64_encode($iv . $cipher);
    }
}

if (!function_exists('krepling_subscriptions_decrypt')) {
    function krepling_subscriptions_decrypt($payload)
    {
        $payload = trim((string) $payload);

        if ($payload === '' || !function_exists('openssl_decrypt')) {
            return $payload;
        }

        $decoded = base64_decode($payload, true);
        if ($decoded === false) {
            return '';
        }

        $ivLength = openssl_cipher_iv_length('AES-256-CBC');
        if (strlen($decoded) <= $ivLength) {
            return '';
        }

        $iv = substr($decoded, 0, $ivLength);
        $cipher = substr($decoded, $ivLength);
        $plaintext = openssl_decrypt(
            $cipher,
            'AES-256-CBC',
            krepling_subscriptions_encryption_key(),
            OPENSSL_RAW_DATA,
            $iv
        );

        return $plaintext === false ? '' : (string) $plaintext;
    }
}

if (!function_exists('krepling_subscriptions_get_recurring_meta')) {
    function krepling_subscriptions_get_recurring_meta($order)
    {
        if (!($order instanceof WC_Order)) {
            return [];
        }

        $keys = krepling_subscriptions_meta_keys();
        $paymentMethodId = sanitize_text_field((string) $order->get_meta($keys['payment_method_id'], true));
        $legacyCardId = sanitize_text_field((string) $order->get_meta($keys['card_id'], true));
        $maskedCard = sanitize_text_field((string) $order->get_meta($keys['masked_card'], true));
        $cardExpiry = sanitize_text_field((string) $order->get_meta($keys['card_expiry'], true));
        $cardLast4 = sanitize_text_field((string) $order->get_meta($keys['card_last4'], true));
        $cardExpiryMonth = sanitize_text_field((string) $order->get_meta($keys['card_expiry_month'], true));
        $cardExpiryYear = sanitize_text_field((string) $order->get_meta($keys['card_expiry_year'], true));
        $identifiers = krepling_subscriptions_split_payment_identifier($paymentMethodId);
        if ($legacyCardId !== '' && $identifiers['card_id'] === '') {
            $identifiers['card_id'] = $legacyCardId;
        }

        if ($cardLast4 === '' && $maskedCard !== '') {
            $cardLast4 = krepling_subscriptions_card_last4($maskedCard);
        }

        if ($cardExpiry !== '' && ($cardExpiryMonth === '' || $cardExpiryYear === '')) {
            [$cardExpiryMonth, $cardExpiryYear] = krepling_subscriptions_parse_expiry_parts($cardExpiry);
        }

        return [
            'email' => sanitize_email((string) $order->get_meta($keys['email'], true)),
            'user_id' => absint($order->get_meta($keys['user_id'], true)),
            'customer_id' => sanitize_text_field((string) $order->get_meta($keys['customer_id'], true)),
            'payment_method_id' => $identifiers['payment_method_id'],
            'card_id' => $identifiers['card_id'],
            'wc_payment_token_id' => absint($order->get_meta($keys['wc_payment_token_id'], true)),
            'card_type' => sanitize_key((string) $order->get_meta($keys['card_type'], true)),
            'card_brand' => sanitize_text_field((string) $order->get_meta($keys['card_brand'], true)),
            'card_expiry' => $cardExpiry,
            'card_expiry_month' => $cardExpiryMonth,
            'card_expiry_year' => $cardExpiryYear,
            'card_name' => sanitize_text_field((string) $order->get_meta($keys['card_name'], true)),
            'masked_card' => $maskedCard,
            'card_last4' => $cardLast4,
            'address_id' => absint($order->get_meta($keys['address_id'], true)),
            'payment_source' => sanitize_key((string) $order->get_meta($keys['payment_source'], true)),
            'initial_transaction_id' => sanitize_text_field((string) $order->get_meta($keys['initial_transaction_id'], true)),
            'network_transaction_id' => sanitize_text_field((string) $order->get_meta($keys['network_transaction_id'], true)),
            'secret' => krepling_subscriptions_decrypt((string) $order->get_meta($keys['secret'], true)),
            'token' => krepling_subscriptions_decrypt((string) $order->get_meta($keys['token'], true)),
        ];
    }
}

if (!function_exists('krepling_subscriptions_save_recurring_meta')) {
    function krepling_subscriptions_save_recurring_meta($order, array $meta)
    {
        if (!($order instanceof WC_Order)) {
            return;
        }

        $keys = krepling_subscriptions_meta_keys();
        $meta = krepling_subscriptions_normalize_payment_identifiers($meta);
        $paymentMethodId = sanitize_text_field((string) ($meta['payment_method_id'] ?? ''));
        $cardId = sanitize_text_field((string) ($meta['card_id'] ?? ''));
        $cardBrand = sanitize_text_field((string) ($meta['card_brand'] ?? $meta['card_type'] ?? ''));
        $cardLast4 = sanitize_text_field((string) ($meta['card_last4'] ?? krepling_subscriptions_card_last4($meta['masked_card'] ?? '')));
        $cardExpiryMonth = sanitize_text_field((string) ($meta['card_expiry_month'] ?? ''));
        $cardExpiryYear = sanitize_text_field((string) ($meta['card_expiry_year'] ?? ''));

        if (($cardExpiryMonth === '' || $cardExpiryYear === '') && !empty($meta['card_expiry'])) {
            [$parsedExpiryMonth, $parsedExpiryYear] = krepling_subscriptions_parse_expiry_parts((string) $meta['card_expiry']);
            if ($cardExpiryMonth === '') {
                $cardExpiryMonth = $parsedExpiryMonth;
            }
            if ($cardExpiryYear === '') {
                $cardExpiryYear = $parsedExpiryYear;
            }
        }

        $values = [
            'email' => sanitize_email((string) ($meta['email'] ?? '')),
            'user_id' => absint($meta['user_id'] ?? 0),
            'customer_id' => sanitize_text_field((string) ($meta['customer_id'] ?? '')),
            'payment_method_id' => $paymentMethodId,
            'card_id' => $cardId,
            'wc_payment_token_id' => absint($meta['wc_payment_token_id'] ?? 0),
            'card_type' => sanitize_key((string) ($meta['card_type'] ?? '')),
            'card_brand' => $cardBrand,
            'card_expiry' => sanitize_text_field((string) ($meta['card_expiry'] ?? '')),
            'card_expiry_month' => $cardExpiryMonth,
            'card_expiry_year' => $cardExpiryYear,
            'card_name' => sanitize_text_field((string) ($meta['card_name'] ?? '')),
            'masked_card' => sanitize_text_field((string) ($meta['masked_card'] ?? '')),
            'card_last4' => $cardLast4,
            'address_id' => absint($meta['address_id'] ?? 0),
            'payment_source' => sanitize_key((string) ($meta['payment_source'] ?? '')),
            'initial_transaction_id' => sanitize_text_field((string) ($meta['initial_transaction_id'] ?? '')),
            'network_transaction_id' => sanitize_text_field((string) ($meta['network_transaction_id'] ?? '')),
        ];

        foreach ($values as $key => $value) {
            $order->update_meta_data($keys[$key], $value);
        }

        if (array_key_exists('secret', $meta) && trim((string) $meta['secret']) !== '') {
            $order->update_meta_data($keys['secret'], krepling_subscriptions_encrypt((string) $meta['secret']));
        } else {
            $order->delete_meta_data($keys['secret']);
        }

        if (array_key_exists('token', $meta) && trim((string) $meta['token']) !== '') {
            $order->update_meta_data($keys['token'], krepling_subscriptions_encrypt((string) $meta['token']));
        } else {
            $order->delete_meta_data($keys['token']);
        }
    }
}

if (!function_exists('krepling_subscriptions_copy_recurring_meta')) {
    function krepling_subscriptions_copy_recurring_meta($source, $target)
    {
        if (!($source instanceof WC_Order) || !($target instanceof WC_Order)) {
            return;
        }

        krepling_subscriptions_save_recurring_meta(
            $target,
            krepling_subscriptions_get_recurring_meta($source)
        );

        $paymentToken = krepling_subscriptions_get_payment_token_for_order($source);
        if ($paymentToken instanceof WC_Payment_Token) {
            krepling_subscriptions_attach_payment_token_to_order($target, $paymentToken);
        }
    }
}

if (!function_exists('krepling_subscriptions_card_last4')) {
    function krepling_subscriptions_card_last4($maskedCard)
    {
        $digits = preg_replace('/\D+/', '', (string) $maskedCard);

        if (strlen($digits) < 4) {
            return '';
        }

        return substr($digits, -4);
    }
}

if (!function_exists('krepling_subscriptions_normalize_card_type')) {
    function krepling_subscriptions_normalize_card_type($cardType)
    {
        $cardType = strtolower(trim((string) $cardType));
        $cardType = preg_replace('/\s+/', ' ', $cardType);

        $map = [
            'v' => 'visa',
            'visa' => 'visa',
            'm' => 'mastercard',
            'master' => 'mastercard',
            'master card' => 'mastercard',
            'mastercard' => 'mastercard',
            'mc' => 'mastercard',
            'a' => 'american express',
            'ae' => 'american express',
            'ax' => 'american express',
            'x' => 'american express',
            'amex' => 'american express',
            'american express' => 'american express',
            'americanexpress' => 'american express',
            'd' => 'discover',
            'r' => 'discover',
            'discover' => 'discover',
            'diners' => 'diners',
            'j' => 'jcb',
            'jcb' => 'jcb',
        ];

        return isset($map[$cardType]) ? $map[$cardType] : sanitize_text_field($cardType);
    }
}

if (!function_exists('krepling_subscriptions_format_card_brand_label')) {
    function krepling_subscriptions_format_card_brand_label($cardType)
    {
        $cardType = krepling_subscriptions_normalize_card_type($cardType);

        $map = [
            'visa' => 'Visa',
            'mastercard' => 'Mastercard',
            'american express' => 'American Express',
            'discover' => 'Discover',
            'diners' => 'Diners',
            'jcb' => 'JCB',
        ];

        if ($cardType === '') {
            return '';
        }

        return $map[$cardType] ?? ucwords($cardType);
    }
}

if (!function_exists('krepling_subscriptions_card_brand_slug')) {
    /**
     * Logo filename slug (assets/images/cardType/<slug>.svg) for a card type/brand,
     * accepting raw provider codes ("X", "V", "M"…) as well as names. '' = no logo.
     */
    function krepling_subscriptions_card_brand_slug($cardType)
    {
        $normalized = krepling_subscriptions_normalize_card_type($cardType);

        $map = [
            'visa' => 'visa',
            'mastercard' => 'mastercard',
            'american express' => 'amex',
            'discover' => 'discover',
            'diners' => 'diners',
            'jcb' => 'jcb',
            'unionpay' => 'unionpay',
        ];

        return $map[$normalized] ?? '';
    }
}

if (!function_exists('krepling_subscriptions_build_payment_method_title')) {
    function krepling_subscriptions_build_payment_method_title(WC_Payment_Gateway $gateway, array $recurringMeta)
    {
        $baseTitle = function_exists('krepling_get_gateway_button_title')
            ? krepling_get_gateway_button_title()
            : __('Krepling Pay', 'krepling-pay-for-woocommerce');
        if ($baseTitle === '') {
            $baseTitle = $gateway->title ?: $gateway->method_title;
        }

        $source = sanitize_key((string) ($recurringMeta['payment_source'] ?? ''));
        if ($source === 'apple_pay') {
            return sprintf(
                /* translators: 1: gateway title, 2: wallet name */
                __('%1$s (%2$s)', 'krepling-pay-for-woocommerce'),
                $baseTitle,
                __('Apple Pay', 'krepling-pay-for-woocommerce')
            );
        }

        $last4 = sanitize_text_field((string) ($recurringMeta['card_last4'] ?? ''));
        if ($last4 === '') {
            $last4 = krepling_subscriptions_card_last4((string) ($recurringMeta['masked_card'] ?? ''));
        }

        $brandLabel = krepling_subscriptions_format_card_brand_label(
            (string) ($recurringMeta['card_brand'] ?? $recurringMeta['card_type'] ?? '')
        );

        $details = [];
        if ($brandLabel !== '' && $last4 !== '') {
            $details[] = sprintf(
                /* translators: 1: card brand, 2: card last four */
                __('%1$s ending in %2$s', 'krepling-pay-for-woocommerce'),
                $brandLabel,
                $last4
            );
        } elseif ($brandLabel !== '') {
            $details[] = $brandLabel;
        } elseif ($last4 !== '') {
            $details[] = sprintf(
                /* translators: %s: card last four */
                __('Card ending in %s', 'krepling-pay-for-woocommerce'),
                $last4
            );
        }

        $details = array_values(array_filter(array_unique($details)));
        if (empty($details)) {
            return $baseTitle;
        }

        return sprintf(
            /* translators: 1: gateway title, 2: payment method details */
            __('%1$s (%2$s)', 'krepling-pay-for-woocommerce'),
            $baseTitle,
            implode(', ', $details)
        );
    }
}

if (!function_exists('krepling_subscriptions_payment_method_to_display')) {
    function krepling_subscriptions_payment_method_to_display($paymentMethodToDisplay, $subscription, $context = 'view')
    {
        if (!($subscription instanceof WC_Order)) {
            return $paymentMethodToDisplay;
        }

        $gatewayId = method_exists($subscription, 'get_payment_method')
            ? (string) $subscription->get_payment_method()
            : '';
        if ($gatewayId !== 'krepling') {
            return $paymentMethodToDisplay;
        }

        $gateway = function_exists('wc_get_payment_gateway_by_order')
            ? wc_get_payment_gateway_by_order($subscription)
            : null;
        if (!($gateway instanceof WC_Payment_Gateway)) {
            $gateway = krepling_subscriptions_get_gateway_instance();
        }
        if (!($gateway instanceof WC_Payment_Gateway)) {
            return $paymentMethodToDisplay;
        }

        $recurringMeta = krepling_subscriptions_get_recurring_meta($subscription);
        $hasDisplayDetails = !empty($recurringMeta['payment_source'])
            || !empty($recurringMeta['card_brand'])
            || !empty($recurringMeta['card_last4'])
            || !empty($recurringMeta['masked_card']);

        if (!$hasDisplayDetails) {
            return $paymentMethodToDisplay;
        }

        return krepling_subscriptions_build_payment_method_title($gateway, $recurringMeta);
    }
}

if (!function_exists('krepling_subscriptions_gateway_card_type_from_token')) {
    function krepling_subscriptions_gateway_card_type_from_token($cardType)
    {
        $cardType = strtolower(trim((string) $cardType));
        $cardType = preg_replace('/\s+/', ' ', $cardType);

        $map = [
            'v' => 'visa',
            'visa' => 'visa',
            'm' => 'mastercard',
            'master' => 'mastercard',
            'master card' => 'mastercard',
            'mastercard' => 'mastercard',
            'mc' => 'mastercard',
            'a' => 'amex',
            'ae' => 'amex',
            'ax' => 'amex',
            'amex' => 'amex',
            'american express' => 'amex',
            'americanexpress' => 'amex',
            'd' => 'discover',
            'discover' => 'discover',
            'diners' => 'diners',
            'jcb' => 'jcb',
        ];

        return isset($map[$cardType]) ? $map[$cardType] : sanitize_key($cardType);
    }
}

if (!function_exists('krepling_subscriptions_parse_expiry_parts')) {
    function krepling_subscriptions_parse_expiry_parts($expiry)
    {
        $expiry = trim((string) $expiry);

        if ($expiry === '') {
            return ['', ''];
        }

        if (preg_match('/^(\d{2})\s*\/\s*(\d{2}|\d{4})$/', $expiry, $matches) !== 1) {
            $digits = preg_replace('/\D+/', '', $expiry);

            if (strlen($digits) === 4) {
                $matches = ['', substr($digits, 0, 2), substr($digits, 2, 2)];
            } elseif (strlen($digits) === 6) {
                $matches = ['', substr($digits, 0, 2), substr($digits, 2, 4)];
            } else {
                return ['', ''];
            }
        }

        $month = sprintf('%02d', absint($matches[1]));
        $year = trim((string) $matches[2]);

        if ((int) $month < 1 || (int) $month > 12) {
            return ['', ''];
        }

        if (strlen($year) === 2) {
            $year = '20' . $year;
        }

        if (strlen($year) !== 4) {
            return ['', ''];
        }

        return [$month, $year];
    }
}

if (!function_exists('krepling_subscriptions_is_uuid')) {
    function krepling_subscriptions_is_uuid($value)
    {
        $value = trim((string) $value);

        return $value !== '' && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value) === 1;
    }
}

if (!function_exists('krepling_subscriptions_is_payment_method_id')) {
    function krepling_subscriptions_is_payment_method_id($value)
    {
        $value = trim((string) $value);

        if ($value === '') {
            return false;
        }

        if (krepling_subscriptions_is_uuid($value)) {
            return true;
        }

        return preg_match('/^kpm_[0-9a-f]{32}$/i', $value) === 1;
    }
}

if (!function_exists('krepling_subscriptions_is_kpm_token')) {
    function krepling_subscriptions_is_kpm_token($value)
    {
        $value = trim((string) $value);

        return $value !== '' && preg_match('/^kpm_[0-9a-f]{32}$/i', $value) === 1;
    }
}

if (!function_exists('krepling_subscriptions_split_payment_identifier')) {
    function krepling_subscriptions_split_payment_identifier($rawIdentifier)
    {
        $rawIdentifier = sanitize_text_field((string) $rawIdentifier);

        if ($rawIdentifier === '') {
            return [
                'payment_method_id' => '',
                'card_id' => '',
            ];
        }

        if (krepling_subscriptions_is_payment_method_id($rawIdentifier)) {
            return [
                'payment_method_id' => $rawIdentifier,
                'card_id' => '',
            ];
        }

        return [
            'payment_method_id' => '',
            'card_id' => $rawIdentifier,
        ];
    }
}

if (!function_exists('krepling_subscriptions_normalize_payment_identifiers')) {
    function krepling_subscriptions_normalize_payment_identifiers(array $meta)
    {
        $paymentMethodId = sanitize_text_field((string) ($meta['payment_method_id'] ?? ''));
        $cardId = sanitize_text_field((string) ($meta['card_id'] ?? ''));

        if ($paymentMethodId !== '' && !krepling_subscriptions_is_payment_method_id($paymentMethodId)) {
            if ($cardId === '') {
                $cardId = $paymentMethodId;
            }
            $paymentMethodId = '';
        }

        if ($paymentMethodId === '' && $cardId !== '' && krepling_subscriptions_is_payment_method_id($cardId)) {
            $paymentMethodId = $cardId;
            $cardId = '';
        }

        $meta['payment_method_id'] = $paymentMethodId;
        $meta['card_id'] = $cardId;

        return $meta;
    }
}

if (!function_exists('krepling_subscriptions_get_payment_token_object')) {
    function krepling_subscriptions_get_payment_token_object($paymentToken)
    {
        if ($paymentToken instanceof WC_Payment_Token) {
            return $paymentToken;
        }

        if (is_numeric($paymentToken) && class_exists('WC_Payment_Tokens')) {
            $paymentToken = WC_Payment_Tokens::get(absint($paymentToken));

            return $paymentToken instanceof WC_Payment_Token ? $paymentToken : null;
        }

        return null;
    }
}

if (!function_exists('krepling_subscriptions_payment_token_card_fingerprint')) {
    function krepling_subscriptions_payment_token_card_fingerprint($paymentToken)
    {
        $paymentToken = krepling_subscriptions_get_payment_token_object($paymentToken);

        if (!($paymentToken instanceof WC_Payment_Token)) {
            return '';
        }

        $cardType = method_exists($paymentToken, 'get_card_type')
            ? krepling_subscriptions_normalize_card_type((string) $paymentToken->get_card_type())
            : '';
        $last4 = method_exists($paymentToken, 'get_last4')
            ? sanitize_text_field((string) $paymentToken->get_last4())
            : '';
        $expiryMonth = method_exists($paymentToken, 'get_expiry_month')
            ? sprintf('%02d', absint($paymentToken->get_expiry_month()))
            : '';
        $expiryYear = method_exists($paymentToken, 'get_expiry_year')
            ? sanitize_text_field((string) $paymentToken->get_expiry_year())
            : '';
        $userId = method_exists($paymentToken, 'get_user_id')
            ? absint($paymentToken->get_user_id())
            : 0;

        if ($cardType === '' && $last4 === '' && $expiryMonth === '' && $expiryYear === '') {
            return '';
        }

        return implode('|', [
            $userId,
            $cardType,
            $last4,
            $expiryMonth,
            $expiryYear,
        ]);
    }
}

if (!function_exists('krepling_subscriptions_payment_token_quality_score')) {
    function krepling_subscriptions_payment_token_quality_score($paymentToken)
    {
        $paymentToken = krepling_subscriptions_get_payment_token_object($paymentToken);

        if (!($paymentToken instanceof WC_Payment_Token)) {
            return -1;
        }

        $gatewayToken = method_exists($paymentToken, 'get_token')
            ? sanitize_text_field((string) $paymentToken->get_token())
            : '';
        $last4 = method_exists($paymentToken, 'get_last4')
            ? sanitize_text_field((string) $paymentToken->get_last4())
            : '';
        $expiryMonth = method_exists($paymentToken, 'get_expiry_month')
            ? sprintf('%02d', absint($paymentToken->get_expiry_month()))
            : '';
        $expiryYear = method_exists($paymentToken, 'get_expiry_year')
            ? sanitize_text_field((string) $paymentToken->get_expiry_year())
            : '';
        $cardType = method_exists($paymentToken, 'get_card_type')
            ? trim((string) $paymentToken->get_card_type())
            : '';

        $score = 0;

        if ($gatewayToken !== '') {
            $score += 100;

            if (krepling_subscriptions_is_uuid($gatewayToken)) {
                $score += 80;
            }

            if (strpos($gatewayToken, '*') === false && strpos($gatewayToken, ' ') === false) {
                $score += 40;
            }

            if ($last4 !== '' && hash_equals($gatewayToken, $last4)) {
                $score -= 80;
            }
        }

        if ($last4 !== '') {
            $score += 10;
        }

        if ($expiryMonth !== '' && $expiryYear !== '') {
            $score += 10;
        }

        if ($cardType !== '') {
            $score += 5;
        }

        return $score;
    }
}

if (!function_exists('krepling_subscriptions_meta_card_fingerprint')) {
    function krepling_subscriptions_meta_card_fingerprint(array $meta)
    {
        $cardType = krepling_subscriptions_normalize_card_type((string) ($meta['card_brand'] ?? $meta['card_type'] ?? ''));
        $last4 = sanitize_text_field((string) ($meta['card_last4'] ?? ''));

        if ($last4 === '') {
            $last4 = krepling_subscriptions_card_last4((string) ($meta['masked_card'] ?? ''));
        }

        $expiryMonth = sanitize_text_field((string) ($meta['card_expiry_month'] ?? ''));
        $expiryYear = sanitize_text_field((string) ($meta['card_expiry_year'] ?? ''));

        if (($expiryMonth === '' || $expiryYear === '') && !empty($meta['card_expiry'])) {
            [$expiryMonth, $expiryYear] = krepling_subscriptions_parse_expiry_parts((string) $meta['card_expiry']);
        }

        $userId = absint($meta['user_id'] ?? 0);

        if ($cardType === '' && $last4 === '' && $expiryMonth === '' && $expiryYear === '') {
            return '';
        }

        return implode('|', [
            $userId,
            $cardType,
            $last4,
            sprintf('%02d', absint($expiryMonth)),
            $expiryYear,
        ]);
    }
}

if (!function_exists('krepling_subscriptions_reduce_payment_tokens')) {
    function krepling_subscriptions_reduce_payment_tokens(array $tokens, $gatewayId = 'krepling', $context = '')
    {
        $reducedTokens = [];
        $fingerprints = [];
        $duplicateSummaries = [];

        foreach ($tokens as $key => $paymentToken) {
            $paymentToken = krepling_subscriptions_get_payment_token_object($paymentToken);

            if (!($paymentToken instanceof WC_Payment_Token)) {
                continue;
            }

            if (
                $gatewayId !== '' &&
                method_exists($paymentToken, 'get_gateway_id') &&
                $paymentToken->get_gateway_id() !== $gatewayId
            ) {
                $reducedTokens[$key] = $paymentToken;
                continue;
            }

            $fingerprint = krepling_subscriptions_payment_token_card_fingerprint($paymentToken);

            if ($fingerprint === '') {
                $reducedTokens[$key] = $paymentToken;
                continue;
            }

            if (!isset($fingerprints[$fingerprint])) {
                $fingerprints[$fingerprint] = $key;
                $reducedTokens[$key] = $paymentToken;
                continue;
            }

            $existingKey = $fingerprints[$fingerprint];
            $existingToken = isset($reducedTokens[$existingKey])
                ? krepling_subscriptions_get_payment_token_object($reducedTokens[$existingKey])
                : null;

            if (!($existingToken instanceof WC_Payment_Token)) {
                $fingerprints[$fingerprint] = $key;
                $reducedTokens[$key] = $paymentToken;
                continue;
            }

            $currentScore = krepling_subscriptions_payment_token_quality_score($paymentToken);
            $existingScore = krepling_subscriptions_payment_token_quality_score($existingToken);
            $preferCurrent = $currentScore > $existingScore
                || ($currentScore === $existingScore && absint($paymentToken->get_id()) > absint($existingToken->get_id()));
            $keptToken = $preferCurrent ? $paymentToken : $existingToken;
            $skippedToken = $preferCurrent ? $existingToken : $paymentToken;

            if ($preferCurrent) {
                unset($reducedTokens[$existingKey]);
                $fingerprints[$fingerprint] = $key;
                $reducedTokens[$key] = $paymentToken;
            }

            $duplicateSummaries[] = [
                'kept_token_id' => absint($keptToken->get_id()),
                'skipped_token_id' => absint($skippedToken->get_id()),
                'fingerprint' => $fingerprint,
            ];
        }

        if (!empty($duplicateSummaries)) {
            krepling_subscriptions_debug_log('payment_token.duplicates_filtered', [
                'context' => sanitize_key((string) $context),
                'gateway_id' => sanitize_key((string) $gatewayId),
                'raw_count' => count($tokens),
                'distinct_count' => count($reducedTokens),
                'duplicates' => $duplicateSummaries,
            ]);
        }

        return $reducedTokens;
    }
}

if (!function_exists('krepling_subscriptions_get_payment_token_source')) {
    function krepling_subscriptions_get_payment_token_source($paymentToken, $fallback = '')
    {
        $paymentToken = krepling_subscriptions_get_payment_token_object($paymentToken);

        if (!($paymentToken instanceof WC_Payment_Token) || !method_exists($paymentToken, 'get_meta')) {
            return sanitize_key((string) $fallback);
        }

        $source = sanitize_key((string) $paymentToken->get_meta('_krepling_payment_source', true));

        return $source !== '' ? $source : sanitize_key((string) $fallback);
    }
}

if (!function_exists('krepling_subscriptions_run_with_hidden_payment_tokens')) {
    function krepling_subscriptions_run_with_hidden_payment_tokens(callable $callback)
    {
        $GLOBALS['krepling_subscriptions_include_hidden_payment_tokens'] =
            isset($GLOBALS['krepling_subscriptions_include_hidden_payment_tokens'])
                ? ((int) $GLOBALS['krepling_subscriptions_include_hidden_payment_tokens']) + 1
                : 1;

        try {
            return $callback();
        } finally {
            $GLOBALS['krepling_subscriptions_include_hidden_payment_tokens'] =
                max(0, ((int) ($GLOBALS['krepling_subscriptions_include_hidden_payment_tokens'] ?? 1)) - 1);
        }
    }
}

if (!function_exists('krepling_subscriptions_should_include_hidden_payment_tokens')) {
    function krepling_subscriptions_should_include_hidden_payment_tokens()
    {
        return ((int) ($GLOBALS['krepling_subscriptions_include_hidden_payment_tokens'] ?? 0)) > 0;
    }
}

if (!function_exists('krepling_subscriptions_get_customer_tokens_internal')) {
    function krepling_subscriptions_get_customer_tokens_internal($customerId, $gatewayId = 'krepling')
    {
        if (!class_exists('WC_Payment_Tokens')) {
            return [];
        }

        return krepling_subscriptions_run_with_hidden_payment_tokens(
            static function () use ($customerId, $gatewayId) {
                return WC_Payment_Tokens::get_customer_tokens($customerId, $gatewayId);
            }
        );
    }
}

if (!function_exists('krepling_subscriptions_filter_visible_payment_tokens')) {
    function krepling_subscriptions_filter_visible_payment_tokens(array $tokens, $gatewayId = 'krepling', $context = '')
    {
        $tokens = krepling_subscriptions_reduce_payment_tokens($tokens, $gatewayId, $context);
        $visibleTokens = [];
        $hiddenSummaries = [];

        foreach ($tokens as $key => $paymentToken) {
            $paymentToken = krepling_subscriptions_get_payment_token_object($paymentToken);

            if (!($paymentToken instanceof WC_Payment_Token)) {
                continue;
            }

            $tokenSource = krepling_subscriptions_get_payment_token_source($paymentToken);
            if ($tokenSource === 'apple_pay') {
                $hiddenSummaries[] = [
                    'token_id' => absint($paymentToken->get_id()),
                    'source' => $tokenSource,
                ];
                continue;
            }

            $visibleTokens[$key] = $paymentToken;
        }

        if (!empty($hiddenSummaries)) {
            krepling_subscriptions_debug_log('payment_token.apple_pay_hidden', [
                'context' => sanitize_key((string) $context),
                'gateway_id' => sanitize_key((string) $gatewayId),
                'hidden' => $hiddenSummaries,
            ]);
        }

        return $visibleTokens;
    }
}

if (!function_exists('krepling_subscriptions_filter_customer_payment_tokens')) {
    function krepling_subscriptions_filter_customer_payment_tokens($tokens, $customerId = 0, $gatewayId = '')
    {
        if (!is_array($tokens) || empty($tokens)) {
            return $tokens;
        }

        if ($gatewayId !== '' && 'krepling' !== $gatewayId) {
            return $tokens;
        }

        unset($customerId);

        if (krepling_subscriptions_should_include_hidden_payment_tokens()) {
            return krepling_subscriptions_reduce_payment_tokens($tokens, 'krepling', 'customer_tokens_internal');
        }

        if (!krepling_subscriptions_should_offer_wc_payment_tokens_for_request('krepling')) {
            return [];
        }

        return krepling_subscriptions_filter_visible_payment_tokens($tokens, 'krepling', 'customer_tokens');
    }
}

if (!function_exists('krepling_subscriptions_filter_order_payment_tokens')) {
    function krepling_subscriptions_filter_order_payment_tokens($tokens, $orderId = 0)
    {
        if (!is_array($tokens) || empty($tokens)) {
            return $tokens;
        }

        unset($orderId);

        if (krepling_subscriptions_should_include_hidden_payment_tokens()) {
            return krepling_subscriptions_reduce_payment_tokens($tokens, 'krepling', 'order_tokens_internal');
        }

        return krepling_subscriptions_filter_visible_payment_tokens($tokens, 'krepling', 'order_tokens');
    }
}

if (!function_exists('krepling_subscriptions_find_customer_payment_token')) {
    function krepling_subscriptions_find_customer_payment_token($customerId, $cardId)
    {
        $customerId = absint($customerId);
        $cardId = sanitize_text_field((string) $cardId);

        if (
            $customerId < 1 ||
            $cardId === '' ||
            !class_exists('WC_Payment_Tokens')
        ) {
            return null;
        }

        $tokens = krepling_subscriptions_get_customer_tokens_internal($customerId, 'krepling');

        foreach ((array) $tokens as $paymentToken) {
            $paymentToken = krepling_subscriptions_get_payment_token_object($paymentToken);

            if (
                $paymentToken instanceof WC_Payment_Token &&
                method_exists($paymentToken, 'get_token') &&
                hash_equals((string) $paymentToken->get_token(), $cardId)
            ) {
                return $paymentToken;
            }
        }

        return null;
    }
}

if (!function_exists('krepling_subscriptions_find_matching_customer_payment_token')) {
    function krepling_subscriptions_find_matching_customer_payment_token($customerId, array $recurringMeta)
    {
        $customerId = absint($customerId);

        if (
            $customerId < 1 ||
            !class_exists('WC_Payment_Tokens')
        ) {
            return null;
        }

        $targetFingerprint = krepling_subscriptions_meta_card_fingerprint($recurringMeta);
        if ($targetFingerprint === '') {
            return null;
        }

        $tokens = krepling_subscriptions_reduce_payment_tokens(
            krepling_subscriptions_get_customer_tokens_internal($customerId, 'krepling'),
            'krepling',
            'matching_lookup'
        );

        foreach ((array) $tokens as $paymentToken) {
            $paymentToken = krepling_subscriptions_get_payment_token_object($paymentToken);

            if (
                $paymentToken instanceof WC_Payment_Token &&
                hash_equals(
                    krepling_subscriptions_payment_token_card_fingerprint($paymentToken),
                    $targetFingerprint
                )
            ) {
                return $paymentToken;
            }
        }

        return null;
    }
}

if (!function_exists('krepling_subscriptions_enrich_recurring_meta_from_customer_tokens')) {
    function krepling_subscriptions_enrich_recurring_meta_from_customer_tokens(array $meta)
    {
        $meta = krepling_subscriptions_normalize_payment_identifiers($meta);

        if (!empty($meta['payment_method_id'])) {
            return $meta;
        }

        $customerId = absint($meta['user_id'] ?? 0);
        if ($customerId < 1) {
            return $meta;
        }

        $matchingToken = krepling_subscriptions_find_matching_customer_payment_token($customerId, $meta);
        if (!($matchingToken instanceof WC_Payment_Token)) {
            return $meta;
        }

        $matchingTokenMeta = krepling_subscriptions_payment_token_to_meta($matchingToken, [
            'user_id' => $customerId,
        ]);
        $matchingTokenMeta = krepling_subscriptions_normalize_payment_identifiers($matchingTokenMeta);

        if (empty($matchingTokenMeta['payment_method_id'])) {
            return $meta;
        }

        $meta['payment_method_id'] = sanitize_text_field((string) $matchingTokenMeta['payment_method_id']);
        $meta['wc_payment_token_id'] = absint($matchingToken->get_id());

        foreach ([
            'card_id',
            'card_type',
            'card_brand',
            'card_expiry',
            'card_expiry_month',
            'card_expiry_year',
            'masked_card',
            'card_last4',
        ] as $key) {
            if (
                (!isset($meta[$key]) || $meta[$key] === '' || $meta[$key] === 0 || $meta[$key] === '0') &&
                isset($matchingTokenMeta[$key]) &&
                $matchingTokenMeta[$key] !== '' &&
                $matchingTokenMeta[$key] !== 0 &&
                $matchingTokenMeta[$key] !== '0'
            ) {
                $meta[$key] = $matchingTokenMeta[$key];
            }
        }

        return krepling_subscriptions_normalize_payment_identifiers($meta);
    }
}

if (!function_exists('krepling_subscriptions_upsert_payment_token')) {
    function krepling_subscriptions_upsert_payment_token(WC_Order $order, array $recurringMeta)
    {
        if (
            !class_exists('WC_Payment_Token_CC') ||
            !class_exists('WC_Payment_Tokens')
        ) {
            return 0;
        }

        $customerId = absint($order->get_customer_id());
        $paymentMethodId = sanitize_text_field((string) ($recurringMeta['payment_method_id'] ?? ''));
        $cardId = sanitize_text_field((string) ($recurringMeta['card_id'] ?? ''));
        $tokenValue = $paymentMethodId !== '' ? $paymentMethodId : $cardId;

        if ($customerId < 1 || $tokenValue === '') {
            // TODO: remove subscription checkout debug logging after the subscription implementation is stable.
            krepling_subscriptions_debug_log('payment_token.sync_skipped', [
                'order_id' => $order->get_id(),
                'customer_id' => $customerId,
                'has_payment_method_id' => $paymentMethodId !== '',
                'has_card_id' => $cardId !== '',
            ]);

            return 0;
        }

        $paymentToken = krepling_subscriptions_find_customer_payment_token($customerId, $tokenValue);
        if (!($paymentToken instanceof WC_Payment_Token_CC)) {
            $paymentToken = krepling_subscriptions_find_matching_customer_payment_token($customerId, $recurringMeta);
        }

        if (!($paymentToken instanceof WC_Payment_Token_CC)) {
            $paymentToken = new WC_Payment_Token_CC();
            $paymentToken->set_gateway_id('krepling');
            $paymentToken->set_user_id($customerId);
        }

        if ($tokenValue !== '') {
            $paymentToken->set_token($tokenValue);
        }

        if (method_exists($paymentToken, 'update_meta_data')) {
            $customerIdentifier = sanitize_text_field((string) ($recurringMeta['customer_id'] ?? ''));
            $paymentSource = sanitize_key((string) ($recurringMeta['payment_source'] ?? ''));

            if ($customerIdentifier !== '') {
                $paymentToken->update_meta_data('_krepling_customer_id', $customerIdentifier);
            } elseif (method_exists($paymentToken, 'delete_meta_data')) {
                $paymentToken->delete_meta_data('_krepling_customer_id');
            }

            if ($paymentSource !== '') {
                $paymentToken->update_meta_data('_krepling_payment_source', $paymentSource);
            } elseif (method_exists($paymentToken, 'delete_meta_data')) {
                $paymentToken->delete_meta_data('_krepling_payment_source');
            }
        }

        // TODO: remove saved-card/token storage debug logging after the UUID token migration is stable.
        krepling_subscriptions_debug_log('payment_token.sync_prepare', [
            'order_id' => $order->get_id(),
            'customer_id' => $customerId,
            'existing_token_id' => $paymentToken->get_id() ? absint($paymentToken->get_id()) : 0,
            'token_value' => krepling_subscriptions_debug_identifier_summary($tokenValue),
            'recurring_meta' => krepling_subscriptions_debug_meta_summary($recurringMeta),
        ]);

        $last4 = sanitize_text_field((string) ($recurringMeta['card_last4'] ?? ''));
        if ($last4 === '') {
            $last4 = krepling_subscriptions_card_last4($recurringMeta['masked_card'] ?? '');
        }

        $expiryMonth = sanitize_text_field((string) ($recurringMeta['card_expiry_month'] ?? ''));
        $expiryYear = sanitize_text_field((string) ($recurringMeta['card_expiry_year'] ?? ''));

        if ($expiryMonth === '' || $expiryYear === '') {
            [$expiryMonth, $expiryYear] = krepling_subscriptions_parse_expiry_parts($recurringMeta['card_expiry'] ?? '');
        }

        $cardType = krepling_subscriptions_normalize_card_type($recurringMeta['card_brand'] ?? $recurringMeta['card_type'] ?? '');

        if ($last4 !== '') {
            $paymentToken->set_last4($last4);
        }

        if ($expiryMonth !== '' && $expiryYear !== '') {
            $paymentToken->set_expiry_month($expiryMonth);
            $paymentToken->set_expiry_year($expiryYear);
        }

        if ($cardType !== '') {
            $paymentToken->set_card_type($cardType);
        }

        if (
            !$paymentToken->get_id() &&
            (
                $paymentToken->get_token() === '' ||
                $paymentToken->get_last4() === '' ||
                $paymentToken->get_expiry_month() === '' ||
                $paymentToken->get_expiry_year() === '' ||
                $paymentToken->get_card_type() === ''
            )
        ) {
            // TODO: remove subscription checkout debug logging after the subscription implementation is stable.
            krepling_subscriptions_debug_log('payment_token.sync_incomplete', [
                'order_id' => $order->get_id(),
                'customer_id' => $customerId,
                'has_token' => $paymentToken->get_token() !== '',
                'has_last4' => $paymentToken->get_last4() !== '',
                'has_expiry_month' => $paymentToken->get_expiry_month() !== '',
                'has_expiry_year' => $paymentToken->get_expiry_year() !== '',
                'has_card_type' => $paymentToken->get_card_type() !== '',
            ]);

            return 0;
        }

        $saved = $paymentToken->save();

        // TODO: remove subscription checkout debug logging after the subscription implementation is stable.
        krepling_subscriptions_debug_log('payment_token.sync_result', [
            'order_id' => $order->get_id(),
            'customer_id' => $customerId,
            'token_id' => $saved ? $paymentToken->get_id() : 0,
            'created_or_updated' => (bool) $saved,
        ]);

        return $saved ? absint($paymentToken->get_id()) : 0;
    }
}

if (!function_exists('krepling_subscriptions_attach_payment_token_to_order')) {
    function krepling_subscriptions_attach_payment_token_to_order(WC_Order $order, $paymentToken)
    {
        $paymentToken = krepling_subscriptions_get_payment_token_object($paymentToken);

        if (
            !($paymentToken instanceof WC_Payment_Token) ||
            !method_exists($order, 'add_payment_token') ||
            !method_exists($order, 'get_payment_tokens')
        ) {
            return;
        }

        foreach ((array) $order->get_payment_tokens() as $existingToken) {
            $existingToken = krepling_subscriptions_get_payment_token_object($existingToken);

            if (
                $existingToken instanceof WC_Payment_Token &&
                absint($existingToken->get_id()) === absint($paymentToken->get_id())
            ) {
                return;
            }
        }

        $order->add_payment_token($paymentToken);
    }
}

if (!function_exists('krepling_subscriptions_get_payment_token_for_order')) {
    function krepling_subscriptions_get_payment_token_for_order($order)
    {
        if (!($order instanceof WC_Order) || !class_exists('WC_Payment_Tokens')) {
            return null;
        }

        $keys = krepling_subscriptions_meta_keys();
        $preferredTokenId = absint($order->get_meta($keys['wc_payment_token_id'], true));

        if ($preferredTokenId > 0) {
            $paymentToken = WC_Payment_Tokens::get($preferredTokenId);

            if (
                $paymentToken instanceof WC_Payment_Token &&
                method_exists($paymentToken, 'get_gateway_id') &&
                'krepling' === $paymentToken->get_gateway_id()
            ) {
                return $paymentToken;
            }
        }

        if (!method_exists($order, 'get_payment_tokens')) {
            return null;
        }

        foreach ((array) $order->get_payment_tokens() as $paymentToken) {
            $paymentToken = krepling_subscriptions_get_payment_token_object($paymentToken);

            if (
                $paymentToken instanceof WC_Payment_Token &&
                method_exists($paymentToken, 'get_gateway_id') &&
                'krepling' === $paymentToken->get_gateway_id()
            ) {
                return $paymentToken;
            }
        }

        return null;
    }
}

if (!function_exists('krepling_subscriptions_get_customer_payment_tokens_for_order')) {
    function krepling_subscriptions_get_customer_payment_tokens_for_order($order, $gatewayId = 'krepling')
    {
        if (!($order instanceof WC_Order) || !class_exists('WC_Payment_Tokens')) {
            return [];
        }

        $customerId = absint($order->get_customer_id());
        if ($customerId < 1) {
            return [];
        }

        $tokens = krepling_subscriptions_reduce_payment_tokens(
            krepling_subscriptions_get_customer_tokens_internal($customerId, $gatewayId),
            $gatewayId,
            'change_payment_tokens'
        );
        $currentRecurringMeta = krepling_subscriptions_get_recurring_meta($order);
        $currentTokenId = absint($currentRecurringMeta['wc_payment_token_id'] ?? 0);
        $currentTokenSource = sanitize_key((string) ($currentRecurringMeta['payment_source'] ?? ''));

        $normalizedTokens = [];

        foreach ((array) $tokens as $paymentToken) {
            $paymentToken = krepling_subscriptions_get_payment_token_object($paymentToken);

            if (!($paymentToken instanceof WC_Payment_Token)) {
                continue;
            }

            $tokenId = absint($paymentToken->get_id());
            $tokenSource = krepling_subscriptions_get_payment_token_source(
                $paymentToken,
                ($tokenId > 0 && $currentTokenId > 0 && $tokenId === $currentTokenId) ? $currentTokenSource : ''
            );

            if ($tokenSource === 'apple_pay') {
                continue;
            }

            $normalizedTokens[] = $paymentToken;
        }

        return $normalizedTokens;
    }
}

if (!function_exists('krepling_subscriptions_get_preferred_change_payment_token_id')) {
    function krepling_subscriptions_get_preferred_change_payment_token_id($order)
    {
        $paymentToken = krepling_subscriptions_get_payment_token_for_order($order);

        return $paymentToken instanceof WC_Payment_Token
            ? absint($paymentToken->get_id())
            : 0;
    }
}

if (!function_exists('krepling_subscriptions_fill_recurring_meta_from_payment_token')) {
    function krepling_subscriptions_fill_recurring_meta_from_payment_token(array $recurringMeta, $order)
    {
        $paymentToken = krepling_subscriptions_get_payment_token_for_order($order);

        if (!($paymentToken instanceof WC_Payment_Token)) {
            return $recurringMeta;
        }

        $mergedMeta = $recurringMeta;
        $last4 = method_exists($paymentToken, 'get_last4') ? trim((string) $paymentToken->get_last4()) : '';
        $expiryMonth = method_exists($paymentToken, 'get_expiry_month') ? trim((string) $paymentToken->get_expiry_month()) : '';
        $expiryYear = method_exists($paymentToken, 'get_expiry_year') ? trim((string) $paymentToken->get_expiry_year()) : '';
        $cardType = method_exists($paymentToken, 'get_card_type') ? trim((string) $paymentToken->get_card_type()) : '';
        $gatewayToken = method_exists($paymentToken, 'get_token') ? trim((string) $paymentToken->get_token()) : '';

        if (empty($mergedMeta['wc_payment_token_id'])) {
            $mergedMeta['wc_payment_token_id'] = absint($paymentToken->get_id());
        }

        if ($gatewayToken !== '') {
            $identifiers = krepling_subscriptions_split_payment_identifier($gatewayToken);

            if (empty($mergedMeta['payment_method_id']) && $identifiers['payment_method_id'] !== '') {
                $mergedMeta['payment_method_id'] = $identifiers['payment_method_id'];
            }

            if (empty($mergedMeta['card_id']) && $identifiers['card_id'] !== '') {
                $mergedMeta['card_id'] = $identifiers['card_id'];
            }
        }

        if (empty($mergedMeta['masked_card']) && $last4 !== '') {
            $mergedMeta['masked_card'] = '**** **** **** ' . $last4;
        }

        if (empty($mergedMeta['card_last4']) && $last4 !== '') {
            $mergedMeta['card_last4'] = $last4;
        }

        if (empty($mergedMeta['card_type']) && $cardType !== '') {
            $mergedMeta['card_type'] = krepling_subscriptions_gateway_card_type_from_token($cardType);
        }

        if (empty($mergedMeta['card_brand']) && $cardType !== '') {
            $mergedMeta['card_brand'] = krepling_subscriptions_normalize_card_type($cardType);
        }

        if (empty($mergedMeta['card_expiry']) && $expiryMonth !== '' && $expiryYear !== '') {
            $mergedMeta['card_expiry'] = sprintf(
                '%02d/%02d',
                absint($expiryMonth),
                absint(substr($expiryYear, -2))
            );
        }

        if (empty($mergedMeta['card_expiry_month']) && $expiryMonth !== '') {
            $mergedMeta['card_expiry_month'] = $expiryMonth;
        }

        if (empty($mergedMeta['card_expiry_year']) && $expiryYear !== '') {
            $mergedMeta['card_expiry_year'] = $expiryYear;
        }

        return $mergedMeta;
    }
}

if (!function_exists('krepling_subscriptions_posted_wc_payment_token_id')) {
    function krepling_subscriptions_posted_wc_payment_token_id($gatewayId = 'krepling')
    {
        $candidateKeys = [
            'wc-' . sanitize_key((string) $gatewayId) . '-payment-token',
            'payment_token',
            'wc_payment_token',
        ];

        foreach ($candidateKeys as $candidateKey) {
            $value = krepling_subscriptions_post_value($candidateKey);

            if ($value === '' || $value === 'new' || !ctype_digit($value)) {
                continue;
            }

            return absint($value);
        }

        return 0;
    }
}

if (!function_exists('krepling_subscriptions_payment_token_to_meta')) {
    function krepling_subscriptions_payment_token_to_meta($paymentToken, array $base = [])
    {
        $paymentToken = krepling_subscriptions_get_payment_token_object($paymentToken);

        if (!($paymentToken instanceof WC_Payment_Token)) {
            return $base;
        }

        $gatewayToken = method_exists($paymentToken, 'get_token')
            ? sanitize_text_field((string) $paymentToken->get_token())
            : '';
        $cardType = method_exists($paymentToken, 'get_card_type')
            ? (string) $paymentToken->get_card_type()
            : '';
        $normalizedCardType = krepling_subscriptions_gateway_card_type_from_token($cardType);
        $last4 = method_exists($paymentToken, 'get_last4')
            ? sanitize_text_field((string) $paymentToken->get_last4())
            : '';
        $expiryMonth = method_exists($paymentToken, 'get_expiry_month')
            ? sprintf('%02d', absint($paymentToken->get_expiry_month()))
            : '';
        $expiryYear = method_exists($paymentToken, 'get_expiry_year')
            ? sanitize_text_field((string) $paymentToken->get_expiry_year())
            : '';
        $cardExpiry = ($expiryMonth !== '' && $expiryYear !== '')
            ? sprintf('%02d/%02d', absint($expiryMonth), absint(substr($expiryYear, -2)))
            : '';
        $identifiers = krepling_subscriptions_split_payment_identifier($gatewayToken);
        $storedCustomerId = method_exists($paymentToken, 'get_meta')
            ? sanitize_text_field((string) $paymentToken->get_meta('_krepling_customer_id', true))
            : '';
        $paymentSource = krepling_subscriptions_get_payment_token_source($paymentToken);
        $customerId = !empty($base['customer_id'])
            ? sanitize_text_field((string) $base['customer_id'])
            : $storedCustomerId;

        return array_merge($base, [
            'user_id' => !empty($base['user_id'])
                ? absint($base['user_id'])
                : (method_exists($paymentToken, 'get_user_id') ? absint($paymentToken->get_user_id()) : 0),
            'customer_id' => $customerId,
            'payment_method_id' => $identifiers['payment_method_id'],
            'card_id' => $identifiers['card_id'],
            'wc_payment_token_id' => absint($paymentToken->get_id()),
            'card_type' => $normalizedCardType,
            'card_brand' => krepling_subscriptions_normalize_card_type($cardType),
            'card_expiry' => $cardExpiry,
            'card_expiry_month' => $expiryMonth,
            'card_expiry_year' => $expiryYear,
            'masked_card' => $last4 !== '' ? '**** **** **** ' . $last4 : '',
            'card_last4' => $last4,
            'payment_source' => $paymentSource !== '' ? $paymentSource : sanitize_key((string) ($base['payment_source'] ?? '')),
        ]);
    }
}

if (!function_exists('krepling_subscriptions_payment_token_to_saved_method')) {
    function krepling_subscriptions_payment_token_to_saved_method($paymentToken, array $baseMeta = [])
    {
        $paymentToken = krepling_subscriptions_get_payment_token_object($paymentToken);

        if (!($paymentToken instanceof WC_Payment_Token)) {
            return null;
        }

        $meta = krepling_subscriptions_payment_token_to_meta($paymentToken, $baseMeta);
        [$firstName, $lastName] = krepling_subscriptions_split_cardholder_name((string) ($meta['card_name'] ?? ''));
        $cardIdentifier = sanitize_text_field((string) ($meta['payment_method_id'] ?? ''));
        if ($cardIdentifier === '') {
            $cardIdentifier = sanitize_text_field((string) ($meta['card_id'] ?? ''));
        }

        return (object) [
            'cardId' => $cardIdentifier,
            'maskedCardNumber' => sanitize_text_field((string) ($meta['masked_card'] ?? '')),
            'expiryDate' => sanitize_text_field((string) ($meta['card_expiry'] ?? '')),
            'cardType' => sanitize_key((string) ($meta['card_type'] ?? '')),
            'cardHolderFirstName' => sanitize_text_field($firstName),
            'cardHolderLastName' => sanitize_text_field($lastName),
        ];
    }
}

if (!function_exists('krepling_subscriptions_fill_missing_recurring_meta_from_sources')) {
    function krepling_subscriptions_fill_missing_recurring_meta_from_sources(WC_Order $order, array $meta)
    {
        $sources = [$order];

        if (function_exists('wcs_get_subscriptions_for_renewal_order')) {
            foreach ((array) wcs_get_subscriptions_for_renewal_order($order) as $subscription) {
                if (!($subscription instanceof WC_Order)) {
                    continue;
                }

                $sources[] = $subscription;

                if (method_exists($subscription, 'get_parent_id')) {
                    $parentOrderId = absint($subscription->get_parent_id());
                    if ($parentOrderId > 0) {
                        $parentOrder = wc_get_order($parentOrderId);
                        if ($parentOrder instanceof WC_Order) {
                            $sources[] = $parentOrder;
                        }
                    }
                }
            }
        }

        foreach ($sources as $source) {
            if (!($source instanceof WC_Order)) {
                continue;
            }

            $sourceMeta = krepling_subscriptions_get_recurring_meta($source);
            $sourceMeta = krepling_subscriptions_fill_recurring_meta_from_payment_token($sourceMeta, $source);

            foreach ($sourceMeta as $key => $value) {
                $isEmpty = !isset($meta[$key]) || $meta[$key] === '' || $meta[$key] === 0 || $meta[$key] === '0';
                if ($isEmpty && $value !== '' && $value !== null && $value !== 0 && $value !== '0') {
                    $meta[$key] = $value;
                }
            }
        }

        if (empty($meta['email'])) {
            $meta['email'] = krepling_subscriptions_order_email($order);
        }

        if (empty($meta['user_id'])) {
            $meta['user_id'] = absint($order->get_customer_id());
        }

        return krepling_subscriptions_enrich_recurring_meta_from_customer_tokens($meta);
    }
}

if (!function_exists('krepling_subscriptions_merge_selected_payment_meta_with_sources')) {
    function krepling_subscriptions_merge_selected_payment_meta_with_sources(
        array $selectedMeta,
        array $sourceMeta,
        $context = ''
    ) {
        $selectedMeta = krepling_subscriptions_normalize_payment_identifiers($selectedMeta);
        $sourceMeta = krepling_subscriptions_normalize_payment_identifiers($sourceMeta);
        $mergedMeta = array_merge($sourceMeta, $selectedMeta);
        $selectedCustomerId = sanitize_text_field((string) ($selectedMeta['customer_id'] ?? ''));
        $sourceCustomerId = sanitize_text_field((string) ($sourceMeta['customer_id'] ?? ''));
        $selectedPaymentMethodId = sanitize_text_field((string) ($selectedMeta['payment_method_id'] ?? ''));
        $sourcePaymentMethodId = sanitize_text_field((string) ($sourceMeta['payment_method_id'] ?? ''));
        $selectedCardId = sanitize_text_field((string) ($selectedMeta['card_id'] ?? ''));
        $sourceCardId = sanitize_text_field((string) ($sourceMeta['card_id'] ?? ''));
        $selectedFingerprint = krepling_subscriptions_meta_card_fingerprint($selectedMeta);
        $sourceFingerprint = krepling_subscriptions_meta_card_fingerprint($sourceMeta);
        $sameCard = (
            $selectedFingerprint !== '' &&
            $sourceFingerprint !== '' &&
            hash_equals($selectedFingerprint, $sourceFingerprint)
        );

        if ($sourceCustomerId !== '' && $selectedCustomerId === '') {
            $mergedMeta['customer_id'] = $sourceCustomerId;
        }

        $preferSelectedSelection = in_array(
            sanitize_key((string) $context),
            ['wc_token', 'saved_card'],
            true
        );

        if (
            $sourcePaymentMethodId !== '' &&
            (
                $selectedPaymentMethodId === '' ||
                (!$preferSelectedSelection && $sameCard) ||
                ($sameCard && $selectedCardId !== '' && !krepling_subscriptions_is_uuid($selectedCardId))
            )
        ) {
            $mergedMeta['payment_method_id'] = $sourcePaymentMethodId;
        }

        if (
            $sourceCardId !== '' &&
            (
                $selectedCardId === '' ||
                (!$preferSelectedSelection && $sameCard)
            )
        ) {
            $mergedMeta['card_id'] = $sourceCardId;
        }

        if (
            $sourcePaymentMethodId !== '' &&
            $selectedPaymentMethodId !== '' &&
            !hash_equals($sourcePaymentMethodId, $selectedPaymentMethodId)
        ) {
            krepling_subscriptions_debug_log('recurring_meta.identifier_preference', [
                'context' => sanitize_key((string) $context),
                'same_card' => $sameCard,
                'selected_payment_method_id' => $selectedPaymentMethodId,
                'source_payment_method_id' => $sourcePaymentMethodId,
                'selected_customer_id' => $selectedCustomerId,
                'source_customer_id' => $sourceCustomerId,
            ]);
        }

        return $mergedMeta;
    }
}

if (!function_exists('krepling_subscriptions_get_posted_wc_payment_token')) {
    function krepling_subscriptions_get_posted_wc_payment_token(WC_Order $order, $gatewayId = 'krepling')
    {
        $paymentTokenId = krepling_subscriptions_posted_wc_payment_token_id($gatewayId);

        return krepling_subscriptions_resolve_wc_payment_token_for_order(
            $order,
            $paymentTokenId,
            $gatewayId
        );
    }
}

if (!function_exists('krepling_subscriptions_resolve_wc_payment_token_for_order')) {
    function krepling_subscriptions_resolve_wc_payment_token_for_order(WC_Order $order, $paymentTokenId, $gatewayId = 'krepling')
    {
        $paymentTokenId = absint($paymentTokenId);

        if (
            $paymentTokenId < 1 ||
            !class_exists('WC_Payment_Tokens')
        ) {
            return null;
        }

        $paymentToken = WC_Payment_Tokens::get($paymentTokenId);

        if (
            !($paymentToken instanceof WC_Payment_Token) ||
            !method_exists($paymentToken, 'get_gateway_id') ||
            $paymentToken->get_gateway_id() !== $gatewayId
        ) {
            throw new Exception(esc_html__('The selected saved payment method is invalid.', 'krepling-pay-for-woocommerce'));
        }

        $expectedCustomerId = absint($order->get_customer_id());
        $tokenCustomerId = method_exists($paymentToken, 'get_user_id')
            ? absint($paymentToken->get_user_id())
            : 0;

        if ($expectedCustomerId > 0 && $tokenCustomerId > 0 && $tokenCustomerId !== $expectedCustomerId) {
            throw new Exception(esc_html__('The selected saved payment method does not belong to this customer.', 'krepling-pay-for-woocommerce'));
        }

        return $paymentToken;
    }
}
