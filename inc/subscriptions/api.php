<?php

defined('ABSPATH') || exit;

if (!function_exists('krepling_subscriptions_subscription_api_merchant_id')) {
    function krepling_subscriptions_subscription_api_merchant_id()
    {
        $settings = get_option('woocommerce_krepling_settings', []);
        $merchantId = trim((string) ($settings['merchant_id'] ?? ''));

        if ($merchantId === '') {
            throw new Exception(esc_html__('Krepling payment is not configured correctly. Please contact the store administrator.', 'krepling-pay-for-woocommerce'));
        }

        return $merchantId;
    }
}

if (!function_exists('krepling_subscriptions_ensure_customer_id')) {
    function krepling_subscriptions_ensure_customer_id(array $baseMeta, WC_Order $order)
    {
        unset($order);

        $customerId = sanitize_text_field((string) ($baseMeta['customer_id'] ?? ''));
        if ($customerId !== '') {
            return $customerId;
        }

        $paymentMethodId = sanitize_text_field((string) ($baseMeta['payment_method_id'] ?? ''));
        if (krepling_subscriptions_is_kpm_token($paymentMethodId)) {
            return $paymentMethodId;
        }

        return '';
    }
}

if (!function_exists('krepling_subscriptions_schedule_context')) {
    /**
     * The subscription's schedule, sent with each payment (as woo.schedule) so the Krepling merchant portal can show
     * the amount, billing period and next payment date of a WooCommerce-managed subscription.
     * WooCommerce stays the owner of the schedule; this is a snapshot. No card or personal data.
     */
    function krepling_subscriptions_schedule_context($subscription)
    {
        if (!is_object($subscription) || !method_exists($subscription, 'get_billing_period')) {
            return [];
        }

        $context = [];
        $period = sanitize_key((string) $subscription->get_billing_period());
        if (in_array($period, ['day', 'week', 'month', 'year'], true)) {
            $context['billingPeriod'] = $period;
            $context['billingInterval'] = max(1, (int) $subscription->get_billing_interval());
        }

        if (method_exists($subscription, 'get_date')) {
            // WooCommerce Subscriptions dates are GMT 'Y-m-d H:i:s' (0 when not set).
            $nextPayment = (string) $subscription->get_date('next_payment', 'gmt');
            if ($nextPayment !== '' && $nextPayment !== '0') {
                $timestamp = strtotime($nextPayment . ' UTC');
                if ($timestamp) {
                    $context['nextPaymentAt'] = gmdate('Y-m-d\\TH:i:s\\Z', $timestamp);
                }
            }
        }

        if (method_exists($subscription, 'get_total')) {
            $context['recurringTotal'] = wc_format_decimal($subscription->get_total(), 2);
        }
        if (method_exists($subscription, 'get_currency')) {
            $context['currency'] = (string) $subscription->get_currency();
        }

        if (method_exists($subscription, 'get_items')) {
            $names = [];
            foreach ($subscription->get_items() as $item) {
                if (is_object($item) && method_exists($item, 'get_name')) {
                    $names[] = wp_strip_all_tags((string) $item->get_name());
                }
            }
            $names = array_values(array_filter(array_unique($names)));
            if (!empty($names)) {
                $context['productName'] = substr(implode(', ', $names), 0, 200);
            }
        }

        return $context;
    }
}

if (!function_exists('krepling_subscriptions_with_schedule')) {
    /**
     * Adds the schedule under its own 'schedule' key. It must stay nested: the idempotency key is
     * built from the context's scalar values, and the schedule (next payment date) changes over
     * time, so a retried payment would otherwise get a new key.
     */
    function krepling_subscriptions_with_schedule(array $context, $subscription)
    {
        $schedule = krepling_subscriptions_schedule_context($subscription);
        if (!empty($schedule)) {
            $context['schedule'] = $schedule;
        }

        return $context;
    }
}

if (!function_exists('krepling_subscriptions_build_woo_context')) {
    function krepling_subscriptions_build_woo_context(WC_Order $order)
    {
        $context = [
            'siteUrl' => home_url('/'),
        ];

        if (krepling_subscriptions_is_subscription_order($order)) {
            $context['subscriptionId'] = $order->get_id();
            $parentOrder = method_exists($order, 'get_parent') ? $order->get_parent() : null;
            if ($parentOrder instanceof WC_Order) {
                $context['parentOrderId'] = $parentOrder->get_id();
            }

            return krepling_subscriptions_with_schedule($context, $order);
        }

        if (krepling_subscriptions_order_contains_renewal($order)) {
            $context['renewalOrderId'] = $order->get_id();
        } else {
            $context['orderId'] = $order->get_id();
        }

        if (function_exists('wcs_get_subscriptions_for_order')) {
            $subscriptions = wcs_get_subscriptions_for_order($order, ['order_type' => 'parent']);
            if (empty($subscriptions)) {
                // Renewal / switch / resubscribe orders (the default only matches parents).
                $subscriptions = wcs_get_subscriptions_for_order($order, ['order_type' => ['renewal', 'switch', 'resubscribe']]);
            }

            $firstSubscription = reset($subscriptions);
            if ($firstSubscription instanceof WC_Order) {
                $context['subscriptionId'] = $firstSubscription->get_id();
                $context = krepling_subscriptions_with_schedule($context, $firstSubscription);
            }
        }

        return $context;
    }
}

if (!function_exists('krepling_subscriptions_build_renewal_woo_context')) {
    function krepling_subscriptions_build_renewal_woo_context(WC_Order $order)
    {
        $context = [
            'siteUrl' => home_url('/'),
            'renewalOrderId' => $order->get_id(),
            'subscriptionId' => 0,
            'parentOrderId' => 0,
        ];

        // "Renew now" from My account: optional, so a decline leaves the subscription active in
        // WooCommerce; the portal must not call it past due (KRPL-784). Not in the idempotency key.
        if (function_exists('wcs_order_contains_early_renewal') && wcs_order_contains_early_renewal($order)) {
            $context['earlyRenewal'] = true;
        }

        if (function_exists('wcs_get_subscriptions_for_renewal_order')) {
            $subscriptions = (array) wcs_get_subscriptions_for_renewal_order($order);
            $subscription = reset($subscriptions);

            if ($subscription instanceof WC_Order) {
                $context['subscriptionId'] = $subscription->get_id();
                $context = krepling_subscriptions_with_schedule($context, $subscription);

                if (method_exists($subscription, 'get_parent_id')) {
                    $parentOrderId = absint($subscription->get_parent_id());
                    if ($parentOrderId > 0) {
                        $context['parentOrderId'] = $parentOrderId;
                    }
                }
            }
        }

        if (empty($context['subscriptionId']) && function_exists('wcs_get_subscriptions_for_order')) {
            $subscriptions = wcs_get_subscriptions_for_order($order, ['order_type' => 'parent']);
            if (empty($subscriptions)) {
                $subscriptions = wcs_get_subscriptions_for_order($order);
            }

            $subscription = reset($subscriptions);
            if ($subscription instanceof WC_Order) {
                $context['subscriptionId'] = $subscription->get_id();
                $context = krepling_subscriptions_with_schedule($context, $subscription);

                if (empty($context['parentOrderId']) && method_exists($subscription, 'get_parent_id')) {
                    $parentOrderId = absint($subscription->get_parent_id());
                    if ($parentOrderId > 0) {
                        $context['parentOrderId'] = $parentOrderId;
                    }
                }
            }
        }

        return $context;
    }
}

