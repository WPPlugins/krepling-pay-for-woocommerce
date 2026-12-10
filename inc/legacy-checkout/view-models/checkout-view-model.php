<?php
defined('ABSPATH') || exit;

if (!function_exists('krepling_new_legacy_checkout_theme_value')) {
    function krepling_new_legacy_checkout_theme_value(array $settings, $key, $fallback)
    {
        $color = !empty($settings[$key]) ? sanitize_hex_color($settings[$key]) : '';

        return $color ?: $fallback;
    }
}

if (!function_exists('krepling_new_legacy_checkout_saved_payment_methods')) {
    function krepling_new_legacy_checkout_saved_payment_methods($userDetail)
    {
        $paymentMethods = function_exists('krepling_get_distinct_saved_payment_methods')
            ? krepling_get_distinct_saved_payment_methods($userDetail, 'legacy_checkout_rebuild')
            : [];
        $customerId = function_exists('krepling_authenticated_customer_id_from_user_detail')
            ? sanitize_text_field((string) krepling_authenticated_customer_id_from_user_detail($userDetail))
            : '';
        $sessionAuthContext = function_exists('krepling_new_legacy_checkout_authenticated_session_context')
            ? krepling_new_legacy_checkout_authenticated_session_context()
            : [];
        $sessionCustomerId = sanitize_text_field((string) ($sessionAuthContext['customer_id'] ?? ''));

        if (empty($paymentMethods)) {
            return [];
        }

        return array_values(array_filter(array_map(static function ($paymentMethod) use ($customerId, $sessionCustomerId) {
            if (!is_object($paymentMethod)) {
                return null;
            }

            $cardHolderName = trim(implode(' ', array_filter([
                sanitize_text_field((string) ($paymentMethod->cardHolderFirstName ?? '')),
                sanitize_text_field((string) ($paymentMethod->cardHolderLastName ?? '')),
            ])));
            $maskedCardNumber = preg_replace('/\D+/', '', (string) ($paymentMethod->maskedCardNumber ?? ''));
            $last4 = substr($maskedCardNumber, -4);
            $paymentMethodId = sanitize_text_field((string) ($paymentMethod->paymentMethodId ?? ''));
            $savedMethodCustomerId = sanitize_text_field((string) ($paymentMethod->customerId ?? ''));

            if (
                $paymentMethodId === '' &&
                function_exists('krepling_subscriptions_split_payment_identifier')
            ) {
                $identifiers = krepling_subscriptions_split_payment_identifier((string) ($paymentMethod->cardId ?? ''));
                $paymentMethodId = sanitize_text_field((string) ($identifiers['payment_method_id'] ?? ''));
            }

            if ($savedMethodCustomerId === '' && $customerId !== '') {
                $savedMethodCustomerId = $customerId;
            }

            if ($savedMethodCustomerId === '' && $sessionCustomerId !== '') {
                $savedMethodCustomerId = $sessionCustomerId;
            }

            if (
                $savedMethodCustomerId === '' &&
                $paymentMethodId !== '' &&
                function_exists('krepling_subscriptions_is_kpm_token') &&
                krepling_subscriptions_is_kpm_token($paymentMethodId)
            ) {
                $savedMethodCustomerId = $paymentMethodId;
            }

            if ($cardHolderName === '') {
                $cardHolderName = __('Saved card', 'krepling-pay-for-woocommerce');
            }

            $maskedCardDisplay = __('Saved card', 'krepling-pay-for-woocommerce');
            if ($last4 !== '') {
                /* translators: %s: last four digits of the saved card number. */
                $maskedCardDisplay = sprintf(__('Ending in %s', 'krepling-pay-for-woocommerce'), $last4);
            }

            return [
                'card_id' => sanitize_text_field((string) ($paymentMethod->cardId ?? '')),
                'card_type' => sanitize_key((string) ($paymentMethod->cardType ?? '')),
                'card_holder_name' => $cardHolderName,
                'expiry_date' => sanitize_text_field((string) ($paymentMethod->expiryDate ?? '')),
                'last4' => $last4,
                'masked_card_display' => $maskedCardDisplay,
                'supports_saved_method_charge' => $savedMethodCustomerId !== '' && $paymentMethodId !== '',
                'is_default' => !empty($paymentMethod->isSetdefaultCard),
                'is_new_card' => !empty($paymentMethod->isNewCard),
            ];
        }, $paymentMethods)));
    }
}

if (!function_exists('krepling_new_legacy_checkout_saved_addresses')) {
    function krepling_new_legacy_checkout_saved_addresses($userDetail)
    {
        if (
            !is_object($userDetail) ||
            !isset($userDetail->userVM) ||
            !is_object($userDetail->userVM) ||
            !isset($userDetail->userVM->checkoutAddress) ||
            !is_array($userDetail->userVM->checkoutAddress)
        ) {
            return [];
        }

        return array_values(array_filter(array_map(static function ($address) {
            $addressId = isset($address->id) ? absint($address->id) : 0;
            $shippingLine1 = sanitize_text_field((string) ($address->streetAddress1 ?? ''));
            $shippingLine2 = sanitize_text_field((string) ($address->streetAddress2 ?? ''));
            $shippingCity = sanitize_text_field((string) ($address->city ?? ''));
            $shippingState = sanitize_text_field((string) ($address->state ?? ''));
            $shippingCountry = sanitize_text_field((string) ($address->country ?? ''));
            $shippingZip = sanitize_text_field((string) ($address->zipCode ?? ''));
            $billingLine1 = sanitize_text_field((string) ($address->billingAddress1 ?? ''));
            $billingLine2 = sanitize_text_field((string) ($address->billingAddress2 ?? ''));
            $billingCity = sanitize_text_field((string) ($address->billingCity ?? ''));
            $billingState = sanitize_text_field((string) ($address->billingState ?? ''));
            $billingCountry = sanitize_text_field((string) ($address->billingCountry ?? ''));
            $billingZip = sanitize_text_field((string) ($address->billingZip ?? ''));
            $label = trim($shippingLine1 . ' ' . $shippingLine2);

            if ($addressId < 1 || $shippingLine1 === '') {
                return null;
            }

            return [
                'id' => $addressId,
                'is_default' => !empty($address->isDefault),
                'is_new' => !empty($address->isNewAddress),
                'label' => $label !== '' ? $label : __('Saved address', 'krepling-pay-for-woocommerce'),
                'shipping' => [
                    'line1' => $shippingLine1,
                    'line2' => $shippingLine2,
                    'city' => $shippingCity,
                    'state' => $shippingState,
                    'country' => $shippingCountry,
                    'zip' => $shippingZip,
                ],
                'billing' => [
                    'line1' => $billingLine1,
                    'line2' => $billingLine2,
                    'city' => $billingCity,
                    'state' => $billingState,
                    'country' => $billingCountry,
                    'zip' => $billingZip,
                ],
            ];
        }, $userDetail->userVM->checkoutAddress)));
    }
}

