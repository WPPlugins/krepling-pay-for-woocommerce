<?php

defined('ABSPATH') || exit;

if (!function_exists('krepling_subscriptions_get_auth_context')) {
    function krepling_subscriptions_get_auth_context()
    {
        $token = trim((string) krepling_wc_session_get('token_info', ''));
        $loginEmail = krepling_wc_session_login_email();
        $userDetail = krepling_wc_session_user_detail();

        if (
            $token === '' ||
            !is_email($loginEmail) ||
            !is_object($userDetail) ||
            !isset($userDetail->userVM) ||
            !is_object($userDetail->userVM) ||
            empty($userDetail->userVM->userId)
        ) {
            return null;
        }

        return [
            'token' => $token,
            'login_email' => $loginEmail,
            'user_detail' => $userDetail,
            'user_id' => absint($userDetail->userVM->userId),
        ];
    }
}

if (!function_exists('krepling_subscriptions_extract_secret_from_user_detail')) {
    function krepling_subscriptions_extract_secret_from_user_detail($userDetail)
    {
        $candidates = [];

        if (is_object($userDetail)) {
            $candidates[] = isset($userDetail->password) ? (string) $userDetail->password : '';
            $candidates[] = isset($userDetail->Password) ? (string) $userDetail->Password : '';
        }

        if (is_object($userDetail) && isset($userDetail->userVM) && is_object($userDetail->userVM)) {
            $candidates[] = isset($userDetail->userVM->password) ? (string) $userDetail->userVM->password : '';
            $candidates[] = isset($userDetail->userVM->Password) ? (string) $userDetail->userVM->Password : '';
            $candidates[] = isset($userDetail->userVM->userPassword) ? (string) $userDetail->userVM->userPassword : '';
            $candidates[] = isset($userDetail->userVM->UserPassword) ? (string) $userDetail->userVM->UserPassword : '';
        }

        foreach ($candidates as $candidate) {
            $candidate = trim($candidate);
            if ($candidate !== '') {
                return $candidate;
            }
        }

        return '';
    }
}

if (!function_exists('krepling_subscriptions_payment_method_to_meta')) {
    function krepling_subscriptions_payment_method_to_meta($paymentMethod, array $base = [])
    {
        $masked = sanitize_text_field((string) ($paymentMethod->maskedCardNumber ?? ''));
        $cardName = trim(
            implode(
                ' ',
                array_filter([
                    sanitize_text_field((string) ($paymentMethod->cardHolderFirstName ?? '')),
                    sanitize_text_field((string) ($paymentMethod->cardHolderLastName ?? '')),
                ])
            )
        );
        $cardType = sanitize_key((string) ($paymentMethod->cardType ?? ''));
        $cardExpiry = sanitize_text_field((string) ($paymentMethod->expiryDate ?? ''));
        [$expiryMonth, $expiryYear] = krepling_subscriptions_parse_expiry_parts($cardExpiry);
        $rawCardId = sanitize_text_field((string) ($paymentMethod->cardId ?? ''));
        $explicitPaymentMethodId = sanitize_text_field((string) ($paymentMethod->paymentMethodId ?? ''));
        $explicitCustomerId = sanitize_text_field((string) ($paymentMethod->customerId ?? ''));
        $identifiers = krepling_subscriptions_split_payment_identifier(
            $rawCardId !== '' ? $rawCardId : $explicitPaymentMethodId
        );
        $paymentMethodId = $explicitPaymentMethodId !== ''
            ? $explicitPaymentMethodId
            : sanitize_text_field((string) ($identifiers['payment_method_id'] ?? ''));
        $cardId = sanitize_text_field((string) ($identifiers['card_id'] ?? ''));
        $last4 = preg_replace('/\D+/', '', $masked);
        $last4 = $last4 !== '' ? substr($last4, -4) : '';
        $normalizedMasked = $last4 !== '' ? '**** **** **** ' . $last4 : $masked;

        return array_merge($base, [
            'customer_id' => $explicitCustomerId !== ''
                ? $explicitCustomerId
                : sanitize_text_field((string) ($base['customer_id'] ?? '')),
            'payment_method_id' => $paymentMethodId,
            'card_id' => $cardId,
            'card_type' => $cardType,
            'card_brand' => krepling_subscriptions_normalize_card_type($cardType),
            'card_expiry' => $cardExpiry,
            'card_expiry_month' => $expiryMonth,
            'card_expiry_year' => $expiryYear,
            'card_name' => $cardName,
            'masked_card' => $normalizedMasked,
            'card_last4' => $last4,
        ]);
    }
}