if (!function_exists('krepling_subscriptions_build_idempotency_key')) {
    function krepling_subscriptions_build_idempotency_key($action, WC_Order $order, array $extraParts = [])
    {
        $parts = [
            sanitize_key((string) $action),
            'order',
            (string) $order->get_id(),
        ];

        foreach (krepling_subscriptions_build_woo_context($order) as $key => $value) {
            if (is_scalar($value) && $value !== '') {
                $parts[] = sanitize_key((string) $key);
                $parts[] = sanitize_key((string) $value);
            }
        }

        foreach ($extraParts as $extraPart) {
            if ($extraPart === null || $extraPart === '') {
                continue;
            }

            $parts[] = sanitize_key((string) $extraPart);
        }

        return implode('_', $parts);
    }
}

if (!function_exists('krepling_subscriptions_build_billing_address_payload')) {
    function krepling_subscriptions_build_billing_address_payload(WC_Order $order, $includeCompatAliases = false)
    {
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

        $country = strtoupper(sanitize_text_field((string) ($billingAddress['country'] ?? 'US')));
        $stateCode = sanitize_text_field((string) ($billingAddress['state'] ?? ''));
        $stateName = sanitize_text_field((string) ($billingAddress['region'] ?? ''));

        if ($stateCode === '' && $stateName !== '' && function_exists('krepling_get_state_code')) {
            $stateCode = sanitize_text_field((string) krepling_get_state_code($country, $stateName));
        }

        if ($stateName === '' && $stateCode !== '' && function_exists('krepling_get_state_name')) {
            $stateName = sanitize_text_field((string) krepling_get_state_name($country, $stateCode));
        }

        $payload = [
            'line1' => sanitize_text_field((string) ($billingAddress['address1'] ?? '')),
            'line2' => sanitize_text_field((string) ($billingAddress['address2'] ?? '')),
            'city' => sanitize_text_field((string) ($billingAddress['city'] ?? '')),
            'state' => $stateCode !== '' ? $stateCode : $stateName,
            'postalCode' => sanitize_text_field((string) ($billingAddress['postcode'] ?? '')),
            'country' => $country !== '' ? $country : 'US',
        ];

        if ($includeCompatAliases) {
            $payload['addressLine1'] = $payload['line1'];
            $payload['addressLine2'] = $payload['line2'];
            $payload['zip'] = $payload['postalCode'];
        }

        return $payload;
    }
}

if (!function_exists('krepling_subscriptions_build_customer_payload')) {
    function krepling_subscriptions_build_customer_payload(
        WC_Order $order,
        array $baseMeta = [],
        $includeCompatAddressFields = false
    )
    {
        $email = !empty($baseMeta['email'])
            ? sanitize_email((string) $baseMeta['email'])
            : krepling_subscriptions_order_email($order);

        if (!is_email($email)) {
            throw new Exception(esc_html__('Enter a valid email address before placing the order.', 'krepling-pay-for-woocommerce'));
        }

        $firstName = sanitize_text_field((string) $order->get_billing_first_name());
        $lastName = sanitize_text_field((string) $order->get_billing_last_name());

        if (($firstName === '' || $lastName === '') && function_exists('WC')) {
            $wc = WC();
            if ($wc && isset($wc->customer) && is_object($wc->customer)) {
                if ($firstName === '' && method_exists($wc->customer, 'get_billing_first_name')) {
                    $firstName = sanitize_text_field((string) $wc->customer->get_billing_first_name());
                }

                if ($lastName === '' && method_exists($wc->customer, 'get_billing_last_name')) {
                    $lastName = sanitize_text_field((string) $wc->customer->get_billing_last_name());
                }
            }
        }

        if ($firstName === '' && $lastName === '') {
            [$firstName, $lastName] = krepling_subscriptions_split_cardholder_name(
                !empty($baseMeta['card_name'])
                    ? (string) $baseMeta['card_name']
                    : (string) $order->get_formatted_billing_full_name()
            );
            $firstName = sanitize_text_field($firstName);
            $lastName = sanitize_text_field($lastName);
        }

        $billingAddress = krepling_subscriptions_build_billing_address_payload($order, false);
        $billingAddress = array_filter($billingAddress, static function ($value) {
            return $value !== '' && $value !== null;
        });

        $payload = [
            'firstName' => $firstName,
            'lastName' => $lastName,
        ];

        if ($includeCompatAddressFields) {
            $payload['middleName'] = '';
            $payload['dateOfBirth'] = '';
            $payload['addressLine1'] = sanitize_text_field((string) ($billingAddress['line1'] ?? ''));
            $payload['addressLine2'] = sanitize_text_field((string) ($billingAddress['line2'] ?? ''));
            $payload['zip'] = sanitize_text_field((string) ($billingAddress['postalCode'] ?? ''));
            $payload['city'] = sanitize_text_field((string) ($billingAddress['city'] ?? ''));
            $payload['state'] = sanitize_text_field((string) ($billingAddress['state'] ?? ''));
            $payload['country'] = sanitize_text_field((string) ($billingAddress['country'] ?? 'US'));
        }

        $payload['email'] = $email;
        $payload['phone'] = sanitize_text_field((string) krepling_subscriptions_order_phone($order));
        $payload['kreplingCustomerId'] = sanitize_text_field((string) ($baseMeta['customer_id'] ?? ''));
        $payload['billingAddress'] = $billingAddress;

        return array_filter($payload, static function ($value) {
            if (is_array($value)) {
                return !empty($value);
            }

            return $value !== '' && $value !== null;
        });
    }
}

if (!function_exists('krepling_subscriptions_request_has_new_card_token')) {
    /**
     * The form carries a new card as a hosted-fields token (customer id + payment method id).
     * The only way a new card reaches the server (KRPL-564); the values are validated later by
     * krepling_subscriptions_build_tokenized_request_meta().
     */
    function krepling_subscriptions_request_has_new_card_token()
    {
        if (krepling_subscriptions_post_value('customerId') === '') {
            return false;
        }

        foreach (['newPaymentMethodId', 'new_payment_method_id', 'paymentMethodId'] as $key) {
            if (krepling_subscriptions_post_value($key) !== '') {
                return true;
            }
        }

        return false;
    }
}