if (!function_exists('krepling_new_legacy_checkout_store_account_emails')) {
    /**
     * Email addresses of the shopper's own store (WordPress / WooCommerce) account
     * while they are signed in to the store: the account email and the account's
     * saved billing email (KRPL-783). The checkout panel prefills the first one and,
     * when no Krepling account matches it, lets the signed-in customer pay with their
     * store account instead of asking them to create a Krepling account. Nothing is
     * trusted from these: the payment runs like a guest payment.
     *
     * @return string[] lower-case, unique, valid emails ([] when signed out)
     */
    function krepling_new_legacy_checkout_store_account_emails()
    {
        if (!function_exists('is_user_logged_in') || !is_user_logged_in() || !function_exists('wp_get_current_user')) {
            return [];
        }

        $user = wp_get_current_user();
        if (!is_object($user) || empty($user->ID)) {
            return [];
        }

        $candidates = [(string) $user->user_email];
        if (function_exists('get_user_meta')) {
            $candidates[] = (string) get_user_meta($user->ID, 'billing_email', true);
        }

        $emails = [];
        foreach ($candidates as $candidate) {
            $email = strtolower(trim(sanitize_email($candidate)));
            if ($email !== '' && is_email($email) && !in_array($email, $emails, true)) {
                $emails[] = $email;
            }
        }

        return $emails;
    }
}

if (!function_exists('krepling_new_legacy_checkout_account_identifiers')) {
    function krepling_new_legacy_checkout_account_identifiers($userDetail)
    {
        $userVm = (
            is_object($userDetail) &&
            isset($userDetail->userVM) &&
            is_object($userDetail->userVM)
        ) ? $userDetail->userVM : (object) array();
        $accountUserId = function_exists('krepling_new_legacy_checkout_extract_user_id_from_payload')
            ? absint(krepling_new_legacy_checkout_extract_user_id_from_payload($userDetail))
            : absint($userVm->userId ?? 0);
        $sessionUserId = function_exists('krepling_wc_session_user_id')
            ? absint(krepling_wc_session_user_id())
            : $accountUserId;
        $nativeUserId = function_exists('krepling_authenticated_native_user_id_from_user_detail')
            ? sanitize_text_field((string) krepling_authenticated_native_user_id_from_user_detail($userDetail))
            : sanitize_text_field((string) ($userVm->nativeUserId ?? ''));
        $customerId = function_exists('krepling_authenticated_customer_id_from_user_detail')
            ? sanitize_text_field((string) krepling_authenticated_customer_id_from_user_detail($userDetail))
            : sanitize_text_field((string) ($userVm->customerId ?? ''));
        $effectiveAccountId = function_exists('krepling_checkout_account_identifier')
            ? sanitize_text_field((string) krepling_checkout_account_identifier(
                $accountUserId > 0 ? $accountUserId : $sessionUserId,
                $nativeUserId
            ))
            : (($accountUserId > 0 ? $accountUserId : $sessionUserId) > 0
                ? (string) ($accountUserId > 0 ? $accountUserId : $sessionUserId)
                : $nativeUserId);

        if ($effectiveAccountId === '' && $customerId !== '') {
            $effectiveAccountId = $customerId;
        }

        return [
            'user_id' => $accountUserId > 0 ? $accountUserId : $sessionUserId,
            'session_user_id' => $sessionUserId,
            'native_user_id' => $nativeUserId,
            'customer_id' => $customerId,
            'effective_account_id' => $effectiveAccountId,
        ];
    }
}

if (!function_exists('krepling_new_legacy_checkout_account_summary')) {
    function krepling_new_legacy_checkout_account_summary($userDetail, array $savedPaymentMethods, array $savedAddresses, $loginEmail = '')
    {
        if (!is_object($userDetail)) {
            return [];
        }

        $userVm = (isset($userDetail->userVM) && is_object($userDetail->userVM))
            ? $userDetail->userVM
            : (object) array();
        $accountIdentifiers = function_exists('krepling_new_legacy_checkout_account_identifiers')
            ? krepling_new_legacy_checkout_account_identifiers($userDetail)
            : [
                'user_id' => 0,
                'session_user_id' => 0,
                'native_user_id' => '',
                'customer_id' => '',
                'effective_account_id' => '',
            ];
        $fullName = trim((string) ($userVm->fullName ?? ''));
        $email = sanitize_email((string) ($userVm->email ?? ''));
        $phone = preg_replace('/\D+/', '', (string) ($userVm->phone ?? ''));
        $countryCode = sanitize_text_field((string) ($userVm->countryCode ?? ''));
        $preferredChannel = '';
        $phoneDisplay = '';

        if ($countryCode !== '') {
            $countryCode = ltrim($countryCode, '+');
            $countryCode = '+' . $countryCode;
        }

        if ($countryCode !== '' && $phone !== '') {
            $phoneDisplay = trim($countryCode . ' ' . $phone);
        } elseif ($phone !== '') {
            $phoneDisplay = $phone;
        }

        if (!empty($userVm->phoneSetDefault)) {
            $preferredChannel = __('SMS', 'krepling-pay-for-woocommerce');
        } elseif (!empty($userVm->emailSetDefault)) {
            $preferredChannel = __('Email', 'krepling-pay-for-woocommerce');
        }

        return [
            'user_id' => $accountIdentifiers['user_id'],
            'session_user_id' => $accountIdentifiers['session_user_id'],
            'native_user_id' => $accountIdentifiers['native_user_id'],
            'customer_id' => $accountIdentifiers['customer_id'],
            'effective_account_id' => $accountIdentifiers['effective_account_id'],
            'full_name' => $fullName,
            'email' => $email !== '' ? $email : sanitize_email((string) $loginEmail),
            'phone' => $phoneDisplay,
            'preferred_channel' => $preferredChannel,
            'saved_cards_count' => count($savedPaymentMethods),
            'saved_addresses_count' => count($savedAddresses),
        ];
    }
}