if (!function_exists('krepling_subscriptions_mask_card')) {
    function krepling_subscriptions_mask_card($cardNumber)
    {
        $digits = preg_replace('/\D+/', '', (string) $cardNumber);

        if ($digits === '' || strlen($digits) < 4) {
            return '';
        }

        return '**** **** **** ' . substr($digits, -4);
    }
}

if (!function_exists('krepling_subscriptions_new_card_meta')) {
    function krepling_subscriptions_new_card_meta(array $validatedCard, $cardId, array $base = [])
    {
        [$expiryMonth, $expiryYear] = krepling_subscriptions_parse_expiry_parts((string) ($validatedCard['expiry'] ?? ''));
        $cardType = sanitize_key((string) ($validatedCard['card_type'] ?? ''));
        $identifiers = krepling_subscriptions_split_payment_identifier($cardId);

        return array_merge($base, [
            'payment_method_id' => $identifiers['payment_method_id'],
            'card_id' => $identifiers['card_id'],
            'card_type' => $cardType,
            'card_brand' => krepling_subscriptions_normalize_card_type($cardType),
            'card_expiry' => sanitize_text_field((string) ($validatedCard['expiry'] ?? '')),
            'card_expiry_month' => $expiryMonth,
            'card_expiry_year' => $expiryYear,
            'card_name' => sanitize_text_field((string) ($validatedCard['card_holder_name'] ?? '')),
            'masked_card' => krepling_subscriptions_mask_card($validatedCard['number'] ?? ''),
            'card_last4' => substr(preg_replace('/\D+/', '', (string) ($validatedCard['number'] ?? '')), -4),
        ]);
    }
}

if (!function_exists('krepling_subscriptions_refresh_user_detail')) {
    function krepling_subscriptions_refresh_user_detail(array $auth)
    {
        $upstream = krepling_service_private_upstream(
            '/account/user-details',
            [
                'Email' => $auth['login_email'],
                'UserToken' => $auth['token'],
            ]
        );

        if (
            !isset($upstream['status']) ||
            !in_array((int) $upstream['status'], [1, 200], true) ||
            empty($upstream['user_detail'])
        ) {
            return null;
        }

        $userDetail = json_decode(wp_json_encode($upstream['user_detail']));

        if ($userDetail) {
            krepling_store_user_detail_state($userDetail);
        }

        return $userDetail ?: null;
    }
}

if (!function_exists('krepling_subscriptions_find_matching_payment_method')) {
    function krepling_subscriptions_find_matching_payment_method($userDetail, array $validatedCard)
    {
        $paymentMethods = function_exists('krepling_get_distinct_saved_payment_methods')
            ? krepling_get_distinct_saved_payment_methods($userDetail, 'subscription_matching')
            : [];

        if (empty($paymentMethods)) {
            if (
                !is_object($userDetail) ||
                !isset($userDetail->paymentMethodVM) ||
                !is_array($userDetail->paymentMethodVM)
            ) {
                return null;
            }

            $paymentMethods = $userDetail->paymentMethodVM;
        }

        if (empty($paymentMethods)) {
            return null;
        }

        $targetExpiry = sanitize_text_field((string) ($validatedCard['expiry'] ?? ''));
        $targetType = sanitize_key((string) ($validatedCard['card_type'] ?? ''));
        $targetLast4 = substr(preg_replace('/\D+/', '', (string) ($validatedCard['number'] ?? '')), -4);

        foreach ($paymentMethods as $paymentMethod) {
            $expiry = sanitize_text_field((string) ($paymentMethod->expiryDate ?? ''));
            $type = sanitize_key((string) ($paymentMethod->cardType ?? ''));
            $last4 = preg_replace('/\D+/', '', (string) ($paymentMethod->maskedCardNumber ?? ''));
            $last4 = substr($last4, -4);

            if ($expiry === $targetExpiry && $type === $targetType && $last4 === $targetLast4) {
                return $paymentMethod;
            }
        }

        return null;
    }
}