if (!function_exists('krepling_subscriptions_build_tokenized_request_meta')) {
    function krepling_subscriptions_build_tokenized_request_meta()
    {
        $customerId = sanitize_text_field((string) krepling_subscriptions_post_value('customerId'));
        $newPaymentMethodId = sanitize_text_field((string) (
            krepling_subscriptions_post_value('newPaymentMethodId') !== ''
                ? krepling_subscriptions_post_value('newPaymentMethodId')
                : krepling_subscriptions_post_value('new_payment_method_id')
        ));
        $paymentMethodId = $newPaymentMethodId !== ''
            ? $newPaymentMethodId
            : sanitize_text_field((string) krepling_subscriptions_post_value('paymentMethodId'));

        if ($customerId === '' || $paymentMethodId === '') {
            return null;
        }

        if (
            function_exists('krepling_subscriptions_is_payment_method_id') &&
            !krepling_subscriptions_is_payment_method_id($paymentMethodId)
        ) {
            throw new Exception(esc_html__('Secure card tokenization returned an invalid payment method.', 'krepling-pay-for-woocommerce'));
        }

        $cardholderName = sanitize_text_field((string) krepling_subscriptions_post_value('card_holder_name'));
        if ($cardholderName !== '' && !krepling_is_valid_name($cardholderName)) {
            throw new Exception(esc_html__("Enter your name exactly as it's written on your card", 'krepling-pay-for-woocommerce'));
        }

        $expiryMonth = sanitize_text_field((string) krepling_subscriptions_post_value('card_expiry_month'));
        $expiryYear = sanitize_text_field((string) krepling_subscriptions_post_value('card_expiry_year'));
        $fallbackExpiryPartsValidator = static function ($monthValue, $yearValue) {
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
        };
        $expiryPartsValid = function_exists('krepling_is_valid_expiry_parts')
            ? krepling_is_valid_expiry_parts($expiryMonth, $expiryYear)
            : $fallbackExpiryPartsValidator($expiryMonth, $expiryYear);

        if (!$expiryPartsValid) {
            throw new Exception(esc_html__('Enter a valid expiration date', 'krepling-pay-for-woocommerce'));
        }

        return array_filter([
            'customer_id' => $customerId,
            'payment_method_id' => $paymentMethodId,
            'card_name' => $cardholderName,
            'card_type' => sanitize_key((string) (
                krepling_subscriptions_post_value('payment_card_type') !== ''
                    ? krepling_subscriptions_post_value('payment_card_type')
                    : krepling_subscriptions_post_value('card_brand')
            )),
            'card_brand' => sanitize_key((string) (
                krepling_subscriptions_post_value('card_brand') !== ''
                    ? krepling_subscriptions_post_value('card_brand')
                    : krepling_subscriptions_post_value('payment_card_type')
            )),
            'card_last4' => sanitize_text_field((string) krepling_subscriptions_post_value('card_last4')),
            'card_expiry_month' => $expiryMonth,
            'card_expiry_year' => $expiryYear,
        ], static function ($value) {
            return $value !== '' && $value !== null;
        });
    }
}

if (!function_exists('krepling_subscriptions_build_payload_base')) {
    function krepling_subscriptions_build_payload_base(WC_Order $order)
    {
        return [
            'merchantId' => krepling_subscriptions_subscription_api_merchant_id(),
            'usage' => 'off_session',
            'source' => 'woocommerce_subscription',
            'woo' => krepling_subscriptions_build_woo_context($order),
        ];
    }
}

if (!function_exists('krepling_subscriptions_apple_pay_feature_enabled')) {
    function krepling_subscriptions_apple_pay_feature_enabled()
    {
        return function_exists('krepling_apple_pay_subscriptions_enabled') &&
            krepling_apple_pay_subscriptions_enabled();
    }
}