if (!function_exists('krepling_new_legacy_checkout_review_devices')) {
    function krepling_new_legacy_checkout_review_devices()
    {
        $reviewDevices = function_exists('krepling_wc_session_review_devices')
            ? krepling_wc_session_review_devices()
            : [];

        if (empty($reviewDevices) || !is_array($reviewDevices)) {
            return [];
        }

        return array_values(array_filter(array_map(static function ($device) {
            if (!is_object($device)) {
                return null;
            }

            $deviceId = absint($device->id ?? 0);
            if ($deviceId < 1) {
                return null;
            }

            return [
                'id' => $deviceId,
                'device_name' => sanitize_text_field((string) ($device->deviceName ?? '')),
                'location' => sanitize_text_field((string) ($device->location ?? '')),
                'time' => sanitize_text_field((string) ($device->time ?? '')),
            ];
        }, $reviewDevices)));
    }
}

if (!function_exists('krepling_new_legacy_checkout_wallet_summary')) {
    function krepling_new_legacy_checkout_wallet_summary($userDetail, $loginEmail = '')
    {
        if (!is_object($userDetail)) {
            return [];
        }

        $userVm = (isset($userDetail->userVM) && is_object($userDetail->userVM))
            ? $userDetail->userVM
            : (object) array();
        $accountIdentifiers = function_exists('krepling_new_legacy_checkout_account_identifiers')
            ? krepling_new_legacy_checkout_account_identifiers($userDetail)
            : [
                'user_id' => 0,
                'session_user_id' => 0,
                'native_user_id' => '',
                'customer_id' => '',
                'effective_account_id' => '',
            ];
        $rememberedKreplingEmail = '';
        $normalizedLoginEmail = sanitize_email((string) $loginEmail);
        $verifiedSmartIdentifier = function_exists('krepling_wc_session_get')
            ? krepling_wc_session_get('krepling_verified_smart_identifier', [])
            : [];
        $verifiedIdentifierType = is_array($verifiedSmartIdentifier)
            ? sanitize_key((string) ($verifiedSmartIdentifier['identifier_type'] ?? $verifiedSmartIdentifier['type'] ?? ''))
            : '';
        $sessionPhoneVerified = function_exists('krepling_wc_session_get')
            ? krepling_wc_session_get('isPhoneVerified', null)
            : null;
        $sessionEmailVerified = function_exists('krepling_wc_session_get')
            ? krepling_wc_session_get('isEmailVerified', null)
            : null;
        $phone = preg_replace('/\D+/', '', (string) (($userVm->phone ?? '') ?: ($userVm->phoneNumber ?? '')));
        $countryCode = sanitize_text_field((string) ($userVm->countryCode ?? ''));
        $phoneVerified = !empty($userVm->isPhoneVerified);
        $emailVerified = !empty($userVm->isEmailVerified);
        $phoneDisplay = $phone;
        $smsChannelPayload = is_array($verifiedSmartIdentifier)
            && isset($verifiedSmartIdentifier['channel_payloads']['sms'])
            && is_array($verifiedSmartIdentifier['channel_payloads']['sms'])
            ? $verifiedSmartIdentifier['channel_payloads']['sms']
            : array();

        if (isset($_COOKIE['kp_user_email']) && !is_array($_COOKIE['kp_user_email'])) {
            $rememberedKreplingEmail = sanitize_email(wp_unslash($_COOKIE['kp_user_email']));
        } elseif (isset($_COOKIE['krepling_user_email']) && !is_array($_COOKIE['krepling_user_email'])) {
            $rememberedKreplingEmail = sanitize_email(wp_unslash($_COOKIE['krepling_user_email']));
        }

        if ($phone === '' && !empty($smsChannelPayload)) {
            $derivedPhone = preg_replace('/\D+/', '', (string) (
                $smsChannelPayload['lookup_phone'] ??
                $smsChannelPayload['phone_number'] ??
                $smsChannelPayload['normalized'] ??
                $smsChannelPayload['identifier'] ??
                ''
            ));
            $derivedCountryCode = sanitize_text_field((string) (
                $smsChannelPayload['identifier_dial_code'] ??
                $smsChannelPayload['country_code'] ??
                ''
            ));

            if ($derivedPhone !== '') {
                $phone = $derivedPhone;
            }

            if ($countryCode === '' && $derivedCountryCode !== '') {
                $countryCode = $derivedCountryCode;
            }
        }

        if (!$phoneVerified && $sessionPhoneVerified !== null) {
            $phoneVerified = !empty($sessionPhoneVerified);
        }

        if (!$emailVerified && $sessionEmailVerified !== null) {
            $emailVerified = !empty($sessionEmailVerified);
        }

        if (!$emailVerified && $verifiedIdentifierType === 'email') {
            $emailVerified = true;
        }

        if (
            !$phoneVerified &&
            $phone !== '' &&
            is_array($verifiedSmartIdentifier) &&
            in_array('sms', array_values(array_map('strval', $verifiedSmartIdentifier['available_channels'] ?? array())), true)
        ) {
            $phoneVerified = true;
        }

        if ($countryCode !== '') {
            $countryCode = '+' . ltrim($countryCode, '+');
        }

        if ($countryCode !== '' && $phone !== '') {
            $phoneDisplay = trim($countryCode . ' ' . $phone);
        }

        return [
            'user_id' => $accountIdentifiers['user_id'],
            'session_user_id' => $accountIdentifiers['session_user_id'],
            'native_user_id' => $accountIdentifiers['native_user_id'],
            'customer_id' => $accountIdentifiers['customer_id'],
            'effective_account_id' => $accountIdentifiers['effective_account_id'],
            'email' => sanitize_email((string) ($userVm->email ?? $normalizedLoginEmail)),
            'phone' => $phoneDisplay,
            'phone_country_code' => $countryCode,
            'phone_number' => $phone,
            'phone_verified' => $phoneVerified,
            'email_verified' => $emailVerified,
            'phone_is_default' => !empty($userVm->phoneSetDefault),
            'email_is_default' => !empty($userVm->emailSetDefault),
            'sms_login_alert_enabled' => !empty($userVm->smsLoginAlert),
            'current_browser_name' => function_exists('krepling_wc_session_get')
                ? sanitize_text_field((string) krepling_wc_session_get('current_browserName', ''))
                : '',
            'current_device_location' => function_exists('krepling_wc_session_get')
                ? sanitize_text_field((string) krepling_wc_session_get('current_deviceLocation', ''))
                : '',
            'save_payment_details_enabled' => $rememberedKreplingEmail !== '' && $rememberedKreplingEmail === $normalizedLoginEmail,
            'review_devices' => krepling_new_legacy_checkout_review_devices(),
        ];
    }
}