if (!function_exists('krepling_subscriptions_split_cardholder_name')) {
    function krepling_subscriptions_split_cardholder_name($fullName)
    {
        $parts = preg_split('/\s+/', trim((string) $fullName), 2);

        return [
            $parts[0] ?? '',
            $parts[1] ?? '',
        ];
    }
}

if (!function_exists('krepling_subscriptions_order_email')) {
    function krepling_subscriptions_order_email(WC_Order $order)
    {
        $email = sanitize_email((string) $order->get_billing_email());

        if (!is_email($email) && function_exists('WC')) {
            $wc = WC();
            if ($wc && isset($wc->customer) && is_object($wc->customer) && method_exists($wc->customer, 'get_billing_email')) {
                $email = sanitize_email((string) $wc->customer->get_billing_email());
            }
        }

        return is_email($email) ? $email : '';
    }
}

if (!function_exists('krepling_subscriptions_order_phone')) {
    function krepling_subscriptions_order_phone(WC_Order $order)
    {
        $phone = preg_replace('/\D+/', '', (string) $order->get_billing_phone());

        if ($phone === '' && function_exists('WC')) {
            $wc = WC();
            if ($wc && isset($wc->customer) && is_object($wc->customer) && method_exists($wc->customer, 'get_billing_phone')) {
                $phone = preg_replace('/\D+/', '', (string) $wc->customer->get_billing_phone());
            }
        }

        return $phone;
    }
}

if (!function_exists('krepling_subscriptions_order_country_code')) {
    function krepling_subscriptions_order_country_code(WC_Order $order)
    {
        $country = strtoupper(trim((string) $order->get_billing_country()));

        if ($country === '' && function_exists('WC')) {
            $wc = WC();
            if ($wc && isset($wc->customer) && is_object($wc->customer) && method_exists($wc->customer, 'get_billing_country')) {
                $country = strtoupper(trim((string) $wc->customer->get_billing_country()));
            }
        }

        if (function_exists('krepling_wc_block_payment_country_dial_code')) {
            return krepling_wc_block_payment_country_dial_code($country);
        }

        return '';
    }
}

if (!function_exists('krepling_subscriptions_apply_selected_address_to_order')) {
    function krepling_subscriptions_apply_selected_address_to_order(WC_Order $order, $selectedAddress)
    {
        if (!is_object($selectedAddress)) {
            return;
        }

        $shippingCountry = strtoupper(trim((string) ($selectedAddress->country ?? '')));
        $shippingState = trim((string) ($selectedAddress->state ?? ''));
        $billingCountry = strtoupper(trim((string) ($selectedAddress->billingCountry ?? '')));
        $billingState = trim((string) ($selectedAddress->billingState ?? ''));

        if ($billingCountry === '' || $billingState === '') {
            $billingCountry = $shippingCountry;
            $billingState = $shippingState;
        }

        $order->set_shipping_address_1(trim((string) ($selectedAddress->streetAddress1 ?? '')));
        $order->set_shipping_address_2(trim((string) ($selectedAddress->streetAddress2 ?? '')));
        $order->set_shipping_city(trim((string) ($selectedAddress->city ?? '')));
        $order->set_shipping_postcode(trim((string) ($selectedAddress->zipCode ?? '')));
        $order->set_shipping_country($shippingCountry);
        $order->set_shipping_state(krepling_get_state_code($shippingCountry, $shippingState));

        $order->set_billing_address_1(trim((string) ($selectedAddress->billingAddress1 ?? $selectedAddress->streetAddress1 ?? '')));
        $order->set_billing_address_2(trim((string) ($selectedAddress->billingAddress2 ?? $selectedAddress->streetAddress2 ?? '')));
        $order->set_billing_city(trim((string) ($selectedAddress->billingCity ?? $selectedAddress->city ?? '')));
        $order->set_billing_postcode(trim((string) ($selectedAddress->billingZip ?? $selectedAddress->zipCode ?? '')));
        $order->set_billing_country($billingCountry);
        $order->set_billing_state(krepling_get_state_code($billingCountry, $billingState));
    }
}