if (!function_exists('krepling_subscriptions_extract_apple_pay_payment_method')) {
    function krepling_subscriptions_extract_apple_pay_payment_method(array $payment)
    {
        $candidates = [
            $payment['token']['paymentMethod'] ?? null,
            $payment['paymentMethod'] ?? null,
            $payment['token']['paymentData']['paymentMethod'] ?? null,
            $payment['paymentData']['paymentMethod'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (
                is_array($candidate) &&
                (
                    !empty($candidate['network']) ||
                    !empty($candidate['displayName']) ||
                    !empty($candidate['type'])
                )
            ) {
                return $candidate;
            }
        }

        foreach ($payment as $value) {
            if (!is_array($value)) {
                continue;
            }

            $candidate = krepling_subscriptions_extract_apple_pay_payment_method($value);
            if (!empty($candidate)) {
                return $candidate;
            }
        }

        return [];
    }
}

if (!function_exists('krepling_subscriptions_build_apple_pay_card_snapshot')) {
    function krepling_subscriptions_build_apple_pay_card_snapshot(array $payment, array $baseMeta = [])
    {
        $paymentMethod = krepling_subscriptions_extract_apple_pay_payment_method($payment);
        $displayName = sanitize_text_field((string) ($paymentMethod['displayName'] ?? ''));
        $network = sanitize_text_field((string) ($paymentMethod['network'] ?? ''));
        $last4 = preg_replace('/\D+/', '', $displayName);
        $last4 = $last4 !== '' ? substr($last4, -4) : sanitize_text_field((string) ($baseMeta['card_last4'] ?? ''));
        $brand = $network !== ''
            ? krepling_subscriptions_normalize_card_type($network)
            : krepling_subscriptions_normalize_card_type((string) ($baseMeta['card_brand'] ?? $baseMeta['card_type'] ?? ''));
        $billingContact = isset($payment['billingContact']) && is_array($payment['billingContact'])
            ? $payment['billingContact']
            : [];
        $cardholderName = trim(
            implode(
                ' ',
                array_filter([
                    sanitize_text_field((string) ($billingContact['givenName'] ?? '')),
                    sanitize_text_field((string) ($billingContact['familyName'] ?? '')),
                ])
            )
        );

        return [
            'brand' => $brand,
            'card_type' => sanitize_key($network),
            'last4' => $last4,
            'expiryMonth' => sanitize_text_field((string) ($baseMeta['card_expiry_month'] ?? '')),
            'expiryYear' => sanitize_text_field((string) ($baseMeta['card_expiry_year'] ?? '')),
            'cardholderName' => $cardholderName !== ''
                ? $cardholderName
                : sanitize_text_field((string) ($baseMeta['card_name'] ?? '')),
            'maskedCard' => $last4 !== '' ? '**** **** **** ' . $last4 : sanitize_text_field((string) ($baseMeta['masked_card'] ?? '')),
        ];
    }
}

if (!function_exists('krepling_subscriptions_build_apple_pay_payload_fields')) {
    function krepling_subscriptions_build_apple_pay_payload_fields(
        WC_Order $order,
        array $payment,
        array $details = [],
        array $source = [],
        array $clientRecurringContext = []
    ) {
        $payment = json_decode(wp_json_encode($payment), true);
        $payment = is_array($payment) ? $payment : [];
        $details = function_exists('krepling_sanitize_apple_pay_details')
            ? krepling_sanitize_apple_pay_details($details)
            : [];

        $serverRecurringContext = function_exists('krepling_apple_pay_build_order_subscription_request_data')
            ? krepling_apple_pay_build_order_subscription_request_data($order, $source)
            : [];
        $clientRecurringContext = function_exists('krepling_sanitize_apple_pay_recurring_context')
            ? krepling_sanitize_apple_pay_recurring_context($clientRecurringContext)
            : [];
        $recurringContext = function_exists('krepling_apple_pay_merge_recurring_context')
            ? krepling_apple_pay_merge_recurring_context($serverRecurringContext, $clientRecurringContext)
            : array_merge($clientRecurringContext, $serverRecurringContext);

        if (empty($recurringContext['managementURL']) && function_exists('krepling_get_apple_pay_subscription_management_url')) {
            $recurringContext['managementURL'] = krepling_get_apple_pay_subscription_management_url();
        }

        $payload = [
            'paymentSourceType' => 'apple_pay',
            'applePayPayment' => $payment,
        ];

        if (!empty($recurringContext)) {
            $payload['applePayRecurringContext'] = $recurringContext;
        }

        if (function_exists('krepling_has_apple_pay_details') && krepling_has_apple_pay_details($details)) {
            $payload['applePayDetails'] = $details;
        }

        return $payload;
    }
}

if (!function_exists('krepling_subscriptions_card_snapshot_from_validated_card')) {
    function krepling_subscriptions_card_snapshot_from_validated_card(array $validatedCard)
    {
        [$expiryMonth, $expiryYear] = krepling_subscriptions_parse_expiry_parts((string) ($validatedCard['expiry'] ?? ''));
        // Hosted-fields cards carry only last4 (KRPL-564); 'number' is always empty.
        $last4 = substr(preg_replace('/\D+/', '', (string) ($validatedCard['last4'] ?? '')), -4);
        $brand = krepling_subscriptions_normalize_card_type((string) ($validatedCard['card_type'] ?? ''));

        return [
            'brand' => $brand,
            'card_type' => sanitize_key((string) ($validatedCard['card_type'] ?? '')),
            'last4' => $last4,
            'expiryMonth' => $expiryMonth,
            'expiryYear' => $expiryYear,
            'cardholderName' => sanitize_text_field((string) ($validatedCard['card_holder_name'] ?? '')),
            'maskedCard' => $last4 !== '' ? '**** **** **** ' . $last4 : '',
        ];
    }
}

if (!function_exists('krepling_subscriptions_card_snapshot_from_tokenized_meta')) {
    function krepling_subscriptions_card_snapshot_from_tokenized_meta(array $meta)
    {
        $brand = krepling_subscriptions_normalize_card_type((string) ($meta['card_brand'] ?? $meta['card_type'] ?? ''));
        $last4 = sanitize_text_field((string) ($meta['card_last4'] ?? ''));
        $expiryMonth = sanitize_text_field((string) ($meta['card_expiry_month'] ?? ''));
        $expiryYear = sanitize_text_field((string) ($meta['card_expiry_year'] ?? ''));

        return [
            'brand' => $brand,
            'card_type' => sanitize_key((string) ($meta['card_type'] ?? '')),
            'last4' => $last4,
            'expiryMonth' => $expiryMonth,
            'expiryYear' => $expiryYear,
            'cardholderName' => sanitize_text_field((string) ($meta['card_name'] ?? '')),
            'maskedCard' => $last4 !== '' ? '**** **** **** ' . $last4 : '',
            'paymentMethodId' => sanitize_text_field((string) ($meta['payment_method_id'] ?? '')),
        ];
    }
}

if (!function_exists('krepling_subscriptions_card_snapshot_from_payment_method')) {
    function krepling_subscriptions_card_snapshot_from_payment_method($paymentMethod)
    {
        $maskedCard = sanitize_text_field((string) ($paymentMethod->maskedCardNumber ?? ''));
        $last4 = preg_replace('/\D+/', '', $maskedCard);
        $last4 = $last4 !== '' ? substr($last4, -4) : '';
        $expiry = sanitize_text_field((string) ($paymentMethod->expiryDate ?? ''));
        [$expiryMonth, $expiryYear] = krepling_subscriptions_parse_expiry_parts($expiry);
        $brand = krepling_subscriptions_normalize_card_type((string) ($paymentMethod->cardType ?? ''));
        $identifiers = krepling_subscriptions_split_payment_identifier((string) ($paymentMethod->cardId ?? ''));
        $cardholderName = trim(
            implode(
                ' ',
                array_filter([
                    sanitize_text_field((string) ($paymentMethod->cardHolderFirstName ?? '')),
                    sanitize_text_field((string) ($paymentMethod->cardHolderLastName ?? '')),
                ])
            )
        );

        return [
            'brand' => $brand,
            'card_type' => sanitize_key((string) ($paymentMethod->cardType ?? '')),
            'last4' => $last4,
            'expiryMonth' => $expiryMonth,
            'expiryYear' => $expiryYear,
            'cardholderName' => $cardholderName,
            'maskedCard' => $last4 !== '' ? '**** **** **** ' . $last4 : '',
            'paymentMethodId' => $identifiers['payment_method_id'],
        ];
    }
}

if (!function_exists('krepling_subscriptions_card_snapshot_from_meta')) {
    function krepling_subscriptions_card_snapshot_from_meta(array $meta)
    {
        $brand = krepling_subscriptions_normalize_card_type((string) ($meta['card_brand'] ?? $meta['card_type'] ?? ''));
        $last4 = sanitize_text_field((string) ($meta['card_last4'] ?? ''));
        if ($last4 === '') {
            $last4 = krepling_subscriptions_card_last4((string) ($meta['masked_card'] ?? ''));
        }

        $expiryMonth = sanitize_text_field((string) ($meta['card_expiry_month'] ?? ''));
        $expiryYear = sanitize_text_field((string) ($meta['card_expiry_year'] ?? ''));
        if (($expiryMonth === '' || $expiryYear === '') && !empty($meta['card_expiry'])) {
            [$expiryMonth, $expiryYear] = krepling_subscriptions_parse_expiry_parts((string) $meta['card_expiry']);
        }

        return [
            'brand' => $brand,
            'card_type' => sanitize_key((string) ($meta['card_type'] ?? '')),
            'last4' => $last4,
            'expiryMonth' => $expiryMonth,
            'expiryYear' => $expiryYear,
            'cardholderName' => sanitize_text_field((string) ($meta['card_name'] ?? '')),
            'maskedCard' => sanitize_text_field((string) ($meta['masked_card'] ?? '')),
            'paymentMethodId' => sanitize_text_field((string) ($meta['payment_method_id'] ?? '')),
        ];
    }
}

if (!function_exists('krepling_subscriptions_build_renewal_payment_method_payload')) {
    function krepling_subscriptions_build_renewal_payment_method_payload(array $baseMeta, array $cardSnapshot = [])
    {
        $metaSnapshot = krepling_subscriptions_card_snapshot_from_meta($baseMeta);
        $paymentMethod = array_merge($metaSnapshot, $cardSnapshot);
        $paymentMethodId = sanitize_text_field((string) ($baseMeta['payment_method_id'] ?? ''));
        $cardType = sanitize_key((string) ($paymentMethod['card_type'] ?? $metaSnapshot['card_type'] ?? ''));
        $maskedCard = sanitize_text_field((string) ($paymentMethod['maskedCard'] ?? $metaSnapshot['maskedCard'] ?? ''));

        if ($paymentMethodId !== '') {
            $paymentMethod['paymentMethodId'] = $paymentMethodId;
        }

        if ($cardType !== '') {
            $paymentMethod['cardType'] = $cardType;
        }

        if ($maskedCard !== '') {
            $paymentMethod['maskedCardNumber'] = $maskedCard;
        }

        return array_filter($paymentMethod, static function ($value) {
            return $value !== '' && $value !== null;
        });
    }
}

if (!function_exists('krepling_subscriptions_extract_customer_id')) {
    function krepling_subscriptions_extract_customer_id($response)
    {
        return sanitize_text_field((string) krepling_subscriptions_extract_response_field(
            $response,
            ['customerId', 'CustomerId'],
            ''
        ));
    }
}

if (!function_exists('krepling_subscriptions_extract_payment_method_id')) {
    function krepling_subscriptions_extract_payment_method_id($response)
    {
        return sanitize_text_field((string) krepling_subscriptions_extract_response_field(
            $response,
            ['paymentMethodId', 'PaymentMethodId'],
            ''
        ));
    }
}

if (!function_exists('krepling_subscriptions_extract_network_transaction_id')) {
    function krepling_subscriptions_extract_network_transaction_id($response)
    {
        return sanitize_text_field((string) krepling_subscriptions_extract_response_field(
            $response,
            ['networkTransactionId', 'NetworkTransactionId'],
            ''
        ));
    }
}

if (!function_exists('krepling_subscriptions_assert_tokenized_change_payment_response_matches_request')) {
    function krepling_subscriptions_assert_tokenized_change_payment_response_matches_request(
        WC_Order $order,
        $response,
        array $expectedMeta,
        array $cardSnapshot = [],
        array $previousMeta = []
    ) {
        $expectedPaymentMethodId = sanitize_text_field((string) ($expectedMeta['payment_method_id'] ?? ''));
        $responsePaymentMethodId = krepling_subscriptions_extract_payment_method_id($response);
        $expectedBrand = krepling_subscriptions_normalize_card_type((string) ($cardSnapshot['brand'] ?? $expectedMeta['card_brand'] ?? $expectedMeta['card_type'] ?? ''));
        $expectedLast4 = sanitize_text_field((string) ($cardSnapshot['last4'] ?? $expectedMeta['card_last4'] ?? ''));

        $responseCard = [];
        if (is_array($response) && isset($response['card']) && is_array($response['card'])) {
            $responseCard = $response['card'];
        } elseif (is_object($response) && isset($response->card) && is_array($response->card)) {
            $responseCard = $response->card;
        }

        $responseBrand = krepling_subscriptions_normalize_card_type((string) ($responseCard['brand'] ?? ''));
        $responseLast4 = sanitize_text_field((string) ($responseCard['last4'] ?? ''));
        $previousCard = krepling_subscriptions_card_snapshot_from_meta($previousMeta);
        $previousBrand = krepling_subscriptions_normalize_card_type((string) ($previousCard['brand'] ?? ''));
        $previousLast4 = sanitize_text_field((string) ($previousCard['last4'] ?? ''));
        $usedNewPaymentMethodId = !empty($response['_request_summary']['has_new_payment_method_id']);
        $responseMatchesPreviousCard = $previousLast4 !== '' &&
            $responseLast4 !== '' &&
            hash_equals($previousLast4, $responseLast4) &&
            $previousBrand !== '' &&
            $responseBrand !== '' &&
            hash_equals($previousBrand, $responseBrand);
        $responseMatchesExpectedCard = $expectedLast4 !== '' &&
            $responseLast4 !== '' &&
            hash_equals($expectedLast4, $responseLast4) &&
            $expectedBrand !== '' &&
            $responseBrand !== '' &&
            hash_equals($expectedBrand, $responseBrand);

        if ($usedNewPaymentMethodId) {
            if ($responseMatchesExpectedCard) {
                return;
            }

            if (!$responseMatchesPreviousCard && ($responseLast4 !== '' || $responseBrand !== '')) {
                return;
            }
        }

        $paymentMethodMismatch = $expectedPaymentMethodId !== '' &&
            $responsePaymentMethodId !== '' &&
            !hash_equals($expectedPaymentMethodId, $responsePaymentMethodId);
        $cardMismatch = $expectedLast4 !== '' &&
            $responseLast4 !== '' &&
            !hash_equals($expectedLast4, $responseLast4);
        $brandMismatch = $expectedBrand !== '' &&
            $responseBrand !== '' &&
            !hash_equals($expectedBrand, $responseBrand);

        if (!$paymentMethodMismatch && !$cardMismatch && !$brandMismatch) {
            return;
        }

        krepling_subscriptions_debug_log('payment_method_change.tokenized_response_mismatch', [
            'order_id' => $order->get_id(),
            'endpoint' => sanitize_text_field((string) ($response['_endpoint'] ?? '')),
            'expected_payment_method_id' => krepling_subscriptions_debug_identifier_summary($expectedPaymentMethodId),
            'response_payment_method_id' => krepling_subscriptions_debug_identifier_summary($responsePaymentMethodId),
            'expected_card' => [
                'brand' => $expectedBrand,
                'last4' => $expectedLast4,
            ],
            'response_card' => [
                'brand' => $responseBrand,
                'last4' => $responseLast4,
            ],
            'previous_card' => [
                'brand' => $previousBrand,
                'last4' => $previousLast4,
            ],
        ]);

        throw new Exception(esc_html__('The payment service kept the existing subscription card instead of the new card. The subscription payment method was not updated.', 'krepling-pay-for-woocommerce'));
    }
}

if (!function_exists('krepling_subscriptions_normalize_api_response')) {
    function krepling_subscriptions_normalize_api_response($endpoint, $statusCode, array $decoded)
    {
        $normalized = isset($decoded['data']) && is_array($decoded['data'])
            ? $decoded['data']
            : $decoded;

        if (!isset($normalized['status']) && isset($decoded['status'])) {
            $normalized['status'] = $decoded['status'];
        }

        if (!isset($normalized['message']) && isset($decoded['message'])) {
            $normalized['message'] = $decoded['message'];
        }

        if (!isset($normalized['detail']) && isset($decoded['detail'])) {
            $normalized['detail'] = $decoded['detail'];
        }

        if (!isset($normalized['status'])) {
            if (!empty($normalized['success']) || !empty($decoded['success'])) {
                $normalized['status'] = 1;
            } elseif ($statusCode >= 200 && $statusCode < 300 && empty($normalized['detail'])) {
                $normalized['status'] = 1;
            } else {
                $normalized['status'] = 0;
            }
        }

        if (empty($normalized['message'])) {
            $normalized['message'] = krepling_subscriptions_response_detail_message(
                $normalized['detail'] ?? ($decoded['detail'] ?? '')
            );
        }

        if (empty($normalized['message']) && (int) $normalized['status'] !== 1) {
            $normalized['message'] = 'Krepling subscription request failed.';
        }

        $normalized['_http_status'] = (int) $statusCode;
        $normalized['_endpoint'] = (string) $endpoint;

        return $normalized;
    }
}

if (!function_exists('krepling_subscriptions_build_api_request_summary')) {
    function krepling_subscriptions_build_api_request_summary($endpoint, array $payload)
    {
        $customer = isset($payload['customer']) && is_array($payload['customer']) ? $payload['customer'] : [];
        $paymentMethod = isset($payload['paymentMethod']) && is_array($payload['paymentMethod']) ? $payload['paymentMethod'] : [];
        $newPaymentMethod = isset($payload['newPaymentMethod']) && is_array($payload['newPaymentMethod']) ? $payload['newPaymentMethod'] : [];
        $newPaymentMethodId = sanitize_text_field((string) ($payload['newPaymentMethodId'] ?? ''));
        $billingAddress = isset($payload['billingAddress']) && is_array($payload['billingAddress']) ? $payload['billingAddress'] : [];
        $customerBillingAddress = isset($customer['billingAddress']) && is_array($customer['billingAddress'])
            ? $customer['billingAddress']
            : [];
        $woo = isset($payload['woo']) && is_array($payload['woo']) ? $payload['woo'] : [];

        return [
            'endpoint' => sanitize_text_field((string) $endpoint),
            'has_customer_id' => !empty($payload['customerId']),
            'has_payment_method_id' => !empty($payload['paymentMethodId']),
            'has_payment_method' => !empty($paymentMethod),
            'has_new_payment_method' => !empty($newPaymentMethod) || $newPaymentMethodId !== '',
            'has_new_payment_method_id' => $newPaymentMethodId !== '',
            'has_billing_address' => !empty($billingAddress) || !empty($customerBillingAddress),
            'customer_keys' => array_map('sanitize_key', array_keys($customer)),
            'payment_method_keys' => array_map('sanitize_key', array_keys($paymentMethod)),
            'new_payment_method_keys' => array_values(array_unique(array_merge(
                array_map('sanitize_key', array_keys($newPaymentMethod)),
                $newPaymentMethodId !== '' ? ['newpaymentmethodid'] : []
            ))),
            'billing_address_keys' => array_map(
                'sanitize_key',
                array_keys(!empty($billingAddress) ? $billingAddress : $customerBillingAddress)
            ),
            'woo_keys' => array_map('sanitize_key', array_keys($woo)),
        ];
    }
}

if (!function_exists('krepling_subscriptions_extract_api_request_id')) {
    function krepling_subscriptions_extract_api_request_id($headers)
    {
        if (!is_object($headers) && !is_array($headers)) {
            return '';
        }

        foreach (['x-request-id', 'request-id', 'x-correlation-id', 'correlation-id', 'trace-id', 'x-trace-id'] as $key) {
            $value = wp_remote_retrieve_header(['headers' => $headers], $key);
            $value = is_scalar($value) ? trim((string) $value) : '';

            if ($value !== '') {
                return sanitize_text_field($value);
            }
        }

        return '';
    }
}

if (!function_exists('krepling_subscriptions_sanitize_api_failure_body')) {
    function krepling_subscriptions_sanitize_api_failure_body($body, $limit = 260)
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

if (!function_exists('krepling_subscriptions_subscription_api_request')) {
    function krepling_subscriptions_subscription_api_request($endpoint, array $payload)
    {
        krepling_subscriptions_clear_last_api_failure();

        if (!function_exists('krepling_services_json_request')) {
            return new WP_Error(
                'krepling_subscription_api_unavailable',
                'The Krepling services transport is unavailable.'
            );
        }

        $baseUrl = function_exists('krepling_services_get_base')
            ? rtrim((string) krepling_services_get_base(), '/')
            : '';
        $requestUrl = $baseUrl !== ''
            ? $baseUrl . '/' . ltrim((string) $endpoint, '/')
            : (string) $endpoint;

        krepling_subscriptions_debug_log('subscription_api.request', [
            'endpoint' => $endpoint,
            'payload' => $payload,
        ]);

        // TODO: remove verbose subscription API transport logging after the staging subscription integration is stable.
        krepling_subscriptions_transport_debug_log('subscription_api.transport_request', [
            'method' => 'POST',
            'url' => $requestUrl,
            'endpoint' => $endpoint,
            'request_summary' => krepling_subscriptions_build_api_request_summary($endpoint, $payload),
            'payload' => $payload,
        ]);

        krepling_subscriptions_emit_transport_debug_event('before_request', [
            'method' => 'POST',
            'url' => $requestUrl,
            'endpoint' => $endpoint,
            'request_summary' => krepling_subscriptions_build_api_request_summary($endpoint, $payload),
            'payload' => $payload,
        ]);

        $response = krepling_services_json_request('POST', $endpoint, $payload, true);

        if (is_wp_error($response)) {
            krepling_subscriptions_debug_log('subscription_api.wp_error', [
                'endpoint' => $endpoint,
                'code' => $response->get_error_code(),
                'message' => $response->get_error_message(),
                'data' => $response->get_error_data(),
            ]);

            // TODO: remove verbose subscription API transport logging after the staging subscription integration is stable.
            krepling_subscriptions_transport_debug_log('subscription_api.transport_error', [
                'method' => 'POST',
                'url' => $requestUrl,
                'endpoint' => $endpoint,
                'request_summary' => krepling_subscriptions_build_api_request_summary($endpoint, $payload),
                'payload' => $payload,
                'wp_error_code' => $response->get_error_code(),
                'wp_error_message' => $response->get_error_message(),
                'wp_error_data' => $response->get_error_data(),
            ]);

            krepling_subscriptions_emit_transport_debug_event('wp_error', [
                'method' => 'POST',
                'url' => $requestUrl,
                'endpoint' => $endpoint,
                'request_summary' => krepling_subscriptions_build_api_request_summary($endpoint, $payload),
                'payload' => $payload,
                'wp_error_code' => $response->get_error_code(),
                'wp_error_message' => $response->get_error_message(),
                'wp_error_data' => $response->get_error_data(),
            ]);

            return $response;
        }

        $statusCode = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $headers = wp_remote_retrieve_headers($response);
        $requestId = krepling_subscriptions_extract_api_request_id($headers);
        $rawBodyExcerpt = krepling_subscriptions_sanitize_api_failure_body($body);
        $debugBody = krepling_subscriptions_debug_http_body($body);
        $debugHeaders = krepling_subscriptions_extract_api_response_headers($headers);
        $decoded = json_decode($body, true);

        // TODO: remove verbose subscription API transport logging after the staging subscription integration is stable.
        krepling_subscriptions_transport_debug_log('subscription_api.transport_response', [
            'method' => 'POST',
            'url' => $requestUrl,
            'endpoint' => $endpoint,
            'http_status' => $statusCode,
            'request_id' => $requestId,
            'headers' => $debugHeaders,
            'raw_body' => $debugBody,
        ]);

        krepling_subscriptions_emit_transport_debug_event('after_response', [
            'method' => 'POST',
            'url' => $requestUrl,
            'endpoint' => $endpoint,
            'request_summary' => krepling_subscriptions_build_api_request_summary($endpoint, $payload),
            'payload' => $payload,
            'http_status' => $statusCode,
            'request_id' => $requestId,
            'headers' => $headers,
            'raw_body' => $body,
        ]);

        if (!is_array($decoded)) {
            krepling_subscriptions_debug_log('subscription_api.invalid_body', [
                'endpoint' => $endpoint,
                'http_status' => $statusCode,
                'request_id' => $requestId,
                'body' => $body,
            ]);

            return new WP_Error(
                'krepling_subscription_api_invalid_response',
                'Invalid response from Krepling subscription service.',
                [
                    'endpoint' => $endpoint,
                    'http_status' => $statusCode,
                    'request_id' => $requestId,
                    'raw_body' => $rawBodyExcerpt,
                    'body' => $body,
                ]
            );
        }

        $normalized = krepling_subscriptions_normalize_api_response($endpoint, $statusCode, $decoded);
        $normalized['_request_summary'] = krepling_subscriptions_build_api_request_summary($endpoint, $payload);
        $normalized['_request_id'] = $requestId;
        $normalized['_raw_body_excerpt'] = $rawBodyExcerpt;

        krepling_subscriptions_debug_log('subscription_api.response', [
            'endpoint' => $endpoint,
            'http_status' => $statusCode,
            'request_id' => $requestId,
            'body' => $normalized,
        ]);

        return $normalized;
    }
}

if (!function_exists('krepling_subscriptions_assert_subscription_api_success')) {
    function krepling_subscriptions_assert_subscription_api_success($response, $defaultMessage)
    {
        if (is_wp_error($response)) {
            $errorData = $response->get_error_data();
            krepling_subscriptions_set_last_api_failure([
                'message' => $response->get_error_message(),
                'detail' => $errorData,
                'error_code' => $response->get_error_code(),
                'http_status' => absint($errorData['http_status'] ?? $errorData['status'] ?? 0),
                'endpoint' => sanitize_text_field((string) ($errorData['endpoint'] ?? '')),
                'request_id' => sanitize_text_field((string) ($errorData['request_id'] ?? '')),
                'raw_body' => krepling_subscriptions_sanitize_api_failure_body($errorData['raw_body'] ?? $errorData['body'] ?? ''),
            ]);
            throw new Exception(esc_html(wp_strip_all_tags((string) $response->get_error_message())));
        }

        if (krepling_subscriptions_extract_response_status($response) !== 1) {
            $message = krepling_subscriptions_extract_response_message($response, $defaultMessage);
            krepling_subscriptions_set_last_api_failure([
                'message' => $message,
                'detail' => $response['detail'] ?? '',
                'error_code' => 'krepling_subscription_api_error',
                'http_status' => absint($response['_http_status'] ?? 0),
                'endpoint' => sanitize_text_field((string) ($response['_endpoint'] ?? '')),
                'request_id' => sanitize_text_field((string) ($response['_request_id'] ?? '')),
                'raw_body' => krepling_subscriptions_sanitize_api_failure_body($response['_raw_body_excerpt'] ?? ''),
                'request_summary' => is_array($response['_request_summary'] ?? null) ? $response['_request_summary'] : [],
            ]);
            throw new Exception(esc_html(wp_strip_all_tags((string) $message)));
        }

        krepling_subscriptions_clear_last_api_failure();
    }
}

if (!function_exists('krepling_subscriptions_subscription_api_response_to_meta')) {
    function krepling_subscriptions_subscription_api_response_to_meta(
        WC_Order $order,
        $response,
        array $baseMeta,
        array $cardSnapshot = []
    ) {
        $responseCard = [];
        if (is_array($response) && isset($response['card']) && is_array($response['card'])) {
            $responseCard = $response['card'];
        } elseif (is_object($response) && isset($response->card) && is_array($response->card)) {
            $responseCard = $response->card;
        }

        $isApplePaySource = sanitize_key((string) ($baseMeta['payment_source'] ?? '')) === 'apple_pay';
        $responseBrand = sanitize_text_field((string) ($responseCard['brand'] ?? ''));
        $snapshotBrand = sanitize_text_field((string) ($cardSnapshot['brand'] ?? ''));
        $responseLast4 = sanitize_text_field((string) ($responseCard['last4'] ?? ''));
        $snapshotLast4 = sanitize_text_field((string) ($cardSnapshot['last4'] ?? ''));

        if (
            $isApplePaySource &&
            $snapshotBrand !== '' &&
            $snapshotLast4 !== '' &&
            (
                ($responseBrand !== '' && !hash_equals(
                    krepling_subscriptions_normalize_card_type($responseBrand),
                    krepling_subscriptions_normalize_card_type($snapshotBrand)
                )) ||
                ($responseLast4 !== '' && !hash_equals($responseLast4, $snapshotLast4))
            )
        ) {
            krepling_subscriptions_debug_log('apple_pay.card_snapshot_preferred', [
                'order_id' => $order->get_id(),
                'endpoint' => sanitize_text_field((string) ($response['_endpoint'] ?? '')),
                'response_card' => [
                    'brand' => $responseBrand,
                    'last4' => $responseLast4,
                ],
                'snapshot_card' => [
                    'brand' => $snapshotBrand,
                    'last4' => $snapshotLast4,
                ],
            ]);
        }

        $brandSource = $isApplePaySource
            ? ($snapshotBrand !== '' ? $snapshotBrand : ($responseBrand !== '' ? $responseBrand : (string) ($baseMeta['card_brand'] ?? $baseMeta['card_type'] ?? '')))
            : (string) ($responseCard['brand'] ?? $cardSnapshot['brand'] ?? $baseMeta['card_brand'] ?? $baseMeta['card_type'] ?? '');
        $brand = krepling_subscriptions_normalize_card_type($brandSource);

        $last4 = $isApplePaySource
            ? ($snapshotLast4 !== '' ? $snapshotLast4 : ($responseLast4 !== '' ? $responseLast4 : sanitize_text_field((string) ($baseMeta['card_last4'] ?? ''))))
            : sanitize_text_field((string) ($responseCard['last4'] ?? $cardSnapshot['last4'] ?? $baseMeta['card_last4'] ?? ''));
        if ($last4 === '' && !empty($baseMeta['masked_card'])) {
            $last4 = krepling_subscriptions_card_last4((string) $baseMeta['masked_card']);
        }

        $expiryMonth = sanitize_text_field((string) ($responseCard['expiryMonth'] ?? $cardSnapshot['expiryMonth'] ?? $baseMeta['card_expiry_month'] ?? ''));
        $expiryYear = sanitize_text_field((string) ($responseCard['expiryYear'] ?? $cardSnapshot['expiryYear'] ?? $baseMeta['card_expiry_year'] ?? ''));
        if (($expiryMonth === '' || $expiryYear === '') && !empty($baseMeta['card_expiry'])) {
            [$expiryMonth, $expiryYear] = krepling_subscriptions_parse_expiry_parts((string) $baseMeta['card_expiry']);
        }

        $paymentMethodId = krepling_subscriptions_extract_payment_method_id($response);
        if ($paymentMethodId === '') {
            $paymentMethodId = sanitize_text_field((string) ($baseMeta['payment_method_id'] ?? ''));
        }
        $paymentMethodId = krepling_subscriptions_is_payment_method_id($paymentMethodId)
            ? $paymentMethodId
            : '';

        $cardId = krepling_subscriptions_extract_card_id($response);
        if ($cardId === '') {
            $cardId = sanitize_text_field((string) ($baseMeta['card_id'] ?? ''));
        }
        if (krepling_subscriptions_is_payment_method_id($cardId) && $paymentMethodId !== '') {
            $cardId = '';
        }

        $existingCustomerId = krepling_subscriptions_ensure_customer_id($baseMeta, $order);
        $customerId = krepling_subscriptions_extract_customer_id($response);
        if ($customerId === '' && krepling_subscriptions_is_kpm_token($paymentMethodId)) {
            $customerId = $paymentMethodId;
        }
        if ($customerId === '') {
            $customerId = $existingCustomerId;
        }

        $maskedCard = $isApplePaySource
            ? sanitize_text_field((string) ($cardSnapshot['maskedCard'] ?? $baseMeta['masked_card'] ?? ''))
            : sanitize_text_field((string) ($baseMeta['masked_card'] ?? $cardSnapshot['maskedCard'] ?? ''));
        if ($maskedCard === '' && $last4 !== '') {
            $maskedCard = '**** **** **** ' . $last4;
        }

        $cardExpiry = sanitize_text_field((string) ($baseMeta['card_expiry'] ?? ''));
        if ($cardExpiry === '' && $expiryMonth !== '' && $expiryYear !== '') {
            $cardExpiry = sprintf('%02d/%02d', absint($expiryMonth), absint(substr($expiryYear, -2)));
        }

        // TODO: remove subscription response/meta debug logging after the UUID token migration is stable.
        krepling_subscriptions_debug_log('subscription_api.response_meta', [
            'order_id' => $order->get_id(),
            'endpoint' => sanitize_text_field((string) ($response['_endpoint'] ?? '')),
            'http_status' => absint($response['_http_status'] ?? 0),
            'response_customer_id' => !empty($customerId) ? 'yes' : 'no',
            'response_payment_method_id' => krepling_subscriptions_debug_identifier_summary($paymentMethodId),
            'response_card_id' => krepling_subscriptions_debug_identifier_summary($cardId),
            'base_meta' => krepling_subscriptions_debug_meta_summary($baseMeta),
        ]);

        $initialTransactionId = sanitize_text_field((string) krepling_subscriptions_extract_response_field(
            $response,
            ['initialTransactionId', 'InitialTransactionId', 'transactionId', 'TransactionId'],
            ''
        ));
        if ($initialTransactionId === '') {
            $initialTransactionId = sanitize_text_field((string) ($baseMeta['initial_transaction_id'] ?? ''));
        }

        return array_merge($baseMeta, [
            'email' => !empty($baseMeta['email']) ? sanitize_email((string) $baseMeta['email']) : krepling_subscriptions_order_email($order),
            'user_id' => absint($baseMeta['user_id'] ?? $order->get_customer_id()),
            'customer_id' => $customerId,
            'payment_method_id' => $paymentMethodId,
            'card_id' => $cardId,
            'card_type' => sanitize_key((string) ($cardSnapshot['card_type'] ?? $baseMeta['card_type'] ?? '')),
            'card_brand' => $brand,
            'card_expiry' => $cardExpiry,
            'card_expiry_month' => $expiryMonth,
            'card_expiry_year' => $expiryYear,
            'card_name' => $isApplePaySource
                ? sanitize_text_field((string) ($cardSnapshot['cardholderName'] ?? $baseMeta['card_name'] ?? ''))
                : sanitize_text_field((string) ($baseMeta['card_name'] ?? $cardSnapshot['cardholderName'] ?? '')),
            'masked_card' => $maskedCard,
            'card_last4' => $last4,
            'initial_transaction_id' => $initialTransactionId,
            'network_transaction_id' => krepling_subscriptions_extract_network_transaction_id($response) ?: sanitize_text_field((string) ($baseMeta['network_transaction_id'] ?? '')),
            'secret' => '',
            'token' => '',
        ]);
    }
}