if (!function_exists('krepling_new_legacy_checkout_default_address_id')) {
    function krepling_new_legacy_checkout_default_address_id(array $addresses)
    {
        $index = 0;

        for ($index = 0; $index < count($addresses); $index += 1) {
            if (!empty($addresses[$index]['is_default'])) {
                return absint($addresses[$index]['id']);
            }
        }

        for ($index = 0; $index < count($addresses); $index += 1) {
            if (!empty($addresses[$index]['is_new'])) {
                return absint($addresses[$index]['id']);
            }
        }

        return !empty($addresses[0]['id']) ? absint($addresses[0]['id']) : 0;
    }
}

if (!function_exists('krepling_new_legacy_checkout_country_options')) {
    function krepling_new_legacy_checkout_country_options()
    {
        if (!class_exists('WC_Countries')) {
            return [];
        }

        $countries = new WC_Countries();
        $allowedCountries = $countries->get_allowed_countries();
        $options = [];

        foreach ($allowedCountries as $code => $label) {
            $options[] = [
                'code' => sanitize_text_field((string) $code),
                'label' => sanitize_text_field((string) $label),
            ];
        }

        return $options;
    }
}

if (!function_exists('krepling_new_legacy_checkout_manual_address_defaults')) {
    function krepling_new_legacy_checkout_manual_address_defaults()
    {
        $shipping = function_exists('krepling_new_legacy_checkout_address_payload')
            ? krepling_new_legacy_checkout_address_payload('shipping')
            : [];
        $billing = function_exists('krepling_new_legacy_checkout_address_payload')
            ? krepling_new_legacy_checkout_address_payload('billing')
            : [];
        $billingValues = array_filter($billing, static function ($value) {
            return trim((string) $value) !== '';
        });
        $sameBillingShipping = empty($billingValues) || $billing === $shipping;

        return [
            'same_billing_shipping' => $sameBillingShipping,
            'shipping' => [
                'line1' => (string) ($shipping['address1'] ?? ''),
                'line2' => (string) ($shipping['address2'] ?? ''),
                'city' => (string) ($shipping['city'] ?? ''),
                'state' => (string) ($shipping['state'] ?? ''),
                'country' => (string) ($shipping['country'] ?? ''),
                'zip' => (string) ($shipping['postcode'] ?? ''),
            ],
            'billing' => [
                'line1' => (string) ($billing['address1'] ?? ''),
                'line2' => (string) ($billing['address2'] ?? ''),
                'city' => (string) ($billing['city'] ?? ''),
                'state' => (string) ($billing['state'] ?? ''),
                'country' => (string) ($billing['country'] ?? ''),
                'zip' => (string) ($billing['postcode'] ?? ''),
            ],
        ];
    }
}

