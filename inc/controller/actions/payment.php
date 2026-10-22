<?php
defined('ABSPATH') || exit;

if (!function_exists('krepling_local_currency_option')) {
    function krepling_local_currency_option($currencyCode)
    {
        $currencyCode = strtoupper(sanitize_text_field((string) $currencyCode));

        if ($currencyCode === '') {
            return null;
        }

        $symbol = sanitize_text_field((string) get_woocommerce_currency_symbol($currencyCode));

        if ($symbol === '') {
            return null;
        }

        return [
            'currencyName' => $currencyCode,
            'symbol' => $symbol,
        ];
    }
}

if (!function_exists('krepling_local_currency_catalog')) {
    function krepling_local_currency_catalog($defaultCurrencyCode = '')
    {
        $defaultCurrencyCode = strtoupper(sanitize_text_field((string) $defaultCurrencyCode));

        if ($defaultCurrencyCode === '') {
            $defaultCurrencyCode = strtoupper((string) get_woocommerce_currency());
        }

        $firstGroup = [];
        $secondGroup = [];
        $currencies = function_exists('get_woocommerce_currencies')
            ? (array) get_woocommerce_currencies()
            : [];

        $defaultOption = krepling_local_currency_option($defaultCurrencyCode);
        if (is_array($defaultOption)) {
            $firstGroup[] = $defaultOption;
        }

        $sortedCurrencies = [];
        foreach ($currencies as $currencyCode => $currencyTitle) {
            $currencyCode = strtoupper(sanitize_text_field((string) $currencyCode));

            if ($currencyCode === '' || $currencyCode === $defaultCurrencyCode) {
                continue;
            }

            $currencyOption = krepling_local_currency_option($currencyCode);
            if (!is_array($currencyOption)) {
                continue;
            }

            $sortedCurrencies[] = [
                'code' => $currencyCode,
                'title' => sanitize_text_field((string) $currencyTitle),
                'option' => $currencyOption,
            ];
        }

        usort($sortedCurrencies, static function ($left, $right) {
            return strcasecmp((string) ($left['title'] ?? ''), (string) ($right['title'] ?? ''));
        });

        foreach ($sortedCurrencies as $currencyEntry) {
            $secondGroup[] = $currencyEntry['option'];
        }

        return [
            'first' => $firstGroup,
            'second' => $secondGroup,
        ];
    }
}

if (!function_exists('krepling_checkout_source_currency_code')) {
    function krepling_checkout_source_currency_code()
    {
        $payOrder = function_exists('krepling_subscriptions_get_current_pay_order')
            ? krepling_subscriptions_get_current_pay_order()
            : null;

        if ($payOrder instanceof WC_Order) {
            $orderCurrency = strtoupper(sanitize_text_field((string) $payOrder->get_currency()));
            if ($orderCurrency !== '') {
                return $orderCurrency;
            }
        }

        return strtoupper((string) get_woocommerce_currency());
    }
}

if (!function_exists('krepling_checkout_source_currency_symbol')) {
    function krepling_checkout_source_currency_symbol($currencyCode = '')
    {
        $currencyCode = strtoupper(sanitize_text_field((string) $currencyCode));

        if ($currencyCode === '') {
            $currencyCode = krepling_checkout_source_currency_code();
        }

        return sanitize_text_field((string) get_woocommerce_currency_symbol($currencyCode));
    }
}

if (!function_exists('krepling_store_gift_choice_from_request')) {
    /**
     * Checkout Builder "gift" nudge: keep the shopper's choice on the order (meta + a
     * note the merchant sees). Idempotent, so a retried payment doesn't add a second note.
     */
    function krepling_store_gift_choice_from_request($order)
    {
        if (!($order instanceof WC_Order) || !function_exists('krepling_request_bool') || !krepling_request_bool('kp_order_is_gift')) {
            return;
        }
        if ($order->get_meta('_krepling_is_gift') === 'yes') {
            return;
        }

        $order->update_meta_data('_krepling_is_gift', 'yes');
        $order->save();
        $order->add_order_note(__('The customer marked this order as a gift.', 'krepling-pay-for-woocommerce'));
    }
}

if (!function_exists('krepling_subscription_cart_needs_woocommerce_checkout')) {
    /**
     * A WooCommerce Subscriptions cart must be placed through the WooCommerce checkout
     * form; Krepling's self-contained payment would charge the card and create a plain
     * order with no subscription (MP-P-08). Paying an existing order (order-pay) is fine.
     */
    function krepling_subscription_cart_needs_woocommerce_checkout()
    {
        if (function_exists('krepling_request_int') && krepling_request_int('order_id') > 0) {
            return false;
        }

        return function_exists('krepling_subscriptions_is_active') && krepling_subscriptions_is_active()
            && function_exists('krepling_subscriptions_cart_contains_subscription') && krepling_subscriptions_cart_contains_subscription();
    }
}