if (!function_exists('krepling_subscriptions_auth_selected_address')) {
    function krepling_subscriptions_auth_selected_address(array $auth)
    {
        $addressId = absint(krepling_subscriptions_post_value('radiosButton'));

        if ($addressId < 1) {
            return null;
        }

        return krepling_find_checkout_address($auth['user_detail'], $addressId);
    }
}

if (!function_exists('krepling_subscriptions_build_authorization_payload')) {
    function krepling_subscriptions_build_authorization_payload(
        WC_Order $order,
        array $meta,
        array $card = []
    ) {
        $settings = get_option('woocommerce_krepling_settings', []);
        $merchantId = trim((string) ($settings['merchant_id'] ?? ''));

        if ($merchantId === '') {
            throw new Exception(esc_html__('Krepling payment is not configured correctly. Please contact the store administrator.', 'krepling-pay-for-woocommerce'));
        }

        $deliveryAddress = function_exists('krepling_wc_block_payment_order_address')
            ? krepling_wc_block_payment_order_address($order, 'shipping')
            : [
                'address1' => trim((string) $order->get_shipping_address_1()),
                'address2' => trim((string) $order->get_shipping_address_2()),
                'city' => trim((string) $order->get_shipping_city()),
                'state' => trim((string) $order->get_shipping_state()),
                'postcode' => trim((string) $order->get_shipping_postcode()),
                'country' => trim((string) $order->get_shipping_country()),
                'region' => trim((string) $order->get_shipping_state()),
            ];
        $billingAddress = function_exists('krepling_wc_block_payment_order_address')
            ? krepling_wc_block_payment_order_address($order, 'billing')
            : [
                'address1' => trim((string) $order->get_billing_address_1()),
                'address2' => trim((string) $order->get_billing_address_2()),
                'city' => trim((string) $order->get_billing_city()),
                'state' => trim((string) $order->get_billing_state()),
                'postcode' => trim((string) $order->get_billing_postcode()),
                'country' => trim((string) $order->get_billing_country()),
                'region' => trim((string) $order->get_billing_state()),
            ];
        $amounts = function_exists('krepling_wc_block_payment_order_totals')
            ? krepling_wc_block_payment_order_totals($order)
            : [
                'total' => number_format((float) $order->get_total(), 2, '.', ''),
            ];
        $currency = $order->get_currency() ?: get_woocommerce_currency();
        $currencySymbol = get_woocommerce_currency_symbol($currency);
        $email = !empty($meta['email']) ? sanitize_email((string) $meta['email']) : krepling_subscriptions_order_email($order);
        $phone = krepling_subscriptions_order_phone($order);
        $countryCode = krepling_subscriptions_order_country_code($order);
        $fullName = function_exists('krepling_wc_block_payment_order_full_name')
            ? krepling_wc_block_payment_order_full_name(
                $order,
                ['card_holder_name' => $meta['card_name'] ?? '']
            )
            : trim((string) $order->get_formatted_billing_full_name());
        $cardholder = trim((string) ($meta['card_name'] ?? ''));

        if ($cardholder === '') {
            $cardholder = $fullName;
        }

        if ($email === '') {
            throw new Exception(esc_html__('Enter a valid email address before placing the order.', 'krepling-pay-for-woocommerce'));
        }

        $nameParts = krepling_subscriptions_split_cardholder_name($cardholder);
        $cardNumber = !empty($card['number'])
            ? krepling_wc_block_payment_encrypt_value((string) $card['number'], $merchantId)
            : krepling_wc_block_payment_encrypt_value('', $merchantId);
        $expiry = !empty($card['expiry'])
            ? krepling_wc_block_payment_encrypt_value((string) $card['expiry'], $merchantId)
            : krepling_wc_block_payment_encrypt_value((string) ($meta['card_expiry'] ?? ''), $merchantId);
        $cvv = !empty($card['cvv'])
            ? krepling_wc_block_payment_encrypt_value((string) $card['cvv'], $merchantId)
            : null;

        $eCom = [];
        if ($cvv !== null && $cvv !== '') {
            $eCom['cvc2'] = $cvv;
        }

        return [
            'data' => [
                'id' => null,
                'type' => 'authorisations',
                'attributes' => [
                    'amount' => [
                        'currency' => $currency,
                        'value' => $amounts['total'],
                        'symbol' => $currencySymbol,
                    ],
                    'transactionDate' => gmdate('Y-m-d\TH:i:s\Z'),
                    'expiryDate' => $expiry,
                    'transactionType' => '00',
                    'externalReference' => (string) $order->get_id(),
                    // Do not send placeholder 3DS fields on the legacy authorisation path.
                    'eCom' => $eCom,
                    'pos' => ['posCondition' => '59'],
                    'messageTypeId' => '0200',
                    'cardNumber' => $cardNumber,
                    'avs' => [
                        'postCode' => (string) ($deliveryAddress['postcode'] ?? ''),
                        'streetAddress' => (string) ($deliveryAddress['address1'] ?? ''),
                    ],
                    'CardHolderFirstName' => $nameParts[0],
                    'CardHolderLastName' => $nameParts[1],
                    'CardHolderFullName' => $cardholder,
                    'Email' => $email,
                    'Phone' => $phone,
                    'CountryCode' => $countryCode,
                    'FullName' => $fullName,
                    'Address' => (string) ($deliveryAddress['address1'] ?? ''),
                    'Address1' => (string) ($deliveryAddress['address2'] ?? ''),
                    'City' => (string) ($deliveryAddress['city'] ?? ''),
                    'State' => (string) ($deliveryAddress['region'] ?? ''),
                    'ZipCode' => (string) ($deliveryAddress['postcode'] ?? ''),
                    'Country' => (string) ($deliveryAddress['country'] ?? ''),
                    'BillingAddress' => (string) ($billingAddress['address1'] ?? ''),
                    'BillingAddress1' => (string) ($billingAddress['address2'] ?? ''),
                    'BillingCity' => (string) ($billingAddress['city'] ?? ''),
                    'BillingState' => (string) ($billingAddress['region'] ?? ''),
                    'BillingZipCode' => (string) ($billingAddress['postcode'] ?? ''),
                    'BillingCountry' => (string) ($billingAddress['country'] ?? ''),
                    'UserId' => (string) absint($meta['user_id'] ?? 0),
                    'AddressId' => (string) absint($meta['address_id'] ?? 0),
                    'CardType' => sanitize_key((string) ($meta['card_type'] ?? $card['card_type'] ?? '')),
                    'PaymentStatus' => false,
                    'CardId' => sanitize_text_field((string) ($meta['card_id'] ?? '')),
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

if (!function_exists('krepling_subscriptions_response_detail_message')) {
    function krepling_subscriptions_response_detail_message($detail)
    {
        if (is_scalar($detail)) {
            return trim(wp_strip_all_tags((string) $detail));
        }

        if (is_object($detail)) {
            $detail = (array) $detail;
        }

        if (!is_array($detail)) {
            return '';
        }

        $messages = [];

        foreach ($detail as $item) {
            if (is_scalar($item)) {
                $message = trim(wp_strip_all_tags((string) $item));
                if ($message !== '') {
                    $messages[] = $message;
                }
                continue;
            }

            if (is_object($item)) {
                $item = (array) $item;
            }

            if (is_array($item)) {
                if (!empty($item['msg']) && is_scalar($item['msg'])) {
                    $messages[] = trim(wp_strip_all_tags((string) $item['msg']));
                    continue;
                }

                $nested = krepling_subscriptions_response_detail_message($item);
                if ($nested !== '') {
                    $messages[] = $nested;
                }
            }
        }

        $messages = array_values(array_filter(array_unique($messages)));

        return implode(' ', $messages);
    }
}

if (!function_exists('krepling_subscriptions_extract_response_field_recursive')) {
    function krepling_subscriptions_extract_response_field_recursive($response, $key, &$found = false)
    {
        if (is_object($response)) {
            $response = (array) $response;
        }

        if (!is_array($response)) {
            return null;
        }

        if (array_key_exists($key, $response) && $response[$key] !== '' && $response[$key] !== null) {
            $found = true;
            return $response[$key];
        }

        foreach ($response as $value) {
            if (!is_array($value) && !is_object($value)) {
                continue;
            }

            $result = krepling_subscriptions_extract_response_field_recursive($value, $key, $found);
            if ($found) {
                return $result;
            }
        }

        return null;
    }
}

if (!function_exists('krepling_subscriptions_extract_response_field')) {
    function krepling_subscriptions_extract_response_field($response, array $keys, $default = '')
    {
        foreach ($keys as $key) {
            $found = false;
            $value = krepling_subscriptions_extract_response_field_recursive($response, $key, $found);
            if ($found) {
                return $value;
            }
        }

        return $default;
    }
}

if (!function_exists('krepling_subscriptions_extract_response_status')) {
    function krepling_subscriptions_extract_response_status($response)
    {
        return (int) krepling_subscriptions_extract_response_field($response, ['status', 'Status'], 0);
    }
}

if (!function_exists('krepling_subscriptions_extract_response_message')) {
    function krepling_subscriptions_extract_response_message($response, $default)
    {
        $message = krepling_subscriptions_extract_response_field(
            $response,
            ['message', 'Message', 'detail', 'Detail', 'error', 'Error'],
            ''
        );

        if (is_array($message) || is_object($message)) {
            $message = krepling_subscriptions_response_detail_message($message);
        } else {
            $message = trim(wp_strip_all_tags((string) $message));
        }

        return $message !== '' ? $message : $default;
    }
}

if (!function_exists('krepling_subscriptions_extract_card_id')) {
    function krepling_subscriptions_extract_card_id($response)
    {
        return sanitize_text_field((string) krepling_subscriptions_extract_response_field(
            $response,
            ['cardId', 'CardId', 'cardTypeId', 'CardTypeId'],
            ''
        ));
    }
}

if (!function_exists('krepling_subscriptions_extract_user_id')) {
    function krepling_subscriptions_extract_user_id($response)
    {
        return absint(krepling_subscriptions_extract_response_field($response, ['id', 'Id', 'userId', 'UserId'], 0));
    }
}

if (!function_exists('krepling_subscriptions_extract_temp_password')) {
    function krepling_subscriptions_extract_temp_password($response)
    {
        return trim((string) krepling_subscriptions_extract_response_field(
            $response,
            ['temproryPassword', 'TemproryPassword', 'temporaryPassword', 'TemporaryPassword'],
            ''
        ));
    }
}

if (!function_exists('krepling_subscriptions_extract_session_token')) {
    function krepling_subscriptions_extract_session_token($response)
    {
        return trim((string) krepling_subscriptions_extract_response_field(
            $response,
            ['token', 'Token', 'userToken', 'UserToken'],
            ''
        ));
    }
}

if (!function_exists('krepling_subscriptions_is_duplicate_email_response')) {
    function krepling_subscriptions_is_duplicate_email_response($response)
    {
        $status = krepling_subscriptions_extract_response_status($response);
        $message = strtolower(krepling_subscriptions_extract_response_message($response, ''));

        if ($status !== 3) {
            return false;
        }

        return strpos($message, 'email address is already in use') !== false;
    }
}

if (!function_exists('krepling_subscriptions_build_existing_email_auth_context')) {
    function krepling_subscriptions_build_existing_email_auth_context($loginEmail, $token)
    {
        $loginEmail = sanitize_email((string) $loginEmail);
        $token = trim((string) $token);

        if (!is_email($loginEmail) || $token === '') {
            return null;
        }

        $auth = [
            'token' => $token,
            'login_email' => $loginEmail,
            'user_detail' => null,
            'user_id' => 0,
        ];

        $userDetail = krepling_subscriptions_refresh_user_detail($auth);
        if (
            !is_object($userDetail) ||
            !isset($userDetail->userVM) ||
            !is_object($userDetail->userVM) ||
            empty($userDetail->userVM->userId)
        ) {
            return null;
        }

        $auth['user_detail'] = $userDetail;
        $auth['user_id'] = absint($userDetail->userVM->userId);

        return $auth;
    }
}

if (!function_exists('krepling_subscriptions_extract_transaction_id')) {
    function krepling_subscriptions_extract_transaction_id($response)
    {
        return sanitize_text_field((string) krepling_subscriptions_extract_response_field(
            $response,
            ['transactionId', 'TransactionId'],
            ''
        ));
    }
}