if (!function_exists('krepling_new_legacy_checkout_currency_options')) {
    if (!function_exists('krepling_new_legacy_checkout_currency_display_label')) {
        function krepling_new_legacy_checkout_currency_display_label($currencyName, $symbol, $fallbackLabel = '')
        {
            $currencyName = trim((string) $currencyName);
            $symbol = trim((string) $symbol);
            $fallbackLabel = trim((string) $fallbackLabel);
            $code = '';

            if ($fallbackLabel !== '' && preg_match('/\(([A-Z]{3})\)/', $fallbackLabel, $matches)) {
                $code = $matches[1];
            } elseif ($currencyName !== '' && preg_match('/\(([A-Z]{3})\)/', $currencyName, $matches)) {
                $code = $matches[1];
            } elseif ($currencyName !== '' && preg_match('/^[A-Z]{3}$/', strtoupper($currencyName))) {
                $code = strtoupper($currencyName);
            }

            if ($code === '' && $fallbackLabel !== '') {
                return $fallbackLabel;
            }

            if ($code === '') {
                return strtoupper($currencyName) . '(' . $symbol . ')';
            }

            return $code . '(' . $symbol . ')';
        }
    }

    function krepling_new_legacy_checkout_currency_options()
    {
        $listCurrency = function_exists('krepling_wc_session_list_currency')
            ? krepling_wc_session_list_currency()
            : [];
        $options = [];
        $defaultCurrencyName = function_exists('krepling_checkout_source_currency_code')
            ? krepling_checkout_source_currency_code()
            : '';

        if ($defaultCurrencyName === '') {
            $defaultCurrencyName = strtoupper((string) get_woocommerce_currency());
        }

        foreach ((array) $listCurrency as $currencyGroup) {
            foreach ((array) $currencyGroup as $currencyOption) {
                if (!is_array($currencyOption)) {
                    continue;
                }

                $currencyName = isset($currencyOption['currencyName'])
                    ? strtoupper(sanitize_text_field((string) $currencyOption['currencyName']))
                    : '';
                $symbol = isset($currencyOption['symbol'])
                    ? sanitize_text_field((string) $currencyOption['symbol'])
                    : '';

                if ($currencyName === '' || $symbol === '') {
                    continue;
                }

                $optionKey = strtoupper($currencyName) . '|' . $symbol;
                $options[$optionKey] = [
                    'currency_name' => $currencyName,
                    'symbol' => $symbol,
                    'label' => $currencyName . '(' . $symbol . ')',
                    'display_label' => krepling_new_legacy_checkout_currency_display_label(
                        $currencyName,
                        $symbol,
                        $currencyName . '(' . $symbol . ')'
                    ),
                    '_is_default' => $currencyName === $defaultCurrencyName ? 1 : 0,
                ];
            }
        }

        if (!empty($options)) {
            uasort($options, static function ($left, $right) {
                $leftDefault = (int) ($left['_is_default'] ?? 0);
                $rightDefault = (int) ($right['_is_default'] ?? 0);

                if ($leftDefault !== $rightDefault) {
                    return $rightDefault <=> $leftDefault;
                }

                return strcasecmp(
                    (string) ($left['currency_name'] ?? ''),
                    (string) ($right['currency_name'] ?? '')
                );
            });
        }

        if (empty($options) && function_exists('get_woocommerce_currencies')) {
            foreach ((array) get_woocommerce_currencies() as $currencyCode => $currencyTitle) {
                $currencyCode = strtoupper(sanitize_text_field((string) $currencyCode));
                $symbol = sanitize_text_field((string) get_woocommerce_currency_symbol($currencyCode));

                if ($currencyCode === '' || $symbol === '') {
                    continue;
                }

                $optionLabel = $currencyCode . '(' . $symbol . ')';
                $options[$currencyCode . '|' . $symbol] = [
                    'currency_name' => $currencyCode,
                    'symbol' => $symbol,
                    'label' => $optionLabel,
                    'display_label' => krepling_new_legacy_checkout_currency_display_label(
                        $currencyCode,
                        $symbol,
                        $optionLabel
                    ),
                    '_is_default' => $currencyCode === $defaultCurrencyName ? 1 : 0,
                    '_sort_title' => sanitize_text_field((string) $currencyTitle),
                ];
            }

            uasort($options, static function ($left, $right) {
                $leftDefault = (int) ($left['_is_default'] ?? 0);
                $rightDefault = (int) ($right['_is_default'] ?? 0);

                if ($leftDefault !== $rightDefault) {
                    return $rightDefault <=> $leftDefault;
                }

                return strcasecmp(
                    (string) ($left['_sort_title'] ?? $left['currency_name'] ?? ''),
                    (string) ($right['_sort_title'] ?? $right['currency_name'] ?? '')
                );
            });
        }

        foreach ($options as $optionKey => $optionValue) {
            if (!is_array($optionValue)) {
                continue;
            }

            unset($optionValue['_is_default'], $optionValue['_sort_title']);
            $options[$optionKey] = $optionValue;
        }

        return array_values($options);
    }
}