function krepling_dispatch_payment_action($requestAction)
{
    $actionResponse = null;

    if (in_array($requestAction, ['pay', 'legacyTokenizedPayment'], true) && krepling_subscription_cart_needs_woocommerce_checkout()) {
        return krepling_json_response([
            'status' => 409,
            'message' => __('Your cart has a subscription. Please complete it on the checkout page.', 'krepling-pay-for-woocommerce'),
            'card_details_status' => 1,
            'thankyou_url' => null,
            'redirect_url' => function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : '',
        ]);
    }
    $wcCart = function_exists('krepling_controller_cart_metric')
        ? krepling_controller_cart_metric('wc_cart', null)
        : null;
    $contextCartTotals = [
        'total' => function_exists('krepling_controller_cart_metric')
            ? (string) krepling_controller_cart_metric('total', '0.00')
            : '0.00',
        'shipping' => function_exists('krepling_controller_cart_metric')
            ? (string) krepling_controller_cart_metric('shipping', '0.00')
            : '0.00',
        'subtotal' => function_exists('krepling_controller_cart_metric')
            ? (string) krepling_controller_cart_metric('subtotal', '0.00')
            : '0.00',
        'tax' => function_exists('krepling_controller_cart_metric')
            ? (string) krepling_controller_cart_metric('tax', '0.00')
            : '0.00',
        'discount' => function_exists('krepling_controller_cart_metric')
            ? (string) krepling_controller_cart_metric('discount', '0.00')
            : '0.00',
    ];
    $liveCartTotals = function_exists('krepling_current_cart_amounts')
        ? krepling_current_cart_amounts()
        : [
            'total' => '0.00',
            'shipping' => '0.00',
            'subtotal' => '0.00',
            'tax' => '0.00',
            'discount' => '0.00',
        ];
    $krepling_total = isset($contextCartTotals['total']) && $contextCartTotals['total'] !== '' && $contextCartTotals['total'] !== null
        ? $contextCartTotals['total']
        : (string) ($liveCartTotals['total'] ?? '0.00');
    $krepling_shipping = isset($contextCartTotals['shipping']) && $contextCartTotals['shipping'] !== '' && $contextCartTotals['shipping'] !== null
        ? $contextCartTotals['shipping']
        : (string) ($liveCartTotals['shipping'] ?? '0.00');
    $krepling_subtotal = isset($contextCartTotals['subtotal']) && $contextCartTotals['subtotal'] !== '' && $contextCartTotals['subtotal'] !== null
        ? $contextCartTotals['subtotal']
        : (string) ($liveCartTotals['subtotal'] ?? '0.00');
    $krepling_tax = isset($contextCartTotals['tax']) && $contextCartTotals['tax'] !== '' && $contextCartTotals['tax'] !== null
        ? $contextCartTotals['tax']
        : (string) ($liveCartTotals['tax'] ?? '0.00');
    $krepling_discount = isset($contextCartTotals['discount']) && $contextCartTotals['discount'] !== '' && $contextCartTotals['discount'] !== null
        ? $contextCartTotals['discount']
        : (string) ($liveCartTotals['discount'] ?? '0.00');
    $krepling_cart_data = function_exists('krepling_controller_cart_data')
        ? krepling_controller_cart_data()
        : [];

    if (
        empty($krepling_cart_data) &&
        $wcCart &&
        is_object($wcCart) &&
        method_exists($wcCart, 'get_cart')
    ) {
        $krepling_cart_data = $wcCart->get_cart();
    }

    switch ($requestAction) {

    case 'addPaymentCard':
        $auth = krepling_require_checkout_authentication();

        if (function_exists('krepling_subscriptions_refresh_user_detail')) {
            $latestUserDetail = krepling_subscriptions_refresh_user_detail($auth);
            if (is_object($latestUserDetail) && isset($latestUserDetail->userVM) && is_object($latestUserDetail->userVM)) {
                $auth['user_detail'] = $latestUserDetail;
                $auth['user_id'] = absint($latestUserDetail->userVM->userId ?? $auth['user_id']);
            }
        }

        $validatedCard = krepling_validate_card_payload(
            krepling_request_string('addCardNumber'),
            krepling_request_string('addCardExpiry'),
            krepling_request_string('addCardCvv'),
            krepling_request_string('cardFirstName'),
            krepling_request_string('paymentCardType')
        );

        $existingPaymentMethod = function_exists('krepling_subscriptions_find_matching_payment_method')
            ? krepling_subscriptions_find_matching_payment_method($auth['user_detail'], $validatedCard)
            : null;

        if (is_object($existingPaymentMethod)) {
            if (function_exists('krepling_saved_cards_debug_log')) {
                // TODO: remove saved-card duplicate debug logging after add-card dedupe is verified in production.
                krepling_saved_cards_debug_log('add_payment_card.duplicate_detected', [
                    'user_id' => $auth['user_id'],
                    'payment_method' => function_exists('krepling_saved_payment_method_summary')
                        ? krepling_saved_payment_method_summary($existingPaymentMethod)
                        : ['card_id' => sanitize_text_field((string) ($existingPaymentMethod->cardId ?? ''))],
                ]);
            }

            $actionResponse = krepling_json_response([
                'status' => 1,
                'message' => 'This card is already saved to your Krepling account.',
            ]);
            break;
        }

        $cardSnapshot = function_exists('krepling_subscriptions_card_snapshot_from_validated_card')
            ? krepling_subscriptions_card_snapshot_from_validated_card($validatedCard)
            : [
                'brand' => sanitize_key((string) ($validatedCard['card_type'] ?? '')),
                'card_type' => sanitize_key((string) ($validatedCard['card_type'] ?? '')),
                'last4' => substr(preg_replace('/\D+/', '', (string) ($validatedCard['number'] ?? '')), -4),
                'expiryMonth' => substr(preg_replace('/\D+/', '', (string) ($validatedCard['expiry'] ?? '')), 0, 2),
                'expiryYear' => strlen(preg_replace('/\D+/', '', (string) ($validatedCard['expiry'] ?? ''))) >= 4
                    ? '20' . substr(preg_replace('/\D+/', '', (string) ($validatedCard['expiry'] ?? '')), -2)
                    : '',
                'cardholderName' => sanitize_text_field((string) ($validatedCard['card_holder_name'] ?? '')),
                'maskedCard' => '',
            ];
        $extractServiceDetailMessage = static function (array $serviceBody, $fallback = 'Request failed.') {
            $serviceDetail = $serviceBody['detail'] ?? null;

            if (!empty($serviceBody['message']) && is_string($serviceBody['message'])) {
                return trim((string) $serviceBody['message']);
            }

            if (is_string($serviceDetail) && trim($serviceDetail) !== '') {
                return trim($serviceDetail);
            }

            if (is_array($serviceDetail) && !empty($serviceDetail)) {
                $detailMessages = [];

                foreach ($serviceDetail as $detailEntry) {
                    if (is_string($detailEntry) && trim($detailEntry) !== '') {
                        $detailMessages[] = trim($detailEntry);
                        continue;
                    }

                    if (!is_array($detailEntry)) {
                        continue;
                    }

                    $entryParts = [];

                    if (!empty($detailEntry['loc']) && is_array($detailEntry['loc'])) {
                        $entryParts[] = implode('.', array_map('strval', $detailEntry['loc']));
                    }

                    if (!empty($detailEntry['msg']) && is_string($detailEntry['msg'])) {
                        $entryParts[] = trim($detailEntry['msg']);
                    } elseif (!empty($detailEntry['message']) && is_string($detailEntry['message'])) {
                        $entryParts[] = trim($detailEntry['message']);
                    }

                    if (!empty($entryParts)) {
                        $detailMessages[] = implode(': ', $entryParts);
                    }
                }

                if (!empty($detailMessages)) {
                    return implode(' | ', array_unique($detailMessages));
                }
            }

            return (string) $fallback;
        };
        $normalizeCountryCode = static function ($countryValue) {
            $countryValue = trim((string) $countryValue);

            if ($countryValue === '') {
                return '';
            }

            if (strlen($countryValue) === 2) {
                return strtoupper($countryValue);
            }

            $normalizedCountryValue = preg_replace('/[^a-z]/', '', strtolower($countryValue));
            $countryAliases = [
                'unitedkingdom' => 'GB',
                'unitedkingdomuk' => 'GB',
                'greatbritain' => 'GB',
                'britain' => 'GB',
                'uk' => 'GB',
                'england' => 'GB',
                'unitedstates' => 'US',
                'unitedstatesofamerica' => 'US',
                'usa' => 'US',
                'canada' => 'CA',
            ];

            if ($normalizedCountryValue !== '' && isset($countryAliases[$normalizedCountryValue])) {
                return $countryAliases[$normalizedCountryValue];
            }

            if (function_exists('WC')) {
                $wc = WC();
                if ($wc && isset($wc->countries) && is_object($wc->countries) && method_exists($wc->countries, 'get_countries')) {
                    foreach ((array) $wc->countries->get_countries() as $countryCode => $countryName) {
                        $normalizedCountryName = preg_replace('/[^a-z]/', '', strtolower((string) $countryName));
                        if (
                            strcasecmp((string) $countryName, $countryValue) === 0 ||
                            ($normalizedCountryValue !== '' && $normalizedCountryName === $normalizedCountryValue) ||
                            ($normalizedCountryValue !== '' && $normalizedCountryName !== '' && (
                                strpos($normalizedCountryName, $normalizedCountryValue) === 0 ||
                                strpos($normalizedCountryValue, $normalizedCountryName) === 0
                            ))
                        ) {
                            return strtoupper((string) $countryCode);
                        }
                    }
                }
            }

            return strtoupper($countryValue);
        };
        $resolveBillingAddress = static function ($userDetail) {
            if (
                !is_object($userDetail) ||
                !isset($userDetail->userVM) ||
                !is_object($userDetail->userVM) ||
                empty($userDetail->userVM->checkoutAddress) ||
                !is_array($userDetail->userVM->checkoutAddress)
            ) {
                return null;
            }

            $selectedAddress = null;
            foreach ($userDetail->userVM->checkoutAddress as $checkoutAddress) {
                if (!is_object($checkoutAddress)) {
                    continue;
                }

                if ($selectedAddress === null) {
                    $selectedAddress = $checkoutAddress;
                }

                if (!empty($checkoutAddress->isDefault)) {
                    $selectedAddress = $checkoutAddress;
                    break;
                }
            }

            if (!$selectedAddress) {
                return null;
            }

            $billingAddress = [
                'address1' => isset($selectedAddress->billingAddress1) ? trim((string) $selectedAddress->billingAddress1) : '',
                'address2' => isset($selectedAddress->billingAddress2) ? trim((string) $selectedAddress->billingAddress2) : '',
                'city' => isset($selectedAddress->billingCity) ? trim((string) $selectedAddress->billingCity) : '',
                'state' => isset($selectedAddress->billingState) ? trim((string) $selectedAddress->billingState) : '',
                'postcode' => isset($selectedAddress->billingZip) ? trim((string) $selectedAddress->billingZip) : '',
                'country' => isset($selectedAddress->billingCountry) ? trim((string) $selectedAddress->billingCountry) : '',
            ];

            if ($billingAddress['address1'] === '' || $billingAddress['city'] === '' || $billingAddress['state'] === '' || $billingAddress['postcode'] === '' || $billingAddress['country'] === '') {
                $billingAddress = [
                    'address1' => isset($selectedAddress->streetAddress1) ? trim((string) $selectedAddress->streetAddress1) : '',
                    'address2' => isset($selectedAddress->streetAddress2) ? trim((string) $selectedAddress->streetAddress2) : '',
                    'city' => isset($selectedAddress->city) ? trim((string) $selectedAddress->city) : '',
                    'state' => isset($selectedAddress->state) ? trim((string) $selectedAddress->state) : '',
                    'postcode' => isset($selectedAddress->zipCode) ? trim((string) $selectedAddress->zipCode) : '',
                    'country' => isset($selectedAddress->country) ? trim((string) $selectedAddress->country) : '',
                ];
            }

            return $billingAddress;
        };

        if (empty($cardSnapshot['maskedCard']) && !empty($cardSnapshot['last4'])) {
            $cardSnapshot['maskedCard'] = '**** **** **** ' . sanitize_text_field((string) $cardSnapshot['last4']);
        }

        $billingAddress = $resolveBillingAddress($auth['user_detail']);
        if (!is_array($billingAddress) || empty(array_filter($billingAddress))) {
            $wcBillingAddress = function_exists('krepling_wc_customer_address_payload')
                ? krepling_wc_customer_address_payload('billing')
                : [];
            $billingAddress = [
                'address1' => sanitize_text_field((string) ($wcBillingAddress['streetAddress1'] ?? '')),
                'address2' => sanitize_text_field((string) ($wcBillingAddress['streetAddress2'] ?? '')),
                'city' => sanitize_text_field((string) ($wcBillingAddress['city'] ?? '')),
                'state' => sanitize_text_field((string) ($wcBillingAddress['state'] ?? '')),
                'postcode' => sanitize_text_field((string) ($wcBillingAddress['zipCode'] ?? '')),
                'country' => sanitize_text_field((string) ($wcBillingAddress['country'] ?? '')),
            ];
        }

        $billingCountryCode = $normalizeCountryCode($billingAddress['country'] ?? '');
        $billingStateCode = trim((string) ($billingAddress['state'] ?? ''));
        if ($billingCountryCode !== '' && function_exists('krepling_get_state_code')) {
            $billingStateCode = (string) krepling_get_state_code($billingCountryCode, $billingStateCode);
        }

        $customerFullName = trim((string) ($validatedCard['card_holder_name'] ?? ''));
        if ($customerFullName === '' && isset($auth['user_detail']->userVM->fullName)) {
            $customerFullName = trim((string) $auth['user_detail']->userVM->fullName);
        }

        $customerFirstName = isset($auth['user_detail']->userVM->firstName)
            ? trim((string) $auth['user_detail']->userVM->firstName)
            : '';
        $customerLastName = isset($auth['user_detail']->userVM->lastName)
            ? trim((string) $auth['user_detail']->userVM->lastName)
            : '';
        if ($customerFirstName === '' && $customerFullName !== '') {
            $customerNameParts = preg_split('/\s+/', $customerFullName, 2);
            $customerFirstName = trim((string) ($customerNameParts[0] ?? ''));
            $customerLastName = trim((string) ($customerNameParts[1] ?? ''));
        }

        $customerPhone = preg_replace('/\D+/', '', (string) ($auth['user_detail']->userVM->phone ?? ''));
        $countryDialDigits = preg_replace('/\D+/', '', (string) ($auth['user_detail']->userVM->countryCode ?? ''));
        if ($countryDialDigits !== '' && $customerPhone !== '' && strpos($customerPhone, $countryDialDigits) !== 0) {
            $customerPhone = $countryDialDigits . $customerPhone;
        }

        $tokenizePayload = [
            'merchantId' => (string) ($krepling_api_keys['merchant_id'] ?? ''),
            'usage' => 'off_session',
            'source' => 'woocommerce_saved_card_add',
            'woo' => [
                'siteUrl' => function_exists('home_url') ? home_url('/') : '',
            ],
            'customer' => [
                'firstName' => $customerFirstName,
                'lastName' => $customerLastName,
                'email' => isset($auth['user_detail']->userVM->email)
                    ? sanitize_email((string) $auth['user_detail']->userVM->email)
                    : sanitize_email((string) ($auth['login_email'] ?? '')),
                'phone' => $customerPhone,
                'kreplingCustomerId' => sanitize_text_field((string) ($auth['customer_id'] ?? '')),
                'billingAddress' => [
                    'line1' => (string) ($billingAddress['address1'] ?? ''),
                    'line2' => (string) ($billingAddress['address2'] ?? ''),
                    'city' => (string) ($billingAddress['city'] ?? ''),
                    'state' => $billingStateCode,
                    'postalCode' => (string) ($billingAddress['postcode'] ?? ''),
                    'country' => $billingCountryCode !== '' ? $billingCountryCode : (string) ($billingAddress['country'] ?? ''),
                ],
            ],
            'paymentMethod' => [
                'cardNumber' => (string) ($validatedCard['number'] ?? ''),
                'expiry' => (string) ($validatedCard['expiry'] ?? ''),
                'cvv' => (string) ($validatedCard['cvv'] ?? ''),
                'cardholderName' => (string) ($validatedCard['card_holder_name'] ?? ''),
                'cardType' => (string) ($validatedCard['card_type'] ?? ''),
            ],
            'transactionContext' => [
                'type' => 'payment_method_tokenize',
                'initiator' => 'customer',
                'offSession' => false,
            ],
            'idempotencyKey' => 'saved_card_add_' . wp_generate_uuid4(),
        ];

        $tokenizeResponse = function_exists('krepling_services_json_request')
            ? krepling_services_json_request(
                'POST',
                '/checkout/payment-method/tokenize',
                $tokenizePayload,
                true
            )
            : new WP_Error(
                'krepling_missing_services_client',
                'Krepling services client is not available.'
            );

        if (is_wp_error($tokenizeResponse)) {
            $actionResponse = krepling_json_response([
                'status' => 502,
                'message' => $tokenizeResponse->get_error_message(),
            ]);
            break;
        }

        $tokenizeStatusCode = (int) wp_remote_retrieve_response_code($tokenizeResponse);
        $tokenizeBodyRaw = (string) wp_remote_retrieve_body($tokenizeResponse);
        $tokenizeBody = json_decode($tokenizeBodyRaw, true);
        $tokenizeBody = is_array($tokenizeBody) ? $tokenizeBody : [];
        $tokenizedCustomerId = function_exists('krepling_subscriptions_extract_customer_id')
            ? krepling_subscriptions_extract_customer_id($tokenizeBody)
            : sanitize_text_field((string) ($tokenizeBody['customerId'] ?? ''));
        $tokenizedPaymentMethodId = function_exists('krepling_subscriptions_extract_payment_method_id')
            ? krepling_subscriptions_extract_payment_method_id($tokenizeBody)
            : sanitize_text_field((string) ($tokenizeBody['paymentMethodId'] ?? ''));

        if (
            $tokenizedCustomerId === '' &&
            $tokenizedPaymentMethodId !== '' &&
            function_exists('krepling_subscriptions_is_kpm_token') &&
            krepling_subscriptions_is_kpm_token($tokenizedPaymentMethodId)
        ) {
            $tokenizedCustomerId = $tokenizedPaymentMethodId;
        }

        if (function_exists('krepling_debug_log')) {
            // TODO: remove temporary add-card tokenized identifier logging after the direct add-card services flow is verified.
            krepling_debug_log('add_payment_card_services_tokenize.identifiers', [
                'user_id' => (string) ($auth['user_id'] ?? ''),
                'customer_id' => $tokenizedCustomerId,
                'payment_method_id' => $tokenizedPaymentMethodId,
                'masked_card' => (string) ($cardSnapshot['maskedCard'] ?? ''),
                'card_type' => (string) ($validatedCard['card_type'] ?? ''),
                'http_status' => $tokenizeStatusCode,
            ]);
        }

        if (
            !in_array($tokenizeStatusCode, [200, 201], true) ||
            $tokenizedCustomerId === '' ||
            $tokenizedPaymentMethodId === ''
        ) {
            $actionResponse = krepling_json_response([
                'status' => $tokenizeStatusCode > 0 ? $tokenizeStatusCode : 422,
                'message' => $extractServiceDetailMessage(
                    $tokenizeBody,
                    'Unable to securely prepare the payment card.'
                ),
            ]);
            break;
        }

        $attachUserId = !empty($auth['user_id'])
            ? (string) $auth['user_id']
            : $tokenizedPaymentMethodId;
        $attachPayload = [
            'UserToken' => (string) ($auth['token'] ?? ''),
            'CustomerId' => $tokenizedCustomerId,
            'PaymentMethodId' => $tokenizedPaymentMethodId,
            'HostedFieldsTokenized' => true,
            'UserId' => $attachUserId,
            'CardHolderFullName' => (string) ($validatedCard['card_holder_name'] ?? ''),
            'CardType' => (string) ($validatedCard['card_type'] ?? ''),
            'CardToken' => null,
            'MaskedCardNumber' => !empty($cardSnapshot['maskedCard']) ? (string) $cardSnapshot['maskedCard'] : null,
            'MerchantId' => (string) ($krepling_api_keys['merchant_id'] ?? ''),
        ];

        if (function_exists('krepling_debug_log')) {
            // TODO: remove temporary add-card attach identifier logging after the direct add-card services flow is verified.
            krepling_debug_log('add_payment_card_services_attach.identifiers', [
                'user_id' => $attachUserId,
                'customer_id' => $tokenizedCustomerId,
                'payment_method_id' => $tokenizedPaymentMethodId,
                'masked_card' => (string) ($cardSnapshot['maskedCard'] ?? ''),
                'card_type' => (string) ($validatedCard['card_type'] ?? ''),
                'endpoint' => '/checkout/payment-card/add',
            ]);
        }

        $attachResponse = function_exists('krepling_services_json_request')
            ? krepling_services_json_request(
                'POST',
                '/checkout/payment-card/add',
                $attachPayload,
                true
            )
            : new WP_Error(
                'krepling_missing_services_client',
                'Krepling services client is not available.'
            );

        if (is_wp_error($attachResponse)) {
            $actionResponse = krepling_json_response([
                'status' => 502,
                'message' => $attachResponse->get_error_message(),
            ]);
            break;
        }

        $attachStatusCode = (int) wp_remote_retrieve_response_code($attachResponse);
        $attachBodyRaw = (string) wp_remote_retrieve_body($attachResponse);
        $attachBody = json_decode($attachBodyRaw, true);
        $attachBody = is_array($attachBody) ? $attachBody : [];
        $upstream = krepling_service_extract_upstream_data($attachBody);
        $attachCardId = sanitize_text_field((string) ($upstream['cardId'] ?? ($attachBody['cardId'] ?? '')));
        $attachPaymentMethodId = sanitize_text_field((string) ($upstream['paymentMethodId'] ?? ($attachBody['paymentMethodId'] ?? '')));
        $attachSucceeded = (
            krepling_service_extract_status($upstream, $attachStatusCode) === 1 ||
            (
                in_array($attachStatusCode, [200, 201], true) &&
                ($attachCardId !== '' || $attachPaymentMethodId !== '')
            )
        );

        if ($attachSucceeded) {
            if (function_exists('krepling_wc_session_unmark_deleted_payment_method_id')) {
                krepling_wc_session_unmark_deleted_payment_method_id($attachCardId);
                krepling_wc_session_unmark_deleted_payment_method_id($attachPaymentMethodId);
            }

            if (!isset($upstream['status'])) {
                $upstream['status'] = 1;
            }

            if (empty($upstream['message'])) {
                $upstream['message'] = 'Payment card added successfully.';
            }
        } elseif (!isset($upstream['status']) && $attachStatusCode > 0) {
            $upstream['status'] = $attachStatusCode;
        }

        if (function_exists('krepling_debug_log')) {
            // TODO: remove temporary add-card attach result logging after the direct add-card services flow is verified.
            krepling_debug_log('add_payment_card_services_attach.result', [
                'user_id' => $attachUserId,
                'customer_id' => $tokenizedCustomerId,
                'payment_method_id' => $tokenizedPaymentMethodId,
                'card_id' => $attachCardId,
                'http_status' => $attachStatusCode,
                'success' => $attachSucceeded,
                'message' => krepling_service_extract_message(
                    $upstream,
                    $extractServiceDetailMessage($attachBody, 'Unable to add payment card.')
                ),
            ]);
        }

        if (
            $attachSucceeded &&
            function_exists('krepling_subscriptions_refresh_user_detail')
        ) {
            krepling_subscriptions_refresh_user_detail($auth);
        }

        $actionResponse = krepling_service_status_message_response(
            $upstream,
            $extractServiceDetailMessage($attachBody, 'Unable to add payment card.')
        );
        break;

    case 'deletCard':
        $auth = krepling_require_checkout_authentication([
            'allow_missing_user_id' => true,
            'context' => 'delete_saved_card',
        ]);
        $cardId = krepling_request_string('card_id');
        $performSavedCardDelete = static function (array $currentAuth, $targetCardId) {
            $deleteUserId = !empty($currentAuth['user_id'])
                ? $currentAuth['user_id']
                : 0;

            $serviceBody = krepling_service_private_response(
                '/checkout/payment-card/delete',
                [
                    'UserToken' => $currentAuth['token'],
                    'UserId'    => $deleteUserId,
                    'cardId'    => $targetCardId,
                ]
            );

            return krepling_service_extract_upstream_data($serviceBody);
        };

        krepling_require_payment_method_by_id(
            $auth['user_detail'],
            $cardId,
            'Invalid payment card selected.'
        );

        $upstream = $performSavedCardDelete($auth, $cardId);
        $deleteStatus = (int) krepling_service_extract_status($upstream);

        if (
            in_array($deleteStatus, [401, 440], true) &&
            function_exists('krepling_try_reauthenticate_checkout_auth')
        ) {
            $reauthAttempt = krepling_try_reauthenticate_checkout_auth($auth, 'delete_saved_card');

            if (!empty($reauthAttempt['ok']) && !empty($reauthAttempt['auth']) && is_array($reauthAttempt['auth'])) {
                $auth = array_merge($auth, $reauthAttempt['auth']);
                $upstream = $performSavedCardDelete($auth, $cardId);
                $deleteStatus = (int) krepling_service_extract_status($upstream);
            }
        }

        if (in_array($deleteStatus, [1, 200], true)) {
            if (function_exists('krepling_prune_deleted_payment_method_from_local_state')) {
                krepling_prune_deleted_payment_method_from_local_state($cardId);
            }

            if (function_exists('krepling_refresh_authenticated_user_detail_state')) {
                if (function_exists('krepling_wc_session_user_detail')) {
                    $auth['user_detail'] = krepling_wc_session_user_detail();
                }

                krepling_refresh_authenticated_user_detail_state($auth);
            }
        }

        if ($deleteStatus === 404) {
            if (function_exists('krepling_prune_deleted_payment_method_from_local_state')) {
                krepling_prune_deleted_payment_method_from_local_state($cardId);
            }

            $actionResponse = krepling_json_response([
                'status' => 1,
                'message' => 'Payment method was already removed.',
            ]);
            break;
        }

        $actionResponse = krepling_service_status_message_response(
            $upstream,
            'Unable to delete payment card.'
        );
        break;

    
    // getCurrency

    case 'typeCurrencyValue':
        $currencyName = krepling_checkout_source_currency_code();
        $currencySymbol = krepling_checkout_source_currency_symbol($currencyName);
        if (function_exists('krepling_wc_session_set_base_currency_context')) {
            krepling_wc_session_set_base_currency_context($currencyName, $currencySymbol);
        }
        krepling_wc_session_forget('cart_amount');
        krepling_wc_session_forget('product_details');

        $totalCurrency = krepling_local_currency_catalog($currencyName);
        krepling_wc_session_set('listCurrency', $totalCurrency);
        $actionResponse = krepling_json_response($totalCurrency);
        break;

    // get Country List

    case 'changeCurrency':
        $convertedPrices = [];
        $productPrices = [];
        $newProductPrices = [];
        $currentDisplayCurrency = strtoupper((string) (krepling_wc_session_get('defaultCurrencyName') ?: get_woocommerce_currency()));
        $baseCurrency = krepling_checkout_source_currency_code();
        $baseCurrencySymbol = krepling_checkout_source_currency_symbol($baseCurrency);

        if (function_exists('krepling_wc_session_set_base_currency_context')) {
            krepling_wc_session_set_base_currency_context($baseCurrency, $baseCurrencySymbol);
        }
        $exchangeProvider = function_exists('krepling_exchange_rate_api_enabled') && krepling_exchange_rate_api_enabled()
            ? 'exchange_rate_api'
            : 'krepling_services';
        $resultAmount = [
            'subtotal' => $krepling_subtotal,
            'shipping' => $krepling_shipping,
            'tax' => $krepling_tax,
            'total' => $krepling_total,
            'discount' => $krepling_discount,
        ];
        $productDetails = [];
        $cartItems = is_array($krepling_cart_data) ? $krepling_cart_data : [];

        foreach ($cartItems as $cart_item) {
            $productPrice = null;

            if (isset($cart_item['data']) && is_object($cart_item['data']) && method_exists($cart_item['data'], 'get_price')) {
                $productPrice = $cart_item['data']->get_price();
            } elseif (!empty($cart_item['product_id'])) {
                $product = wc_get_product($cart_item['product_id']);
                if ($product && method_exists($product, 'get_price')) {
                    $productPrice = $product->get_price();
                }
            }

            $productPrices[] = $productPrice !== null ? (float) $productPrice : 0.0;
        }

        $convertedPrices = [
        'subtotal'       => $krepling_subtotal,
        'shipping'       => $krepling_shipping,
        'tax'            => $krepling_tax,
        'total'          => $krepling_total,
        'discount'       => $krepling_discount,
        'product_prices' => $productPrices,
        ];

        $selectedCurrency = strtoupper(krepling_request_string('newCurrency'));
        $selectedSymbol = krepling_request_string('symbol');
        if ($selectedCurrency === '' || $selectedSymbol === '') {
            krepling_validation_error('Select a valid currency.');
        }

        if ($selectedCurrency === $baseCurrency) {
            $product_count = 0;
            foreach ($cartItems as $cart_item) {
                $product_id = isset($cart_item['product_id']) ? absint($cart_item['product_id']) : 0;
                $product = $product_id > 0 ? wc_get_product($product_id) : null;
                $productData = [
                    'product_name' => isset($cart_item['data']) && is_object($cart_item['data']) && method_exists($cart_item['data'], 'get_name')
                        ? $cart_item['data']->get_name()
                        : '',
                    'product_image' => $product && method_exists($product, 'get_image') ? $product->get_image() : '',
                    'product_price' => isset($productPrices[$product_count]) ? number_format((float) $productPrices[$product_count], 2, '.', '') : '0.00',
                    'product_qty' => isset($cart_item['quantity']) ? $cart_item['quantity'] : 0,
                ];
                $productDetails[] = $productData;
                $product_count++;
            }

            $actionResponse = krepling_json_response([
                'status' => 'success',
                'convertedAmount' => $resultAmount,
                'symbol' => $selectedSymbol,
                'product_convertedPrices' => $productDetails,
            ]);
            break;
        }

        if (function_exists('krepling_debug_log')) {
            // TODO: remove temporary currency-change debug logging after exchange migration is verified.
            krepling_debug_log('change_currency.request', [
                'exchange_provider' => $exchangeProvider,
                'base_currency' => $baseCurrency,
                'display_currency_before' => $currentDisplayCurrency,
                'selected_currency' => $selectedCurrency,
                'selected_symbol' => $selectedSymbol,
                'cart_items_count' => count($cartItems),
                'base_amounts' => $convertedPrices,
            ]);
        }

        if ($exchangeProvider === 'exchange_rate_api') {
            $response = krepling_exchange_rate_api_latest($baseCurrency);
        } else {
            $response = krepling_services_json_request(
                'GET',
                '/exchange/latest',
                array(
                    'base' => $baseCurrency,
                ),
                true
            );
        }

        if (is_wp_error($response)) {
            if (function_exists('krepling_debug_log')) {
                krepling_debug_log('change_currency.result', [
                    'status' => 'error',
                    'exchange_provider' => $exchangeProvider,
                    'reason' => 'exchange_wp_error',
                    'message' => $response->get_error_message(),
                ]);
            }
            $actionResponse = krepling_json_response([
                'status' => 'error',
                'message' => 'Currency conversion is temporarily unavailable.',
            ]);
            break;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $response_json = wp_remote_retrieve_body($response);

        if (function_exists('krepling_debug_log')) {
            // TODO: remove temporary currency-change exchange-response logging after exchange migration is verified.
            krepling_debug_log('change_currency.exchange_response', [
                'exchange_provider' => $exchangeProvider,
                'status_code' => $status_code,
                'body' => $response_json,
            ]);
        }

        if ($status_code >= 400 || $response_json === '') {
            if (function_exists('krepling_debug_log')) {
                krepling_debug_log('change_currency.result', [
                    'status' => 'error',
                    'exchange_provider' => $exchangeProvider,
                    'reason' => 'exchange_http_error',
                    'status_code' => $status_code,
                    'body' => $response_json,
                ]);
            }
            $actionResponse = krepling_json_response([
                'status' => 'error',
                'message' => 'Currency conversion is temporarily unavailable.',
            ]);
            break;
        }

        $decodedResponse = json_decode($response_json, true);

        if (!is_array($decodedResponse) || json_last_error() !== JSON_ERROR_NONE) {
            if (function_exists('krepling_debug_log')) {
                krepling_debug_log('change_currency.result', [
                    'status' => 'error',
                    'exchange_provider' => $exchangeProvider,
                    'reason' => 'exchange_invalid_json',
                    'status_code' => $status_code,
                    'body' => $response_json,
                    'json_error' => json_last_error_msg(),
                ]);
            }
            $actionResponse = krepling_json_response([
                'status' => 'error',
                'message' => 'Currency conversion is temporarily unavailable.',
            ]);
            break;
        }

        $rates = [];
        if (isset($decodedResponse['conversion_rates']) && is_array($decodedResponse['conversion_rates'])) {
            $rates = $decodedResponse['conversion_rates'];
        } elseif (isset($decodedResponse['rates']) && is_array($decodedResponse['rates'])) {
            $rates = $decodedResponse['rates'];
        } elseif (isset($decodedResponse['result']) && $decodedResponse['result'] === 'error') {
            if (function_exists('krepling_debug_log')) {
                krepling_debug_log('change_currency.result', [
                    'status' => 'error',
                    'exchange_provider' => $exchangeProvider,
                    'reason' => 'exchange_provider_error',
                    'detail' => $decodedResponse,
                ]);
            }
            $actionResponse = krepling_json_response([
                'status' => 'error',
                'message' => 'Currency conversion is temporarily unavailable.',
            ]);
            break;
        } elseif (isset($decodedResponse['detail']['result']) && $decodedResponse['detail']['result'] === 'error') {
            if (function_exists('krepling_debug_log')) {
                krepling_debug_log('change_currency.result', [
                    'status' => 'error',
                    'exchange_provider' => $exchangeProvider,
                    'reason' => 'exchange_upstream_error',
                    'detail' => $decodedResponse['detail'],
                ]);
            }
            $actionResponse = krepling_json_response([
                'status' => 'error',
                'message' => 'Currency conversion is temporarily unavailable.',
            ]);
            break;
        } else {
            $rates = $decodedResponse;
        }

        $conversionRate = isset($rates[$selectedCurrency]) ? (float) $rates[$selectedCurrency] : 0.0;

        if (function_exists('krepling_debug_log')) {
            // TODO: remove temporary currency-change normalized-rates logging after exchange migration is verified.
            krepling_debug_log('change_currency.normalized_rates', [
                'exchange_provider' => $exchangeProvider,
                'selected_currency' => $selectedCurrency,
                'base_currency' => $baseCurrency,
                'has_conversion_rates_wrapper' => isset($decodedResponse['conversion_rates']) && is_array($decodedResponse['conversion_rates']),
                'has_rates_wrapper' => isset($decodedResponse['rates']) && is_array($decodedResponse['rates']),
                'rates_count' => is_array($rates) ? count($rates) : 0,
                'conversion_rate' => $conversionRate,
                'response_keys' => array_keys($decodedResponse),
            ]);
        }

        if ($conversionRate <= 0) {
            if (function_exists('krepling_debug_log')) {
                krepling_debug_log('change_currency.result', [
                    'status' => 'error',
                    'exchange_provider' => $exchangeProvider,
                    'reason' => 'missing_conversion_rate',
                    'base_currency' => $baseCurrency,
                    'selected_currency' => $selectedCurrency,
                    'rates_count' => is_array($rates) ? count($rates) : 0,
                ]);
            }
            $actionResponse = krepling_json_response([
                'status' => 'error',
                'message' => 'Currency conversion is temporarily unavailable.',
            ]);
            break;
        }

        foreach ($convertedPrices as $keys => $priceValue) {
            if ($keys === 'product_prices') {
                foreach ((array) $priceValue as $value) {
                    $newProductPrices[] = number_format((float) round(((float) $value * $conversionRate), 2), 2, '.', '');
                }
                continue;
            }

            if ($priceValue === '' || $priceValue === null) {
                continue;
            }

            $resultAmount[$keys] = number_format((float) round(((float) $priceValue * $conversionRate), 2), 2, '.', '');
        }

        $convertedAmount = $newProductPrices;
        $product_count = 0;
        foreach ($cartItems as $cart_item) {
            $product_id = isset($cart_item['product_id']) ? absint($cart_item['product_id']) : 0;
            $product = $product_id > 0 ? wc_get_product($product_id) : null;
            $productData = [
                'product_name' => isset($cart_item['data']) && is_object($cart_item['data']) && method_exists($cart_item['data'], 'get_name')
                    ? $cart_item['data']->get_name()
                    : '',
                'product_image' => $product && method_exists($product, 'get_image') ? $product->get_image() : '',
                'product_price' => isset($convertedAmount[$product_count]) ? $convertedAmount[$product_count] : '0.00',
                'product_qty' => isset($cart_item['quantity']) ? $cart_item['quantity'] : 0
            ];
            $productDetails[] = $productData;
            $product_count++;
        }

        if (function_exists('krepling_debug_log')) {
            // TODO: remove temporary currency-change result logging after exchange migration is verified.
            krepling_debug_log('change_currency.result', [
                'exchange_provider' => $exchangeProvider,
                'base_currency' => $baseCurrency,
                'selected_currency' => $selectedCurrency,
                'selected_symbol' => $selectedSymbol,
                'converted_amount' => $resultAmount,
                'product_count' => count($productDetails),
            ]);
        }

        $result = [
        'status'          => 'success',
        'convertedAmount' => $resultAmount,
        'symbol'          => $selectedSymbol,
        'product_convertedPrices' => $productDetails
        ];
        $actionResponse = krepling_json_response($result);
        break;
    // change user account password
    case 'manageEnableFastKrepling':
        // Intentionally stays in the plugin.
        // This is a local convenience-cookie preference, not an upstream Krepling API action.
        $enableFastCheckout = krepling_request_bool('kreplingFast');

        if ($enableFastCheckout) {
            $auth = krepling_require_checkout_authentication();
            krepling_set_cookie('krepling_user_email', $auth['login_email'], time() + (86400 * 14));
            krepling_clear_legacy_password_cookie();

            $actionResponse = krepling_json_response(array(
                'status'  => 1,
                'message' => 'Email saved for convenience. For security, password is no longer stored in the browser.',
            ));
        } else {
            krepling_clear_cookie('krepling_user_email');
            krepling_clear_legacy_password_cookie();

            $actionResponse = krepling_json_response(array(
                'status'  => 0,
                'message' => "Automatic login disabled. You'll need to sign in again on future checkouts",
            ));
        }
        break;

    // Payment Complete

    case 'pay':
        if (function_exists('krepling_debug_log')) {
            // TODO: remove temporary legacy pay entry logging after saved-card session expiry is resolved.
            krepling_debug_log('legacy_pay_request_entry', [
                'payment_source' => krepling_request_string('payment_source'),
                'card_id' => krepling_request_string('cardIdNum'),
                'address_id' => krepling_request_int('addressId'),
                'order_id' => krepling_request_int('order_id'),
            ]);
        }

        $auth = krepling_require_checkout_authentication([
            'allow_missing_user_id' => true,
            'context' => 'legacy_pay',
        ]);

        if (function_exists('krepling_subscriptions_refresh_user_detail')) {
            $latestUserDetail = krepling_subscriptions_refresh_user_detail($auth);

            if (
                is_object($latestUserDetail) &&
                isset($latestUserDetail->userVM) &&
                is_object($latestUserDetail->userVM) &&
                !empty($latestUserDetail->userVM->userId)
            ) {
                $auth['user_detail'] = $latestUserDetail;
                $auth['user_id'] = absint($latestUserDetail->userVM->userId ?? $auth['user_id']);
            }
        }

        // Read the Krepling subscription selection up front so BOTH the saved-card block
        // and the new-card block below can route subscribe-mode to the recurring create.
        $kreplingSubscriptionSelection = function_exists('krepling_read_subscription_selection')
            ? krepling_read_subscription_selection()
            : ['mode' => 'one_time', 'plan_id' => ''];
        $isKreplingSubscription = is_array($kreplingSubscriptionSelection)
            && (($kreplingSubscriptionSelection['mode'] ?? 'one_time') === 'subscribe')
            && (($kreplingSubscriptionSelection['plan_id'] ?? '') !== '')
            && function_exists('krepling_legacy_checkout_subscription_payment');

        // When a saved delivery address is chosen the street fields aren't posted (only
        // addressId), so the request/customer pre-check would falsely 422. The address is
        // resolved + validated from addressId immediately below, so skip the pre-check then.
        if (krepling_request_int('addressId') <= 0) {
            krepling_validate_wc_checkout_required_order_fields([], ['require_phone' => false]);
        }
        $selectedAddress = krepling_require_checkout_address_by_id(
            $auth['user_detail'],
            krepling_request_int('addressId'),
            'Select the delivery address to make payment'
        );

        $deliveryAddress = [
            'address1' => isset($selectedAddress->streetAddress1) ? trim((string) $selectedAddress->streetAddress1) : '',
            'address2' => isset($selectedAddress->streetAddress2) ? trim((string) $selectedAddress->streetAddress2) : '',
            'zipCode' => isset($selectedAddress->zipCode) ? trim((string) $selectedAddress->zipCode) : '',
            'state' => isset($selectedAddress->state) ? trim((string) $selectedAddress->state) : '',
            'city' => isset($selectedAddress->city) ? trim((string) $selectedAddress->city) : '',
            'country' => isset($selectedAddress->country) ? trim((string) $selectedAddress->country) : '',
        ];

        $billingAddress = [
            'address1' => isset($selectedAddress->billingAddress1) ? trim((string) $selectedAddress->billingAddress1) : '',
            'address2' => isset($selectedAddress->billingAddress2) ? trim((string) $selectedAddress->billingAddress2) : '',
            'zipCode' => isset($selectedAddress->billingZip) ? trim((string) $selectedAddress->billingZip) : '',
            'state' => isset($selectedAddress->billingState) ? trim((string) $selectedAddress->billingState) : '',
            'city' => isset($selectedAddress->billingCity) ? trim((string) $selectedAddress->billingCity) : '',
            'country' => isset($selectedAddress->billingCountry) ? trim((string) $selectedAddress->billingCountry) : '',
        ];

        if ($billingAddress['address1'] === '' || $billingAddress['city'] === '' || $billingAddress['country'] === '' || $billingAddress['zipCode'] === '' || $billingAddress['state'] === '') {
            $billingAddress = $deliveryAddress;
        }

        $orderData = ['thankyou_url' => null, 'orderId' => null];
        $placeOrderData = [
            'deliveryAddress'    => $deliveryAddress['address1'],
            'deliveryAddress1'   => $deliveryAddress['address2'],
            'deliveryZipCode'    => $deliveryAddress['zipCode'],
            'deliveryState'      => $deliveryAddress['state'],
            'deliveryCity'       => $deliveryAddress['city'],
            'deliveryCountry'    => $deliveryAddress['country'],
            'billingAddress'     => $billingAddress['address1'],
            'billingAddress1'    => $billingAddress['address2'],
            'billingZipCode'     => $billingAddress['zipCode'],
            'billingState'       => $billingAddress['state'],
            'billingCity'        => $billingAddress['city'],
            'billingCountry'     => $billingAddress['country'],
            'email'              => isset($auth['user_detail']->userVM->email) ? (string) $auth['user_detail']->userVM->email : '',
            'phone_number'       => isset($auth['user_detail']->userVM->phone) ? (string) $auth['user_detail']->userVM->phone : '',
            'country_code'       => isset($auth['user_detail']->userVM->countryCode) ? (string) $auth['user_detail']->userVM->countryCode : '',
            'full_name'          => isset($auth['user_detail']->userVM->fullName) ? (string) $auth['user_detail']->userVM->fullName : '',
            'currency'           => function_exists('krepling_current_charge_currency')
                ? krepling_current_charge_currency()
                : strtoupper((string) get_woocommerce_currency()),
        ];

        $orderData = krepling_Get_Or_Create_Pending_Order($placeOrderData);

        $chargeOrder = wc_get_order(isset($orderData['orderId']) ? absint($orderData['orderId']) : 0);
        krepling_store_gift_choice_from_request($chargeOrder);

        // Call Payment API
        $cartTotals = function_exists('krepling_current_charge_amounts')
            ? krepling_current_charge_amounts($chargeOrder)
            : krepling_current_cart_amounts();
        $chargeCurrency = function_exists('krepling_current_charge_currency')
            ? krepling_current_charge_currency($chargeOrder)
            : strtoupper((string) get_woocommerce_currency());
        $totals = $cartTotals['total'];
        $savedCardId = krepling_request_string('cardIdNum');
        $cardCvv = krepling_request_digits('txtCVVNumberId');

        $cardNumberForPayment = '';
        $cardExpiryForPayment = '';
        $cardTypeForPayment = null;
        $cardHolderFullName = krepling_request_string('cardName');
        $selectedPaymentMethod = null;

        if ($savedCardId !== '') {
            $selectedPaymentMethod = krepling_require_payment_method_by_id(
                $auth['user_detail'],
                $savedCardId,
                'Invalid payment card selected.'
            );

            if ($cardHolderFullName === '') {
                $cardHolderFullName = trim(
                    ((isset($selectedPaymentMethod->cardHolderFirstName) ? (string) $selectedPaymentMethod->cardHolderFirstName : '') . ' ' .
                    (isset($selectedPaymentMethod->cardHolderLastName) ? (string) $selectedPaymentMethod->cardHolderLastName : ''))
                );
            }

            if ($cardHolderFullName === '' && isset($auth['user_detail']->userVM->fullName)) {
                $cardHolderFullName = trim((string) $auth['user_detail']->userVM->fullName);
            }

            $cardExpiryForPayment = isset($selectedPaymentMethod->expiryDate)
                ? trim((string) $selectedPaymentMethod->expiryDate)
                : krepling_request_string('cardExpDate');
            $cardTypeForPayment = isset($selectedPaymentMethod->cardType)
                ? sanitize_key((string) $selectedPaymentMethod->cardType)
                : sanitize_key(krepling_request_string('paymentCardType'));
        } else {
            $validatedPaymentCard = krepling_validate_card_payload(
                krepling_request_string('customerCardNum'),
                krepling_request_string('cardExpDate'),
                $cardCvv,
                $cardHolderFullName,
                krepling_request_string('paymentCardType')
            );

            $cardNumberForPayment = $validatedPaymentCard['number'];
            $cardExpiryForPayment = $validatedPaymentCard['expiry'];
            $cardTypeForPayment = $validatedPaymentCard['card_type'];
            $cardHolderFullName = $validatedPaymentCard['card_holder_name'];
        }

        if ($savedCardId !== '') {
            $savedMethodMeta = [];
            $savedMethodPaymentMethodId = '';
            $savedMethodCustomerId = '';
            $otpTokenInfo = function_exists('krepling_wc_session_otp_token')
                ? krepling_wc_session_otp_token()
                : '';
            $tokenInfo = trim((string) ($auth['token'] ?? krepling_wc_session_get('token_info', '')));
            $sessionTokenSource = 'none';

            if ($otpTokenInfo !== '') {
                $sessionTokenSource = 'otp_data_token';
            } elseif ($tokenInfo !== '') {
                $sessionTokenSource = 'token_info';
            }
            $normalizeCountryCode = static function ($countryValue) {
                $countryValue = trim((string) $countryValue);

                if ($countryValue === '') {
                    return '';
                }

                if (strlen($countryValue) === 2) {
                    return strtoupper($countryValue);
                }

                $normalizedCountryValue = preg_replace('/[^a-z]/', '', strtolower($countryValue));
                $countryAliases = [
                    'unitedkingdom' => 'GB',
                    'unitedkingdomuk' => 'GB',
                    'greatbritain' => 'GB',
                    'britain' => 'GB',
                    'uk' => 'GB',
                    'england' => 'GB',
                    'unitedstates' => 'US',
                    'unitedstatesofamerica' => 'US',
                    'usa' => 'US',
                    'canada' => 'CA',
                ];

                if ($normalizedCountryValue !== '' && isset($countryAliases[$normalizedCountryValue])) {
                    return $countryAliases[$normalizedCountryValue];
                }

                if (function_exists('WC')) {
                    $wc = WC();
                    if ($wc && isset($wc->countries) && is_object($wc->countries) && method_exists($wc->countries, 'get_countries')) {
                        foreach ((array) $wc->countries->get_countries() as $countryCode => $countryName) {
                            $normalizedCountryName = preg_replace('/[^a-z]/', '', strtolower((string) $countryName));
                            if (
                                strcasecmp((string) $countryName, $countryValue) === 0 ||
                                ($normalizedCountryValue !== '' && $normalizedCountryName === $normalizedCountryValue) ||
                                ($normalizedCountryValue !== '' && $normalizedCountryName !== '' && (
                                    strpos($normalizedCountryName, $normalizedCountryValue) === 0 ||
                                    strpos($normalizedCountryValue, $normalizedCountryName) === 0
                                ))
                            ) {
                                return strtoupper((string) $countryCode);
                            }
                        }
                    }
                }

                return strtoupper($countryValue);
            };
            $billingCountryCode = $normalizeCountryCode($billingAddress['country']);
            $billingStateCode = trim((string) $billingAddress['state']);
            if ($billingCountryCode !== '' && function_exists('krepling_get_state_code')) {
                $billingStateCode = (string) krepling_get_state_code($billingCountryCode, $billingStateCode);
            }
            $customerPhone = preg_replace('/\D+/', '', (string) ($auth['user_detail']->userVM->phone ?? ''));
            $countryDialDigits = preg_replace('/\D+/', '', (string) ($auth['user_detail']->userVM->countryCode ?? ''));
            if ($countryDialDigits !== '' && $customerPhone !== '' && strpos($customerPhone, $countryDialDigits) !== 0) {
                $customerPhone = $countryDialDigits . $customerPhone;
            }
            $customerFullNameForPayment = isset($auth['user_detail']->userVM->fullName)
                ? trim((string) $auth['user_detail']->userVM->fullName)
                : '';
            if ($customerFullNameForPayment === '') {
                $customerFullNameForPayment = trim((string) $cardHolderFullName);
            }
            if ($customerFullNameForPayment === '') {
                $customerFullNameForPayment = trim(
                    krepling_request_string('billing_first_name') . ' ' . krepling_request_string('billing_last_name')
                );
            }

            if (function_exists('krepling_subscriptions_payment_method_to_meta')) {
                $savedMethodMeta = krepling_subscriptions_payment_method_to_meta(
                    $selectedPaymentMethod,
                    [
                        'email' => sanitize_email((string) ($auth['login_email'] ?? '')),
                        'user_id' => absint($auth['user_id'] ?? 0),
                        'payment_source' => 'saved_card',
                    ]
                );
            }

            if (is_array($savedMethodMeta) && function_exists('krepling_subscriptions_normalize_payment_identifiers')) {
                $savedMethodMeta = krepling_subscriptions_normalize_payment_identifiers($savedMethodMeta);
            }

            $savedMethodPaymentMethodId = sanitize_text_field((string) (
                $savedMethodMeta['payment_method_id'] ??
                ($selectedPaymentMethod->paymentMethodId ?? '')
            ));
            $savedMethodCustomerId = sanitize_text_field((string) (
                $selectedPaymentMethod->customerId ??
                ($savedMethodMeta['customer_id'] ?? ($auth['customer_id'] ?? ''))
            ));

            if (
                $savedMethodPaymentMethodId === '' &&
                function_exists('krepling_subscriptions_split_payment_identifier')
            ) {
                $savedMethodIdentifiers = krepling_subscriptions_split_payment_identifier(
                    sanitize_text_field((string) ($selectedPaymentMethod->cardId ?? ''))
                );
                $savedMethodPaymentMethodId = sanitize_text_field((string) ($savedMethodIdentifiers['payment_method_id'] ?? ''));
            }

            if (
                $savedMethodCustomerId === '' &&
                $savedMethodPaymentMethodId !== '' &&
                function_exists('krepling_subscriptions_is_kpm_token') &&
                krepling_subscriptions_is_kpm_token($savedMethodPaymentMethodId)
            ) {
                $savedMethodCustomerId = $savedMethodPaymentMethodId;
            }

            $paymentDebug = [
                'debug_version' => 'legacy_saved_card_services_saved_method_v2',
                'endpoint' => '/checkout/one-time-payment',
                'selected_card_id' => $savedCardId,
                'selected_card_brand' => $cardTypeForPayment ?: '',
                'selected_card_last4' => sanitize_text_field((string) ($selectedPaymentMethod->maskedCardNumber ?? '')),
                'services_saved_method_customer_id_present' => $savedMethodCustomerId !== '',
                'services_saved_method_payment_method_id_present' => $savedMethodPaymentMethodId !== '',
                'checkout_service_token_source' => 'merchant_private_token',
                'login_session_token_source' => $sessionTokenSource,
                'login_session_token_length' => $otpTokenInfo !== ''
                    ? strlen($otpTokenInfo)
                    : strlen($tokenInfo),
                'selected_address_id' => absint(isset($selectedAddress->id) ? $selectedAddress->id : 0),
                'http_status' => null,
                'upstream_success' => false,
                'upstream_message' => '',
                'upstream_keys' => [],
                'payment_status' => '',
                'provider_response_code' => '',
            ];

            $savedMethodChargeAvailable = $savedMethodCustomerId !== '' && $savedMethodPaymentMethodId !== '';
            $paymentDebug['services_saved_method_charge_available'] = $savedMethodChargeAvailable;

            if ($savedMethodChargeAvailable) {
                if ($isKreplingSubscription) {
                    // Subscribe mode + saved card: reuse the existing kpm_ token to create the
                    // Krepling subscription (the gateway charges cycle 1 against the card's
                    // stored billing). No re-tokenize, no separate one-time charge here.
                    $subscriptionOrder = wc_get_order(isset($orderData['orderId']) ? absint($orderData['orderId']) : 0);
                    if ($subscriptionOrder instanceof WC_Order) {
                        if (function_exists('krepling_store_subscription_selection_on_order')) {
                            krepling_store_subscription_selection_on_order($subscriptionOrder, $kreplingSubscriptionSelection);
                        }
                        $subscriptionResponse = krepling_legacy_checkout_subscription_payment(
                            $subscriptionOrder,
                            [
                                'paymentMethodId' => $savedMethodPaymentMethodId,
                                'customerId' => $savedMethodCustomerId,
                            ],
                            $kreplingSubscriptionSelection
                        );
                        $subscriptionResponse['debug'] = $paymentDebug;
                        $actionResponse = krepling_json_response($subscriptionResponse);
                        break;
                    }
                }

                $servicesSavedMethodPayload = [
                    'payment_method_type' => 'card',
                    'order_reference' => !empty($orderData['orderKey'])
                        ? sanitize_text_field((string) $orderData['orderKey'])
                        : 'order-' . (string) absint($orderData['orderId'] ?? 0),
                    'order_id' => (string) absint($orderData['orderId'] ?? 0),
                    'amount' => (string) $totals,
                    'currency' => $chargeCurrency,
                    'customer_email' => isset($auth['user_detail']->userVM->email) ? sanitize_email((string) $auth['user_detail']->userVM->email) : '',
                    'customer_name' => $customerFullNameForPayment,
                    'customer_phone' => $customerPhone,
                    'billing_address_line1' => (string) $billingAddress['address1'],
                    'billing_address_line2' => (string) $billingAddress['address2'],
                    'billing_city' => (string) $billingAddress['city'],
                    'billing_state' => $billingStateCode,
                    'billing_postcode' => (string) $billingAddress['zipCode'],
                    'billing_country' => $billingCountryCode !== '' ? $billingCountryCode : (string) $billingAddress['country'],
                    'customerId' => $savedMethodCustomerId,
                    'paymentMethodId' => $savedMethodPaymentMethodId,
                    // KRPL-202 (Alert 2): same passwordless funnel flags as the
                    // tokenized path, so saved-card legacy checkouts also report
                    // AuthFlowStarted / ContinuedAsGuest. Additive, non-PII booleans.
                    'passwordless_auth_started' => function_exists('krepling_wc_session_get')
                        ? (bool) krepling_wc_session_get('krepling_passwordless_auth_started', false)
                        : false,
                    'passwordless_authenticated' => is_array($auth),
                ];

                krepling_log_debug_message(
                    '[KREPLING CHECKOUT DEBUG] legacy_saved_card_services_saved_method.request => ' .
                    wp_json_encode(krepling_mask_sensitive($servicesSavedMethodPayload))
                );

                // Debug: log the actual flag values. Key names avoid "password" so the
                // masker doesn't redact them (the real field names contain "password").
                krepling_log_debug_message(
                    '[KREPLING CHECKOUT DEBUG] legacy_saved_card_services_saved_method.passwordless_flags => ' .
                    wp_json_encode([
                        'order_id' => (string) absint($orderData['orderId'] ?? 0),
                        'pwl_auth_started' => $servicesSavedMethodPayload['passwordless_auth_started'] ? 'true' : 'false',
                        'pwl_authenticated' => $servicesSavedMethodPayload['passwordless_authenticated'] ? 'true' : 'false',
                    ])
                );

                $serviceResponse = function_exists('krepling_services_json_request')
                    ? krepling_services_json_request(
                        'POST',
                        '/checkout/one-time-payment',
                        $servicesSavedMethodPayload,
                        true
                    )
                    : new WP_Error(
                        'krepling_missing_services_client',
                        'Krepling services client is not available.'
                    );

                if (is_wp_error($serviceResponse)) {
                    $actionResponse = krepling_json_response([
                        'status' => 502,
                        'message' => $serviceResponse->get_error_message(),
                        'thankyou_url' => null,
                        'order_id' => isset($orderData['orderId']) ? absint($orderData['orderId']) : 0,
                        'order_key' => isset($orderData['orderKey']) ? sanitize_text_field((string) $orderData['orderKey']) : '',
                        'debug' => $paymentDebug + [
                            'wp_error' => $serviceResponse->get_error_message(),
                        ],
                    ]);
                    break;
                }

                $serviceStatusCode = (int) wp_remote_retrieve_response_code($serviceResponse);
                $serviceBodyRaw = (string) wp_remote_retrieve_body($serviceResponse);
                $serviceBody = json_decode($serviceBodyRaw, true);
                $serviceBody = is_array($serviceBody) ? $serviceBody : [];
                $serviceDetail = $serviceBody['detail'] ?? null;
                $serviceDetailMessage = '';

                if (is_string($serviceDetail) && trim($serviceDetail) !== '') {
                    $serviceDetailMessage = trim($serviceDetail);
                } elseif (is_array($serviceDetail) && !empty($serviceDetail)) {
                    $detailMessages = [];

                    foreach ($serviceDetail as $detailEntry) {
                        if (is_string($detailEntry) && trim($detailEntry) !== '') {
                            $detailMessages[] = trim($detailEntry);
                            continue;
                        }

                        if (is_array($detailEntry)) {
                            $entryParts = [];

                            if (!empty($detailEntry['loc']) && is_array($detailEntry['loc'])) {
                                $entryParts[] = implode('.', array_map('strval', $detailEntry['loc']));
                            }

                            if (!empty($detailEntry['msg']) && is_string($detailEntry['msg'])) {
                                $entryParts[] = trim($detailEntry['msg']);
                            } elseif (!empty($detailEntry['message']) && is_string($detailEntry['message'])) {
                                $entryParts[] = trim($detailEntry['message']);
                            }

                            if (!empty($entryParts)) {
                                $detailMessages[] = implode(': ', $entryParts);
                            }
                        }
                    }

                    if (!empty($detailMessages)) {
                        $serviceDetailMessage = implode(' | ', array_unique($detailMessages));
                    } else {
                        $serviceDetailMessage = wp_json_encode($serviceDetail);
                    }
                }
                $paymentDebug['http_status'] = $serviceStatusCode;
                $paymentDebug['upstream_success'] = !empty($serviceBody['success']);
                $paymentDebug['upstream_message'] = !empty($serviceBody['message'])
                    ? (string) $serviceBody['message']
                    : $serviceDetailMessage;
                $paymentDebug['upstream_keys'] = array_keys($serviceBody);
                $paymentDebug['upstream_detail'] = is_array($serviceDetail) ? $serviceDetail : $serviceDetailMessage;
                $paymentDebug['payment_status'] = isset($serviceBody['payment']['status']) ? (string) $serviceBody['payment']['status'] : '';
                $paymentDebug['provider_response_code'] = isset($serviceBody['provider']['response_code']) ? (string) $serviceBody['provider']['response_code'] : '';

                krepling_log_debug_message(
                    '[KREPLING CHECKOUT DEBUG] legacy_saved_card_services_saved_method.response => ' .
                    wp_json_encode([
                        'http_status' => $serviceStatusCode,
                        'body' => krepling_mask_sensitive($serviceBody),
                    ])
                );

                $serviceSuccess = in_array($serviceStatusCode, [200, 201], true)
                    && !empty($serviceBody['success'])
                    && strtolower((string) ($serviceBody['payment']['status'] ?? '')) === 'succeeded';

                if ($serviceSuccess) {
                    krepling_Confirm_Order_Payment(
                        $orderData['orderId'],
                        'Krepling payment confirmed. Order moved from pending to paid.'
                    );
                    $postPaymentAuthStored = function_exists('krepling_new_legacy_checkout_store_post_payment_ephemeral_auth')
                        ? krepling_new_legacy_checkout_store_post_payment_ephemeral_auth(
                            absint($orderData['orderId'] ?? 0),
                            is_array($auth ?? null) ? $auth : [],
                            ['source' => 'legacy_saved_card_services_saved_method']
                        )
                        : false;
                    krepling_destroy_current_session($postPaymentAuthStored ? ['krepling_post_payment_ephemeral_auth'] : []);

                    $actionResponse = krepling_json_response([
                        'status' => 1,
                        'message' => !empty($serviceBody['message']) ? (string) $serviceBody['message'] : 'Payment approved.',
                        'thankyou_url' => $orderData['thankyou_url'] ?? null,
                        'order_id' => isset($orderData['orderId']) ? absint($orderData['orderId']) : 0,
                        'order_key' => isset($orderData['orderKey']) ? sanitize_text_field((string) $orderData['orderKey']) : '',
                        'payment_status' => $paymentDebug['payment_status'],
                        'provider_response_code' => $paymentDebug['provider_response_code'],
                        'debug' => $paymentDebug,
                    ]);
                    break;
                }

                $failureStatus = !empty($serviceBody['status'])
                    ? (int) $serviceBody['status']
                    : ($serviceStatusCode > 0 ? $serviceStatusCode : 422);
                $failureMessage = !empty($serviceBody['message'])
                    ? (string) $serviceBody['message']
                    : ($serviceDetailMessage !== ''
                        ? $serviceDetailMessage
                        : 'Payment failed. Please try again.');

                $actionResponse = krepling_json_response([
                    'status' => $failureStatus,
                    'message' => $failureMessage,
                    'thankyou_url' => null,
                    'order_id' => isset($orderData['orderId']) ? absint($orderData['orderId']) : 0,
                    'order_key' => isset($orderData['orderKey']) ? sanitize_text_field((string) $orderData['orderKey']) : '',
                    'error_code' => isset($serviceBody['error_code']) ? (string) $serviceBody['error_code'] : '',
                    'payment_status' => $paymentDebug['payment_status'],
                    'provider_response_code' => $paymentDebug['provider_response_code'],
                    'debug' => $paymentDebug,
                ]);
                break;
            }

            $actionResponse = krepling_json_response([
                'status' => 422,
                'message' => 'This saved card is no longer supported. Please remove it and save it again before paying.',
                'thankyou_url' => null,
                'order_id' => isset($orderData['orderId']) ? absint($orderData['orderId']) : 0,
                'order_key' => isset($orderData['orderKey']) ? sanitize_text_field((string) $orderData['orderKey']) : '',
                'debug' => $paymentDebug,
            ]);
            break;
        }

        $order = wc_get_order(isset($orderData['orderId']) ? absint($orderData['orderId']) : 0);
        $paymentDebug = [
            'debug_version' => 'legacy_manual_card_services_tokenized_v1',
            'tokenize_endpoint' => '/checkout/payment-method/tokenize',
            'payment_endpoint' => '/checkout/one-time-payment',
            'attach_card_endpoint' => '/checkout/payment-card/add',
            'session_login_email_present' => !empty($auth['login_email']),
            'auth_token_length' => strlen((string) ($auth['token'] ?? '')),
            'order_id' => $order instanceof WC_Order ? $order->get_id() : 0,
            'tokenize_http_status' => null,
            'tokenize_success' => false,
            'tokenize_message' => '',
            'tokenize_customer_id_present' => false,
            'tokenize_payment_method_id_present' => false,
            'attach_card_status' => 'skipped',
            'attach_card_message' => '',
            'attach_card_http_status' => null,
            'attach_card_duplicate_detected' => false,
        ];
        $extractServiceDetailMessage = static function (array $serviceBody, $fallback = 'Request failed.') {
            $serviceDetail = $serviceBody['detail'] ?? null;

            if (!empty($serviceBody['message']) && is_string($serviceBody['message'])) {
                return trim((string) $serviceBody['message']);
            }

            if (is_string($serviceDetail) && trim($serviceDetail) !== '') {
                return trim($serviceDetail);
            }

            if (is_array($serviceDetail) && !empty($serviceDetail)) {
                $detailMessages = [];

                foreach ($serviceDetail as $detailEntry) {
                    if (is_string($detailEntry) && trim($detailEntry) !== '') {
                        $detailMessages[] = trim($detailEntry);
                        continue;
                    }

                    if (!is_array($detailEntry)) {
                        continue;
                    }

                    $entryParts = [];

                    if (!empty($detailEntry['loc']) && is_array($detailEntry['loc'])) {
                        $entryParts[] = implode('.', array_map('strval', $detailEntry['loc']));
                    }

                    if (!empty($detailEntry['msg']) && is_string($detailEntry['msg'])) {
                        $entryParts[] = trim($detailEntry['msg']);
                    } elseif (!empty($detailEntry['message']) && is_string($detailEntry['message'])) {
                        $entryParts[] = trim($detailEntry['message']);
                    }

                    if (!empty($entryParts)) {
                        $detailMessages[] = implode(': ', $entryParts);
                    }
                }

                if (!empty($detailMessages)) {
                    return implode(' | ', array_unique($detailMessages));
                }
            }

            return (string) $fallback;
        };
        $normalizeCountryCode = static function ($countryValue) {
            $countryValue = trim((string) $countryValue);

            if ($countryValue === '') {
                return '';
            }

            if (strlen($countryValue) === 2) {
                return strtoupper($countryValue);
            }

            $normalizedCountryValue = preg_replace('/[^a-z]/', '', strtolower($countryValue));
            $countryAliases = [
                'unitedkingdom' => 'GB',
                'unitedkingdomuk' => 'GB',
                'greatbritain' => 'GB',
                'britain' => 'GB',
                'uk' => 'GB',
                'england' => 'GB',
                'unitedstates' => 'US',
                'unitedstatesofamerica' => 'US',
                'usa' => 'US',
                'canada' => 'CA',
            ];

            if ($normalizedCountryValue !== '' && isset($countryAliases[$normalizedCountryValue])) {
                return $countryAliases[$normalizedCountryValue];
            }

            if (function_exists('WC')) {
                $wc = WC();
                if ($wc && isset($wc->countries) && is_object($wc->countries) && method_exists($wc->countries, 'get_countries')) {
                    foreach ((array) $wc->countries->get_countries() as $countryCode => $countryName) {
                        $normalizedCountryName = preg_replace('/[^a-z]/', '', strtolower((string) $countryName));
                        if (
                            strcasecmp((string) $countryName, $countryValue) === 0 ||
                            ($normalizedCountryValue !== '' && $normalizedCountryName === $normalizedCountryValue) ||
                            ($normalizedCountryValue !== '' && $normalizedCountryName !== '' && (
                                strpos($normalizedCountryName, $normalizedCountryValue) === 0 ||
                                strpos($normalizedCountryValue, $normalizedCountryName) === 0
                            ))
                        ) {
                            return strtoupper((string) $countryCode);
                        }
                    }
                }
            }

            return strtoupper($countryValue);
        };

        if (!($order instanceof WC_Order)) {
            $actionResponse = krepling_json_response([
                'status' => 422,
                'message' => 'Unable to prepare the order for secure card payment.',
                'thankyou_url' => null,
                'order_id' => isset($orderData['orderId']) ? absint($orderData['orderId']) : 0,
                'order_key' => isset($orderData['orderKey']) ? sanitize_text_field((string) $orderData['orderKey']) : '',
                'debug' => $paymentDebug,
            ]);
            break;
        }

        // The subscription selection was read at the top of this action; persist it on the
        // (new-card) order here, where the WC_Order is available.
        if (function_exists('krepling_store_subscription_selection_on_order')) {
            krepling_store_subscription_selection_on_order($order, $kreplingSubscriptionSelection);
        }
        krepling_store_gift_choice_from_request($order);

        $billingOrderAddress = function_exists('krepling_wc_block_payment_order_address')
            ? krepling_wc_block_payment_order_address($order, 'billing')
            : [
                'address1' => trim((string) $order->get_billing_address_1()),
                'address2' => trim((string) $order->get_billing_address_2()),
                'city' => trim((string) $order->get_billing_city()),
                'state' => trim((string) $order->get_billing_state()),
                'postcode' => trim((string) $order->get_billing_postcode()),
                'country' => strtoupper(trim((string) $order->get_billing_country())),
            ];
        $billingCountryCode = $normalizeCountryCode($billingOrderAddress['country'] ?? '');
        $billingStateCode = trim((string) ($billingOrderAddress['state'] ?? ''));

        if ($billingCountryCode !== '' && function_exists('krepling_get_state_code')) {
            $billingStateCode = (string) krepling_get_state_code($billingCountryCode, $billingStateCode);
        }

        $customerFullNameForPayment = function_exists('krepling_wc_block_payment_order_full_name')
            ? krepling_wc_block_payment_order_full_name($order, [
                'card_holder_name' => $cardHolderFullName,
                'card_name' => $cardHolderFullName,
            ])
            : trim((string) $order->get_formatted_billing_full_name());
        if ($customerFullNameForPayment === '') {
            $customerFullNameForPayment = trim((string) $cardHolderFullName);
        }

        $customerFirstName = trim((string) $order->get_billing_first_name());
        $customerLastName = trim((string) $order->get_billing_last_name());

        if ($customerFirstName === '' && $customerFullNameForPayment !== '') {
            $customerNameParts = preg_split('/\s+/', $customerFullNameForPayment, 2);
            $customerFirstName = trim((string) ($customerNameParts[0] ?? ''));
            $customerLastName = trim((string) ($customerNameParts[1] ?? ''));
        }

        $customerPhone = preg_replace('/\D+/', '', (string) $order->get_billing_phone());
        $countryDialDigits = preg_replace('/\D+/', '', (string) ($auth['user_detail']->userVM->countryCode ?? ''));
        if ($countryDialDigits !== '' && $customerPhone !== '' && strpos($customerPhone, $countryDialDigits) !== 0) {
            $customerPhone = $countryDialDigits . $customerPhone;
        }

        $cardSnapshot = function_exists('krepling_subscriptions_card_snapshot_from_validated_card')
            ? krepling_subscriptions_card_snapshot_from_validated_card($validatedPaymentCard)
            : [
                'brand' => sanitize_key((string) ($validatedPaymentCard['card_type'] ?? '')),
                'card_type' => sanitize_key((string) ($validatedPaymentCard['card_type'] ?? '')),
                'last4' => substr(preg_replace('/\D+/', '', (string) ($validatedPaymentCard['number'] ?? '')), -4),
                'expiryMonth' => substr(preg_replace('/\D+/', '', (string) ($validatedPaymentCard['expiry'] ?? '')), 0, 2),
                'expiryYear' => strlen(preg_replace('/\D+/', '', (string) ($validatedPaymentCard['expiry'] ?? ''))) >= 4
                    ? '20' . substr(preg_replace('/\D+/', '', (string) ($validatedPaymentCard['expiry'] ?? '')), -2)
                    : '',
                'cardholderName' => sanitize_text_field((string) ($validatedPaymentCard['card_holder_name'] ?? '')),
                'maskedCard' => '',
            ];

        if (empty($cardSnapshot['maskedCard']) && !empty($cardSnapshot['last4'])) {
            $cardSnapshot['maskedCard'] = '**** **** **** ' . sanitize_text_field((string) $cardSnapshot['last4']);
        }

        $tokenizePayload = [
            'merchantId' => (string) ($krepling_api_keys['merchant_id'] ?? ''),
            'usage' => 'off_session',
            'source' => 'woocommerce_legacy_checkout',
            'woo' => [
                'siteUrl' => function_exists('home_url') ? home_url('/') : '',
            ],
            'customer' => [
                'firstName' => $customerFirstName,
                'lastName' => $customerLastName,
                'email' => sanitize_email((string) $order->get_billing_email()),
                'phone' => $customerPhone,
                'kreplingCustomerId' => sanitize_text_field((string) ($auth['customer_id'] ?? '')),
                'billingAddress' => [
                    'line1' => (string) ($billingOrderAddress['address1'] ?? ''),
                    'line2' => (string) ($billingOrderAddress['address2'] ?? ''),
                    'city' => (string) ($billingOrderAddress['city'] ?? ''),
                    'state' => $billingStateCode,
                    'postalCode' => (string) ($billingOrderAddress['postcode'] ?? ''),
                    'country' => $billingCountryCode !== '' ? $billingCountryCode : (string) ($billingOrderAddress['country'] ?? ''),
                ],
            ],
            'paymentMethod' => [
                'cardNumber' => (string) $cardNumberForPayment,
                'expiry' => (string) $cardExpiryForPayment,
                'cvv' => (string) $cardCvv,
                'cardholderName' => (string) $cardHolderFullName,
                'cardType' => (string) ($cardTypeForPayment ?? ''),
            ],
            'transactionContext' => [
                'type' => 'payment_method_tokenize',
                'initiator' => 'customer',
                'offSession' => false,
            ],
            'idempotencyKey' => 'legacy_checkout_tokenize_' . $order->get_id() . '_' . wp_generate_uuid4(),
        ];

        krepling_log_debug_message(
            '[KREPLING CHECKOUT DEBUG] legacy_manual_card_services_tokenize.request => ' .
            wp_json_encode(krepling_mask_sensitive($tokenizePayload))
        );

        $tokenizeResponse = function_exists('krepling_services_json_request')
            ? krepling_services_json_request(
                'POST',
                '/checkout/payment-method/tokenize',
                $tokenizePayload,
                true
            )
            : new WP_Error(
                'krepling_missing_services_client',
                'Krepling services client is not available.'
            );

        if (is_wp_error($tokenizeResponse)) {
            $actionResponse = krepling_json_response([
                'status' => 502,
                'message' => $tokenizeResponse->get_error_message(),
                'thankyou_url' => null,
                'order_id' => $order->get_id(),
                'order_key' => $order->get_order_key(),
                'debug' => $paymentDebug + [
                    'wp_error' => $tokenizeResponse->get_error_message(),
                ],
            ]);
            break;
        }

        $tokenizeStatusCode = (int) wp_remote_retrieve_response_code($tokenizeResponse);
        $tokenizeBodyRaw = (string) wp_remote_retrieve_body($tokenizeResponse);
        $tokenizeBody = json_decode($tokenizeBodyRaw, true);
        $tokenizeBody = is_array($tokenizeBody) ? $tokenizeBody : [];
        $tokenizedCustomerId = function_exists('krepling_subscriptions_extract_customer_id')
            ? krepling_subscriptions_extract_customer_id($tokenizeBody)
            : sanitize_text_field((string) ($tokenizeBody['customerId'] ?? ''));
        $tokenizedPaymentMethodId = function_exists('krepling_subscriptions_extract_payment_method_id')
            ? krepling_subscriptions_extract_payment_method_id($tokenizeBody)
            : sanitize_text_field((string) ($tokenizeBody['paymentMethodId'] ?? ''));

        if (
            $tokenizedCustomerId === '' &&
            $tokenizedPaymentMethodId !== '' &&
            function_exists('krepling_subscriptions_is_kpm_token') &&
            krepling_subscriptions_is_kpm_token($tokenizedPaymentMethodId)
        ) {
            $tokenizedCustomerId = $tokenizedPaymentMethodId;
        }

        $paymentDebug['tokenize_http_status'] = $tokenizeStatusCode;
        $paymentDebug['tokenize_message'] = $extractServiceDetailMessage(
            $tokenizeBody,
            'Unable to tokenize payment method.'
        );
        $paymentDebug['tokenize_success'] = in_array($tokenizeStatusCode, [200, 201], true) &&
            $tokenizedCustomerId !== '' &&
            $tokenizedPaymentMethodId !== '';
        $paymentDebug['tokenize_customer_id_present'] = $tokenizedCustomerId !== '';
        $paymentDebug['tokenize_payment_method_id_present'] = $tokenizedPaymentMethodId !== '';

        if (function_exists('krepling_debug_log')) {
            // TODO: remove temporary legacy manual-card tokenized identifier logging after services migration is verified.
            krepling_debug_log('legacy_manual_card_services_tokenize.identifiers', [
                'order_id' => $order->get_id(),
                'customer_id' => $tokenizedCustomerId,
                'payment_method_id' => $tokenizedPaymentMethodId,
                'masked_card' => (string) ($cardSnapshot['maskedCard'] ?? ''),
                'card_type' => (string) ($cardTypeForPayment ?? ''),
                'http_status' => $tokenizeStatusCode,
                'success' => $paymentDebug['tokenize_success'],
            ]);
        }

        krepling_log_debug_message(
            '[KREPLING CHECKOUT DEBUG] legacy_manual_card_services_tokenize.response => ' .
            wp_json_encode([
                'http_status' => $tokenizeStatusCode,
                'body' => krepling_mask_sensitive($tokenizeBody),
            ])
        );

        if (!$paymentDebug['tokenize_success']) {
            $actionResponse = krepling_json_response([
                'status' => $tokenizeStatusCode > 0 ? $tokenizeStatusCode : 422,
                'message' => $paymentDebug['tokenize_message'] !== ''
                    ? $paymentDebug['tokenize_message']
                    : 'Unable to securely prepare the card for payment.',
                'thankyou_url' => null,
                'order_id' => $order->get_id(),
                'order_key' => $order->get_order_key(),
                'debug' => $paymentDebug,
            ]);
            break;
        }

        $tokenizedPaymentData = [
            'payment_source' => 'new_card',
            'hosted_fields_tokenized' => '1',
            'customerId' => $tokenizedCustomerId,
            'paymentMethodId' => $tokenizedPaymentMethodId,
            'customer_id' => $tokenizedCustomerId,
            'payment_method_id' => $tokenizedPaymentMethodId,
            'card_holder_name' => (string) $cardHolderFullName,
            'krepling_customer_card_name' => (string) $cardHolderFullName,
            'payment_card_type' => (string) ($cardTypeForPayment ?? ''),
            'card_brand' => (string) ($cardSnapshot['brand'] ?? ''),
            'card_last4' => (string) ($cardSnapshot['last4'] ?? ''),
            'card_expiry_month' => (string) ($cardSnapshot['expiryMonth'] ?? ''),
            'card_expiry_year' => (string) ($cardSnapshot['expiryYear'] ?? ''),
        ];
        $isSubscriptionBlockPayment = function_exists('krepling_subscriptions_should_process_block_checkout_order') &&
            krepling_subscriptions_should_process_block_checkout_order($order) &&
            function_exists('krepling_subscriptions_process_block_payment');

        if (!$isSubscriptionBlockPayment && !function_exists('krepling_wc_block_payment')) {
            $actionResponse = krepling_json_response([
                'status' => 500,
                'message' => 'Secure card payment is unavailable because the payment services helper is missing.',
                'thankyou_url' => null,
                'order_id' => $order->get_id(),
                'order_key' => $order->get_order_key(),
                'debug' => $paymentDebug,
            ]);
            break;
        }

        if ($isKreplingSubscription) {
            // Subscribe mode (new card just tokenized in this action): create the native
            // Krepling subscription via /subscriptions/checkout (the gateway charges cycle 1).
            // The order is kept + marked paid FROM that charge — NO separate one-time charge.
            $paymentResponse = krepling_legacy_checkout_subscription_payment(
                $order,
                $tokenizedPaymentData,
                $kreplingSubscriptionSelection
            );
        } else {
            $paymentResponse = $isSubscriptionBlockPayment
                ? krepling_subscriptions_process_block_payment($order, $tokenizedPaymentData)
                : krepling_wc_block_payment($order, $tokenizedPaymentData);
        }
        $paymentResponse = is_array($paymentResponse) ? $paymentResponse : [
            'status' => 500,
            'message' => 'Payment service returned an invalid response.',
            'thankyou_url' => null,
            'order_id' => $order->get_id(),
            'order_key' => $order->get_order_key(),
            'result_type' => 'invalid_response',
        ];

        if ((int) ($paymentResponse['status'] ?? 0) === 1) {
            if (function_exists('krepling_new_legacy_checkout_store_post_payment_ephemeral_auth')) {
                krepling_new_legacy_checkout_store_post_payment_ephemeral_auth(
                    $order,
                    is_array($auth ?? null) ? $auth : [],
                    ['source' => 'legacy_manual_card_services_tokenized']
                );
            }

            $existingPaymentMethod = function_exists('krepling_subscriptions_find_matching_payment_method')
                ? krepling_subscriptions_find_matching_payment_method($auth['user_detail'], $validatedPaymentCard)
                : null;

            if (is_object($existingPaymentMethod)) {
                $paymentDebug['attach_card_status'] = 'duplicate';
                $paymentDebug['attach_card_duplicate_detected'] = true;
                $paymentDebug['attach_card_message'] = 'This card is already saved to your Krepling account.';
            } else {
                $attachPayload = [
                    'UserToken' => (string) ($auth['token'] ?? ''),
                    'CustomerId' => $tokenizedCustomerId,
                    'PaymentMethodId' => $tokenizedPaymentMethodId,
                    'HostedFieldsTokenized' => true,
                    'UserId' => (string) ($auth['user_id'] ?? ''),
                    'CardHolderFullName' => (string) $cardHolderFullName,
                    'CardType' => (string) ($cardTypeForPayment ?? ''),
                    'CardToken' => null,
                    'MaskedCardNumber' => !empty($cardSnapshot['maskedCard']) ? (string) $cardSnapshot['maskedCard'] : null,
                    'MerchantId' => (string) ($krepling_api_keys['merchant_id'] ?? ''),
                ];

                if (function_exists('krepling_debug_log')) {
                    // TODO: remove temporary legacy manual-card attach-card logging after services migration is verified.
                    krepling_debug_log('legacy_manual_card_attach_saved_card.identifiers', [
                        'order_id' => $order->get_id(),
                        'user_id' => (string) ($auth['user_id'] ?? ''),
                        'customer_id' => $tokenizedCustomerId,
                        'payment_method_id' => $tokenizedPaymentMethodId,
                        'masked_card' => !empty($cardSnapshot['maskedCard']) ? (string) $cardSnapshot['maskedCard'] : '',
                        'card_type' => (string) ($cardTypeForPayment ?? ''),
                        'endpoint' => '/checkout/payment-card/add',
                    ]);
                }

                krepling_log_debug_message(
                    '[KREPLING CHECKOUT DEBUG] legacy_manual_card_attach_saved_card.request => ' .
                    wp_json_encode(krepling_mask_sensitive($attachPayload))
                );

                $attachResponse = function_exists('krepling_services_json_request')
                    ? krepling_services_json_request(
                        'POST',
                        '/checkout/payment-card/add',
                        $attachPayload,
                        true
                    )
                    : new WP_Error(
                        'krepling_missing_services_client',
                        'Krepling services client is not available.'
                    );

                if (is_wp_error($attachResponse)) {
                    $paymentDebug['attach_card_status'] = 'failed';
                    $paymentDebug['attach_card_message'] = $attachResponse->get_error_message();
                } else {
                    $attachStatusCode = (int) wp_remote_retrieve_response_code($attachResponse);
                    $attachBodyRaw = (string) wp_remote_retrieve_body($attachResponse);
                    $attachBody = json_decode($attachBodyRaw, true);
                    $attachBody = is_array($attachBody) ? $attachBody : [];
                    $attachUpstream = function_exists('krepling_service_extract_upstream_data')
                        ? krepling_service_extract_upstream_data($attachBody)
                        : $attachBody;
                    $attachUpstream = is_array($attachUpstream) ? $attachUpstream : [];
                    $attachStatus = function_exists('krepling_service_extract_status')
                        ? krepling_service_extract_status($attachUpstream, $attachStatusCode)
                        : (isset($attachUpstream['status']) ? (int) $attachUpstream['status'] : $attachStatusCode);
                    $attachMessage = function_exists('krepling_service_extract_message')
                        ? krepling_service_extract_message(
                            $attachUpstream,
                            $extractServiceDetailMessage($attachBody, 'Unable to save payment card.')
                        )
                        : $extractServiceDetailMessage($attachBody, 'Unable to save payment card.');

                    $paymentDebug['attach_card_http_status'] = $attachStatusCode;
                    $paymentDebug['attach_card_status'] = $attachStatus === 1 ? 'saved' : 'failed';
                    $paymentDebug['attach_card_message'] = $attachMessage;

                    if (function_exists('krepling_debug_log')) {
                        // TODO: remove temporary legacy manual-card attach-card logging after services migration is verified.
                        krepling_debug_log('legacy_manual_card_attach_saved_card.result', [
                            'order_id' => $order->get_id(),
                            'customer_id' => $tokenizedCustomerId,
                            'payment_method_id' => $tokenizedPaymentMethodId,
                            'http_status' => $attachStatusCode,
                            'upstream_status' => $attachStatus,
                            'result' => $paymentDebug['attach_card_status'],
                            'message' => $attachMessage,
                        ]);
                    }

                    krepling_log_debug_message(
                        '[KREPLING CHECKOUT DEBUG] legacy_manual_card_attach_saved_card.response => ' .
                        wp_json_encode([
                            'http_status' => $attachStatusCode,
                            'body' => krepling_mask_sensitive($attachBody),
                        ])
                    );

                    if ($attachStatus === 1 && function_exists('krepling_subscriptions_refresh_user_detail')) {
                        krepling_subscriptions_refresh_user_detail($auth);
                    }
                }

                if (
                    $paymentDebug['attach_card_status'] === 'failed' &&
                    $order instanceof WC_Order
                ) {
                    $order->add_order_note(
                        'Krepling payment succeeded but saving the new card failed: ' .
                        (string) ($paymentDebug['attach_card_message'] ?: 'Unknown error.')
                    );
                    $order->save();
                }
            }
        }

        $paymentResponse['post_payment_card_save_status'] = sanitize_key((string) $paymentDebug['attach_card_status']);
        if ($paymentDebug['attach_card_message'] !== '') {
            $paymentResponse['post_payment_card_save_message'] = (string) $paymentDebug['attach_card_message'];
        }
        $paymentResponse['debug'] = $paymentDebug;
        $actionResponse = krepling_json_response($paymentResponse);
        break;

    case 'legacyTokenizedPayment':
        $paymentData = [
            'payment_source' => krepling_request_string('payment_source'),
            'hosted_fields_tokenized' => krepling_request_string('hosted_fields_tokenized'),
            'cardIdNum' => krepling_request_string('cardIdNum'),
            'card_id' => krepling_request_string('card_id'),
            'userCardCvv' => krepling_request_digits('userCardCvv'),
            'txtCVVNumberId' => krepling_request_digits('txtCVVNumberId'),
            'customerId' => krepling_request_string('customerId'),
            'paymentMethodId' => krepling_request_string('paymentMethodId'),
            'customer_id' => krepling_request_string('customer_id'),
            'payment_method_id' => krepling_request_string('payment_method_id'),
            'card_holder_name' => krepling_request_string('card_holder_name'),
            'krepling_customer_card_name' => krepling_request_string('krepling_customer_card_name'),
            'payment_card_type' => krepling_request_string('payment_card_type'),
            'card_brand' => krepling_request_string('card_brand'),
            'card_last4' => krepling_request_string('card_last4'),
            'card_expiry_month' => krepling_request_string('card_expiry_month'),
            'card_expiry_year' => krepling_request_string('card_expiry_year'),
            'defer_signup_create_until_after_payment' => 'yes',
        ];
        $order = function_exists('krepling_new_legacy_checkout_order_from_request')
            ? krepling_new_legacy_checkout_order_from_request()
            : null;

        if (!($order instanceof WC_Order)) {
            $actionResponse = krepling_json_response([
                'status' => 422,
                'message' => 'Unable to prepare the order for secure card payment.',
                'card_details_status' => 1,
                'thankyou_url' => null,
            ]);
            break;
        }

        // Capture the Krepling subscription selection on the order (meta + note), then
        // route subscribe-mode orders to the tokenized recurring create. Never blocks the
        // charge: read downgrades subscribe-without-plan to one_time.
        $kreplingSubscriptionSelection = function_exists('krepling_read_subscription_selection')
            ? krepling_read_subscription_selection()
            : ['mode' => 'one_time', 'plan_id' => ''];

        if (function_exists('krepling_store_subscription_selection_on_order')) {
            krepling_store_subscription_selection_on_order($order, $kreplingSubscriptionSelection);
        }
        krepling_store_gift_choice_from_request($order);

        $isKreplingSubscription = is_array($kreplingSubscriptionSelection)
            && (($kreplingSubscriptionSelection['mode'] ?? 'one_time') === 'subscribe')
            && (($kreplingSubscriptionSelection['plan_id'] ?? '') !== '')
            && function_exists('krepling_legacy_checkout_subscription_payment');

        if ($isKreplingSubscription) {
            // Subscribe mode: create the native Krepling subscription via /subscriptions/checkout
            // (the gateway charges cycle 1). The WC order is kept + marked paid FROM that charge,
            // so we run NO separate one-time charge here (avoids double-charging).
            $paymentResponse = krepling_legacy_checkout_subscription_payment(
                $order,
                $paymentData,
                $kreplingSubscriptionSelection
            );
        } else {
            $isSubscriptionBlockPayment = function_exists('krepling_subscriptions_should_process_block_checkout_order') &&
                krepling_subscriptions_should_process_block_checkout_order($order) &&
                function_exists('krepling_subscriptions_process_block_payment');

            $paymentResponse = $isSubscriptionBlockPayment
                ? krepling_subscriptions_process_block_payment($order, $paymentData)
                : krepling_wc_block_payment($order, $paymentData);
        }

        if (function_exists('krepling_new_legacy_checkout_maybe_create_signup_user_after_payment')) {
            $paymentResponse = krepling_new_legacy_checkout_maybe_create_signup_user_after_payment(
                is_array($paymentResponse) ? $paymentResponse : [],
                $order,
                [
                    'source' => 'legacy_tokenized_payment',
                    'allow_guest_fallback_after_payment' => true,
                    'payment_source' => (string) ($paymentData['payment_source'] ?? ''),
                    'tokenized_card' => [
                        'customer_id' => (string) (($paymentData['customerId'] ?: $paymentData['customer_id']) ?? ''),
                        'payment_method_id' => (string) (($paymentData['paymentMethodId'] ?: $paymentData['payment_method_id']) ?? ''),
                        'card_holder_name' => (string) (($paymentData['card_holder_name'] ?: $paymentData['krepling_customer_card_name']) ?? ''),
                        'card_type' => (string) (($paymentData['card_brand'] ?: $paymentData['payment_card_type']) ?? ''),
                        'masked_card_number' => (string) ($paymentData['card_last4'] ?? ''),
                        'expiry_month' => (string) ($paymentData['card_expiry_month'] ?? ''),
                        'expiry_year' => (string) ($paymentData['card_expiry_year'] ?? ''),
                    ],
                ]
            );
        }

        if (
            (int) ($paymentResponse['status'] ?? 0) === 1 &&
            function_exists('krepling_new_legacy_checkout_store_post_payment_ephemeral_auth')
        ) {
            krepling_new_legacy_checkout_store_post_payment_ephemeral_auth(
                $order,
                [],
                ['source' => 'legacy_tokenized_payment']
            );
        }

        $actionResponse = krepling_json_response($paymentResponse);
        break;

    case 'wcBlockPayment':
        $orderId = absint(krepling_request_int('order_id'));
        $order = wc_get_order($orderId);

        if (!($order instanceof WC_Order)) {
            $actionResponse = krepling_json_response([
                'status' => 404,
                'message' => 'Order not found.',
                'card_details_status' => 1,
                'thankyou_url' => null,
                'order_id' => $orderId,
                'order_key' => '',
            ]);
            break;
        }

        $paymentData = [
            'payment_source' => krepling_request_string('payment_source'),
            'cardIdNum' => krepling_request_string('cardIdNum'),
            'card_id' => krepling_request_string('card_id'),
            'userCardCvv' => krepling_request_digits('userCardCvv'),
            'txtCVVNumberId' => krepling_request_digits('txtCVVNumberId'),
            'krepling_customer_card_num' => krepling_request_string('krepling_customer_card_num'),
            'krepling_customer_card_expiry' => krepling_request_string('krepling_customer_card_expiry'),
            'krepling_customer_card_cvv' => krepling_request_digits('krepling_customer_card_cvv'),
            'krepling_customer_card_name' => krepling_request_string('krepling_customer_card_name'),
            'card_number' => krepling_request_string('card_number'),
            'card_validity_date' => krepling_request_string('card_validity_date'),
            'card_cvv_number' => krepling_request_digits('card_cvv_number'),
            'card_holder_name' => krepling_request_string('card_holder_name'),
            'cardHolderName' => krepling_request_string('cardHolderName'),
            'cardholdername' => krepling_request_string('cardholdername'),
            'payment_card_type' => krepling_request_string('payment_card_type'),
            'paymentCardType' => krepling_request_string('paymentCardType'),
            'paymentcardtype' => krepling_request_string('paymentcardtype'),
        ];

        $isSubscriptionBlockPayment = function_exists('krepling_subscriptions_should_process_block_checkout_order') &&
            krepling_subscriptions_should_process_block_checkout_order($order) &&
            function_exists('krepling_subscriptions_process_block_payment');

        $actionResponse = krepling_json_response(
            $isSubscriptionBlockPayment
                ? krepling_subscriptions_process_block_payment($order, $paymentData)
                : krepling_wc_block_payment($order, $paymentData)
        );
        break;

    case 'verifyOrderPayment':
        $orderId  = krepling_request_int('order_id');
        $orderKey = krepling_request_string('order_key');

        if ($orderId <= 0 || $orderKey === '') {
            $actionResponse = krepling_json_response([
                'status'  => 422,
                'message' => 'Missing order verification data.',
                'paid'    => false,
            ]);
            break;
        }

        $order = wc_get_order($orderId);

        if (!($order instanceof WC_Order)) {
            $actionResponse = krepling_json_response([
                'status'  => 404,
                'message' => 'Order not found.',
                'paid'    => false,
            ]);
            break;
        }

        if (!hash_equals((string) $order->get_order_key(), (string) $orderKey)) {
            $actionResponse = krepling_json_response([
                'status'  => 403,
                'message' => 'Order verification failed.',
                'paid'    => false,
            ]);
            break;
        }

        $isPaid = $order->is_paid();

        $actionResponse = krepling_json_response([
            'status'       => $isPaid ? 1 : 409,
            'message'      => $isPaid ? 'Order payment verified.' : 'Order is not marked as paid yet.',
            'paid'         => $isPaid,
            'thankyou_url' => $isPaid ? $order->get_checkout_order_received_url() : null,
        ]);
        break;

    // Get Review devices or unrecognized devices data

        default:
            return null;
    }

    return $actionResponse;
}