if (!function_exists('krepling_new_legacy_checkout_view_model')) {
    function krepling_new_legacy_checkout_view_model()
    {
        $settings = get_option('woocommerce_krepling_settings', []);
        $logoFile = get_option('woocommerce_krepling_logo');
        $payOrder = function_exists('krepling_subscriptions_get_current_pay_order')
            ? krepling_subscriptions_get_current_pay_order()
            : null;
        $cart = function_exists('WC') ? WC()->cart : null;
        $items = [];
        $total = '0.00';
        $subtotal = '0.00';
        $shipping = '0.00';
        $discount = '0.00';
        $tax = '0.00';
        $currency = class_exists('WC_Order') && $payOrder instanceof WC_Order && $payOrder->get_currency()
            ? $payOrder->get_currency()
            : get_woocommerce_currency();
        $currencySymbol = get_woocommerce_currency_symbol($currency);
        $currencyLabel = $currency . '(' . $currencySymbol . ')';

        if (function_exists('krepling_wc_session_sync_currency_context')) {
            krepling_wc_session_sync_currency_context($currency, $currencySymbol);
        }

        $currencyOptions = krepling_new_legacy_checkout_currency_options();
        $useStandardCheckout = function_exists('krepling_subscriptions_requires_standard_checkout_ui') &&
            krepling_subscriptions_requires_standard_checkout_ui();
        $hideAddress = !empty($settings['hide_Address']) && sanitize_text_field((string) $settings['hide_Address']) === 'yes';

        if (class_exists('WC_Order') && $payOrder instanceof WC_Order) {
            $currency = $payOrder->get_currency() ? $payOrder->get_currency() : $currency;
            $currencySymbol = get_woocommerce_currency_symbol($currency);
            $currencyLabel = $currency . '(' . $currencySymbol . ')';
            $total = number_format((float) $payOrder->get_total(), 2, '.', '');
            $subtotal = number_format((float) $payOrder->get_subtotal(), 2, '.', '');
            $shipping = number_format((float) $payOrder->get_shipping_total(), 2, '.', '');
            $discount = number_format((float) $payOrder->get_discount_total(), 2, '.', '');
            $tax = number_format((float) $payOrder->get_total_tax(), 2, '.', '');

            foreach ($payOrder->get_items('line_item') as $lineItem) {
                if (!class_exists('WC_Order_Item_Product') || !($lineItem instanceof WC_Order_Item_Product)) {
                    continue;
                }

                $product = $lineItem->get_product();
                if (!$product) {
                    $product = wc_get_product($lineItem->get_product_id());
                }

                $items[] = [
                    'name' => $lineItem->get_name(),
                    'quantity' => $lineItem->get_quantity(),
                    'image_html' => $product ? $product->get_image() : '',
                    'unit_price' => $lineItem->get_quantity() > 0
                        ? number_format((float) ($lineItem->get_subtotal() / $lineItem->get_quantity()), 2, '.', '')
                        : number_format((float) $lineItem->get_subtotal(), 2, '.', ''),
                    'line_total' => number_format((float) $lineItem->get_subtotal(), 2, '.', ''),
                ];
            }
        } elseif ($cart) {
            $cartAmounts = function_exists('krepling_current_cart_amounts')
                ? krepling_current_cart_amounts()
                : [
                    'total' => number_format((float) $cart->total, 2, '.', ''),
                    'shipping' => number_format((float) $cart->shipping_total, 2, '.', ''),
                    'subtotal' => number_format((float) $cart->subtotal, 2, '.', ''),
                ];

            $currencyLabel = $currency . '(' . $currencySymbol . ')';

            $total = isset($cartAmounts['total']) ? number_format((float) $cartAmounts['total'], 2, '.', '') : number_format((float) $cart->total, 2, '.', '');
            $subtotal = isset($cartAmounts['subtotal']) ? number_format((float) $cartAmounts['subtotal'], 2, '.', '') : number_format((float) $cart->subtotal, 2, '.', '');
            $shipping = isset($cartAmounts['shipping']) ? number_format((float) $cartAmounts['shipping'], 2, '.', '') : number_format((float) $cart->shipping_total, 2, '.', '');
            $discount = isset($cartAmounts['discount']) ? number_format((float) $cartAmounts['discount'], 2, '.', '') : number_format((float) $cart->get_cart_discount_total(), 2, '.', '');
            $tax = isset($cartAmounts['tax']) ? number_format((float) $cartAmounts['tax'], 2, '.', '') : number_format((float) $cart->total_tax, 2, '.', '');

            // Match the WooCommerce cart breakdown exactly: an ex-tax subtotal
            // plus an explicit tax line (rather than folding tax into the
            // subtotal). The cart getters are consistent regardless of the
            // "display prices including tax" setting, so subtotal + tax = total.
            if (is_callable([$cart, 'get_subtotal'])) {
                $subtotal = number_format((float) $cart->get_subtotal(), 2, '.', '');
            }
            if (is_callable([$cart, 'get_total_tax'])) {
                $tax = number_format((float) $cart->get_total_tax(), 2, '.', '');
            }

            foreach (array_values((array) $cart->get_cart()) as $index => $cartItem) {
                $product = isset($cartItem['data']) && class_exists('WC_Product') && $cartItem['data'] instanceof WC_Product
                    ? $cartItem['data']
                    : null;
                $quantity = isset($cartItem['quantity']) ? absint($cartItem['quantity']) : 0;
                $unitPrice = $product && $quantity > 0
                    ? number_format((float) ((float) $cartItem['line_total'] / max($quantity, 1)), 2, '.', '')
                    : '0.00';
                $lineTotal = number_format((float) ($cartItem['line_total'] ?? 0), 2, '.', '');

                $items[] = [
                    'name' => $product ? $product->get_name() : '',
                    'quantity' => $quantity,
                    'image_html' => $product ? $product->get_image() : '',
                    'unit_price' => $unitPrice,
                    'line_total' => $lineTotal,
                ];
            }
        }

        $loginEmail = function_exists('krepling_wc_session_login_email')
            ? krepling_wc_session_login_email()
            : '';
        $tokenInfo = function_exists('krepling_wc_session_get')
            ? (string) krepling_wc_session_get('token_info', '')
            : '';
        $rememberedKreplingEmail = '';

        if (isset($_COOKIE['kp_user_email']) && !is_array($_COOKIE['kp_user_email'])) {
            $rememberedKreplingEmail = sanitize_email(wp_unslash($_COOKIE['kp_user_email']));
        } elseif (isset($_COOKIE['krepling_user_email']) && !is_array($_COOKIE['krepling_user_email'])) {
            $rememberedKreplingEmail = sanitize_email(wp_unslash($_COOKIE['krepling_user_email']));
        }

        if (function_exists('krepling_new_legacy_checkout_maybe_attach_pending_address_for_authenticated_session')) {
            krepling_new_legacy_checkout_maybe_attach_pending_address_for_authenticated_session(
                'legacy_checkout_view_model'
            );
        }

        $userDetail = function_exists('krepling_wc_session_user_detail')
            ? krepling_wc_session_user_detail()
            : null;
        $sessionUserId = function_exists('krepling_wc_session_user_id')
            ? absint(krepling_wc_session_user_id())
            : 0;
        $shopperToken = function_exists('krepling_wc_session_shopper_token')
            ? (string) krepling_wc_session_shopper_token()
            : '';
        $pendingSmartIdentifier = function_exists('krepling_wc_session_get')
            ? krepling_wc_session_get('krepling_pending_smart_identifier', array())
            : array();
        $verifiedSmartIdentifier = function_exists('krepling_wc_session_get')
            ? krepling_wc_session_get('krepling_verified_smart_identifier', array())
            : array();
        $isAuthenticated = $tokenInfo !== '' &&
            $loginEmail !== '' &&
            is_object($userDetail);
        $renderableUserDetail = $isAuthenticated ? $userDetail : null;
        $authenticatedAccountIdentifiers = [
            'user_id' => $sessionUserId,
            'session_user_id' => $sessionUserId,
            'native_user_id' => '',
            'customer_id' => '',
            'effective_account_id' => $sessionUserId > 0 ? (string) $sessionUserId : '',
        ];

        if (
            $isAuthenticated &&
            is_object($renderableUserDetail) &&
            function_exists('krepling_normalize_authenticated_user_detail_payload')
        ) {
            $renderNormalizationSources = [$renderableUserDetail];
            $recentAttachedMethodsSource = function_exists('krepling_recent_post_payment_attached_payment_methods_source')
                ? krepling_recent_post_payment_attached_payment_methods_source($loginEmail)
                : [];
            $recentAttachedAddressesSource = function_exists('krepling_recent_post_payment_attached_addresses_source')
                ? krepling_recent_post_payment_attached_addresses_source($loginEmail)
                : [];
            $shopperCardsSource = (
                $shopperToken !== '' &&
                function_exists('krepling_gateway_shopper_cards_source')
            )
                ? krepling_gateway_shopper_cards_source($shopperToken)
                : [];
            $shopperAddressesSource = (
                $shopperToken !== '' &&
                function_exists('krepling_gateway_shopper_addresses_source')
            )
                ? krepling_gateway_shopper_addresses_source($shopperToken)
                : [];

            if (!empty($shopperCardsSource)) {
                $renderNormalizationSources[] = $shopperCardsSource;
            }

            if (!empty($recentAttachedMethodsSource)) {
                $renderNormalizationSources[] = $recentAttachedMethodsSource;
            }

            if (!empty($shopperAddressesSource)) {
                $renderNormalizationSources[] = $shopperAddressesSource;
            }

            if (!empty($recentAttachedAddressesSource)) {
                $renderNormalizationSources[] = $recentAttachedAddressesSource;
            }

            $normalizedRenderableUserDetail = krepling_normalize_authenticated_user_detail_payload(
                $renderableUserDetail,
                $renderNormalizationSources
            );

            if (
                !empty($shopperAddressesSource['user_detail']['userVM']['checkoutAddress']) &&
                is_array($shopperAddressesSource['user_detail']['userVM']['checkoutAddress']) &&
                is_array($normalizedRenderableUserDetail)
            ) {
                $normalizedCheckoutAddresses = (
                    isset($normalizedRenderableUserDetail['userVM']) &&
                    is_array($normalizedRenderableUserDetail['userVM']) &&
                    isset($normalizedRenderableUserDetail['userVM']['checkoutAddress']) &&
                    is_array($normalizedRenderableUserDetail['userVM']['checkoutAddress'])
                ) ? $normalizedRenderableUserDetail['userVM']['checkoutAddress'] : [];

                if (!isset($normalizedRenderableUserDetail['userVM']) || !is_array($normalizedRenderableUserDetail['userVM'])) {
                    $normalizedRenderableUserDetail['userVM'] = [];
                }

                $normalizedRenderableUserDetail['userVM']['checkoutAddress'] = krepling_apply_authoritative_checkout_addresses(
                    $shopperAddressesSource['user_detail']['userVM']['checkoutAddress'],
                    $normalizedCheckoutAddresses
                );
            }

            if (is_array($normalizedRenderableUserDetail) && !empty($normalizedRenderableUserDetail)) {
                $normalizedRenderableUserDetailObject = json_decode(wp_json_encode($normalizedRenderableUserDetail));

                if ($normalizedRenderableUserDetailObject) {
                    $renderableUserDetail = $normalizedRenderableUserDetailObject;
                    $userDetail = $normalizedRenderableUserDetailObject;

                    if (function_exists('krepling_store_user_detail_state')) {
                        // TODO: remove temporary render-time session normalization once account/user-details refresh always returns the full address list.
                        krepling_store_user_detail_state($normalizedRenderableUserDetailObject);
                    }
                }
            }
        }

        if ($isAuthenticated && is_object($renderableUserDetail)) {
            $authenticatedAccountIdentifiers = function_exists('krepling_new_legacy_checkout_account_identifiers')
                ? krepling_new_legacy_checkout_account_identifiers($renderableUserDetail)
                : $authenticatedAccountIdentifiers;
        }

        $payOrderId = 0;
        $savedPaymentMethods = is_object($renderableUserDetail)
            ? krepling_new_legacy_checkout_saved_payment_methods($renderableUserDetail)
            : [];
        $savedAddresses = is_object($renderableUserDetail)
            ? krepling_new_legacy_checkout_saved_addresses($renderableUserDetail)
            : [];
        // Cards saved with the store (My account → Payment methods) join the Krepling account
        // cards in one list; a card already on the Krepling account is not listed twice.
        $storeSavedCards = function_exists('krepling_store_cards_for_checkout') && function_exists('get_current_user_id')
            ? krepling_store_cards_for_checkout(get_current_user_id(), $savedPaymentMethods)
            : [];
        $checkoutSavedPaymentMethods = array_merge($savedPaymentMethods, $storeSavedCards);

        if (function_exists('krepling_debug_log')) {
            $sessionAddressesForDebug = (
                is_object($userDetail) &&
                isset($userDetail->userVM) &&
                is_object($userDetail->userVM) &&
                isset($userDetail->userVM->checkoutAddress) &&
                is_array($userDetail->userVM->checkoutAddress)
            ) ? $userDetail->userVM->checkoutAddress : [];
            $markerAddressesForDebug = function_exists('krepling_wc_session_get')
                ? krepling_wc_session_get('krepling_new_legacy_signup_created', [])
                : [];
            $markerAddressesForDebug = (
                is_array($markerAddressesForDebug) &&
                !empty($markerAddressesForDebug['attached_addresses']) &&
                is_array($markerAddressesForDebug['attached_addresses'])
            ) ? $markerAddressesForDebug['attached_addresses'] : [];
            $sessionPaymentMethodsForDebug = (
                is_object($userDetail) &&
                isset($userDetail->paymentMethodVM) &&
                is_array($userDetail->paymentMethodVM)
            ) ? $userDetail->paymentMethodVM : [];
            $markerPaymentMethodsForDebug = function_exists('krepling_wc_session_get')
                ? krepling_wc_session_get('krepling_new_legacy_signup_created', [])
                : [];
            $markerPaymentMethodsForDebug = (
                is_array($markerPaymentMethodsForDebug) &&
                !empty($markerPaymentMethodsForDebug['attached_payment_methods']) &&
                is_array($markerPaymentMethodsForDebug['attached_payment_methods'])
            ) ? $markerPaymentMethodsForDebug['attached_payment_methods'] : [];

            // TODO: remove temporary legacy checkout render address logging after authenticated address syncing is stable.
            krepling_debug_log('legacy_checkout_view_model_addresses', [
                'login_email' => $loginEmail,
                'session_address_count' => count($sessionAddressesForDebug),
                'render_saved_address_count' => count($savedAddresses),
                'marker_address_count' => count($markerAddressesForDebug),
                'render_saved_address_ids' => array_values(array_map(static function ($address) {
                    return isset($address['id']) ? (string) $address['id'] : '';
                }, $savedAddresses)),
            ]);

            // TODO: remove temporary legacy checkout render payment-method logging after new-user saved-card linking is verified.
            krepling_debug_log('legacy_checkout_view_model_payment_methods', [
                'login_email' => $loginEmail,
                'session_payment_method_count' => count($sessionPaymentMethodsForDebug),
                'marker_payment_method_count' => count($markerPaymentMethodsForDebug),
                'render_saved_payment_method_count' => count($savedPaymentMethods),
                'render_saved_payment_method_ids' => array_values(array_map(static function ($paymentMethod) {
                    return isset($paymentMethod['card_id']) ? (string) $paymentMethod['card_id'] : '';
                }, $savedPaymentMethods)),
            ]);
        }

        if (class_exists('WC_Order') && $payOrder instanceof WC_Order) {
            $payOrderId = $payOrder->get_id();
        }

        $isSubscriptionOrder = $payOrderId > 0 &&
            function_exists('krepling_subscriptions_should_process_order') &&
            krepling_subscriptions_should_process_order($payOrder);
        $isSubscriptionChangePayment = $payOrderId > 0 &&
            function_exists('krepling_subscriptions_is_change_payment_page') &&
            krepling_subscriptions_is_change_payment_page($payOrder);

        return [
            'auth' => [
                'is_authenticated' => $isAuthenticated,
                'login_email' => $loginEmail,
                'remembered_email' => $rememberedKreplingEmail,
                // Signed in to the store (not to Krepling): see KRPL-783.
                'store_account_emails' => $isAuthenticated
                    ? []
                    : krepling_new_legacy_checkout_store_account_emails(),
                'user_id' => $authenticatedAccountIdentifiers['user_id'],
                'native_user_id' => $authenticatedAccountIdentifiers['native_user_id'],
                'customer_id' => $authenticatedAccountIdentifiers['customer_id'],
                'effective_account_id' => $authenticatedAccountIdentifiers['effective_account_id'],
                'saved_payment_methods_count' => count($savedPaymentMethods),
                'store_saved_cards_count' => count($storeSavedCards),
                'saved_addresses_count' => count($savedAddresses),
                'debug_snapshot' => [
                    'rendered_authenticated' => $isAuthenticated,
                    'session_token_present' => $tokenInfo !== '',
                    'session_token_length' => strlen($tokenInfo),
                    'session_shopper_token_present' => $shopperToken !== '',
                    'session_login_email_present' => $loginEmail !== '',
                    'session_user_detail_present' => is_object($userDetail),
                    'session_user_id' => $sessionUserId,
                    'pending_identifier_present' => is_array($pendingSmartIdentifier) && !empty($pendingSmartIdentifier),
                    'verified_identifier_present' => is_array($verifiedSmartIdentifier) && !empty($verifiedSmartIdentifier),
                ],
            ],
            'branding' => [
                'logo_url' => !empty($logoFile)
                    ? esc_url_raw($logoFile)
                    : esc_url_raw(KREPLING_PLUGIN_URL . 'assets/images/krepling-logo.svg'),
                'title' => function_exists('krepling_get_gateway_button_title')
                    ? krepling_get_gateway_button_title()
                    : __('Krepling Pay', 'krepling-pay-for-woocommerce'),
                // Storefront merchant name shown in the checkout header. Uses the
                // installed site's name (not the gateway title or a placeholder).
                'merchant_name' => function_exists('krepling_get_apple_pay_display_name')
                    ? krepling_get_apple_pay_display_name()
                    : (wp_strip_all_tags(get_bloginfo('name')) ?: __('Krepling Pay', 'krepling-pay-for-woocommerce')),
                // True when the merchant uploaded a custom logo (vs. the bundled Krepling mark).
                'has_custom_logo' => !empty($logoFile),
            ],
            'order_summary' => [
                'total' => $total,
                'subtotal' => $subtotal,
                'shipping' => $shipping,
                'discount' => $discount,
                'tax' => $tax,
                'currency' => $currency,
                'currency_symbol' => $currencySymbol,
                'currency_label' => $currencyLabel,
                'currency_display_label' => krepling_new_legacy_checkout_currency_display_label($currency, $currencySymbol, $currencyLabel),
                'currency_options' => $currencyOptions,
                'can_change_currency' => $payOrderId < 1 && !$useStandardCheckout && !empty($currencyOptions),
                'items' => $items,
            ],
            'checkout' => [
                'pay_order_id' => $payOrderId,
                'is_pay_page' => $payOrderId > 0,
                'uses_standard_checkout' => $useStandardCheckout,
                'hide_address' => $hideAddress,
                'show_address_section' => !$hideAddress,
                'is_subscription_order' => $isSubscriptionOrder,
                'is_subscription_change_payment' => $isSubscriptionChangePayment,
                'default_address_id' => krepling_new_legacy_checkout_default_address_id($savedAddresses),
            ],
            'theme' => [
                'button_color' => krepling_new_legacy_checkout_theme_value($settings, 'plugin-btn-color', '#8e00e9'),
                'background_color' => krepling_new_legacy_checkout_theme_value($settings, 'plugin-bg-color', '#ffffff'),
                'text_color' => krepling_new_legacy_checkout_theme_value($settings, 'plugin-text-color', '#161616'),
                'input_color' => krepling_new_legacy_checkout_theme_value($settings, 'plugin-input-color', '#ffffff'),
            ],
            'flags' => [
                'hosted_fields_enabled' => function_exists('krepling_is_gateway_frontend_available')
                    ? krepling_is_gateway_frontend_available()
                    : false,
            ],
            'saved_payment_methods' => $checkoutSavedPaymentMethods,
            'saved_addresses' => $savedAddresses,
            'account' => is_object($renderableUserDetail)
                ? krepling_new_legacy_checkout_account_summary($renderableUserDetail, $savedPaymentMethods, $savedAddresses, $loginEmail)
                : [],
            'wallet' => is_object($renderableUserDetail)
                ? krepling_new_legacy_checkout_wallet_summary($renderableUserDetail, $loginEmail)
                : [],
            'contact' => function_exists('krepling_new_legacy_checkout_contact_defaults')
                ? krepling_new_legacy_checkout_contact_defaults()
                : [],
            'manual_address' => krepling_new_legacy_checkout_manual_address_defaults(),
            'country_options' => krepling_new_legacy_checkout_country_options(),
            'config' => function_exists('krepling_get_frontend_script_data')
                ? krepling_get_frontend_script_data()
                : [],
        ];
    }
}
