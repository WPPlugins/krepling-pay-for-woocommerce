<?php

defined('ABSPATH') || exit;

if (!function_exists('krepling_new_legacy_checkout_customer_value')) {
    function krepling_new_legacy_checkout_customer_value($requestKey, $getter)
    {
        $value = function_exists('krepling_request_string')
            ? krepling_request_string($requestKey)
            : '';

        if ($value === 'undefined') {
            $value = '';
        }

        if (
            $value === '' &&
            function_exists('WC')
        ) {
            $wc = WC();

            if (
                $wc &&
                isset($wc->customer) &&
                is_object($wc->customer) &&
                method_exists($wc->customer, $getter)
            ) {
                $value = trim((string) $wc->customer->{$getter}());
            }
        }

        return trim((string) $value);
    }
}

if (!function_exists('krepling_new_legacy_checkout_state_name')) {
    function krepling_new_legacy_checkout_state_name($country, $state)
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

if (!function_exists('krepling_new_legacy_checkout_address_payload')) {
    function krepling_new_legacy_checkout_address_payload($type = 'billing')
    {
        $type = strtolower((string) $type) === 'shipping' ? 'shipping' : 'billing';
        $prefix = $type . '_';
        $getterPrefix = $type === 'shipping' ? 'get_shipping_' : 'get_billing_';

        $country = krepling_new_legacy_checkout_customer_value($prefix . 'country', $getterPrefix . 'country');
        $stateCode = krepling_new_legacy_checkout_customer_value($prefix . 'state', $getterPrefix . 'state');

        return [
            'address1' => krepling_new_legacy_checkout_customer_value($prefix . 'address_1', $getterPrefix . 'address_1'),
            'address2' => krepling_new_legacy_checkout_customer_value($prefix . 'address_2', $getterPrefix . 'address_2'),
            'city' => krepling_new_legacy_checkout_customer_value($prefix . 'city', $getterPrefix . 'city'),
            'state' => krepling_new_legacy_checkout_state_name($country, $stateCode),
            'postcode' => krepling_new_legacy_checkout_customer_value($prefix . 'postcode', $getterPrefix . 'postcode'),
            'country' => strtoupper($country),
        ];
    }
}

if (!function_exists('krepling_new_legacy_checkout_verified_identifier_state')) {
    function krepling_new_legacy_checkout_verified_identifier_state()
    {
        $state = function_exists('krepling_wc_session_get')
            ? krepling_wc_session_get('krepling_verified_smart_identifier', array())
            : array();

        return is_array($state) ? $state : array();
    }
}

if (!function_exists('krepling_new_legacy_checkout_contact_name_parts')) {
    function krepling_new_legacy_checkout_contact_name_parts($fullName)
    {
        $fullName = trim((string) $fullName);
        $parts = array();
        $lastName = '';

        if ($fullName === '') {
            return array(
                'first_name' => '',
                'last_name' => '',
            );
        }

        $parts = preg_split('/\s+/', $fullName);

        if (!is_array($parts) || $parts === array()) {
            return array(
                'first_name' => '',
                'last_name' => '',
            );
        }

        if (count($parts) === 1) {
            return array(
                'first_name' => isset($parts[0]) ? trim((string) $parts[0]) : '',
                'last_name' => '',
            );
        }

        $lastName = trim((string) array_pop($parts));

        return array(
            'first_name' => trim(implode(' ', array_map('trim', $parts))),
            'last_name' => $lastName,
        );
    }
}

if (!function_exists('krepling_new_legacy_checkout_resolve_contact_name_parts')) {
    function krepling_new_legacy_checkout_resolve_contact_name_parts($userDetail)
    {
        $userVm = (
            is_object($userDetail) &&
            isset($userDetail->userVM) &&
            is_object($userDetail->userVM)
        )
            ? $userDetail->userVM
            : null;
        $paymentMethods = array();
        $selectedPaymentMethod = null;
        $fullName = '';
        $firstName = '';
        $lastName = '';
        $nameParts = array(
            'first_name' => '',
            'last_name' => '',
        );

        if ($userVm) {
            $fullName = trim((string) (
                $userVm->fullName ??
                $userVm->FullName ??
                $userVm->name ??
                $userVm->Name ??
                ''
            ));
            $firstName = trim((string) ($userVm->firstName ?? $userVm->FirstName ?? ''));
            $lastName = trim((string) ($userVm->lastName ?? $userVm->LastName ?? ''));
        }

        if ($fullName === '' && ($firstName !== '' || $lastName !== '')) {
            $fullName = trim($firstName . ' ' . $lastName);
        }

        if ($firstName === '' || $lastName === '') {
            $nameParts = krepling_new_legacy_checkout_contact_name_parts($fullName);

            if ($firstName === '' && $nameParts['first_name'] !== '') {
                $firstName = $nameParts['first_name'];
            }

            if ($lastName === '' && $nameParts['last_name'] !== '') {
                $lastName = $nameParts['last_name'];
            }
        }

        if (($firstName === '' || $lastName === '') && is_object($userDetail)) {
            if (isset($userDetail->paymentMethodVM) && is_array($userDetail->paymentMethodVM)) {
                $paymentMethods = $userDetail->paymentMethodVM;
            } elseif (isset($userDetail->PaymentMethodVM) && is_array($userDetail->PaymentMethodVM)) {
                $paymentMethods = $userDetail->PaymentMethodVM;
            }

            if (!empty($paymentMethods)) {
                foreach ($paymentMethods as $paymentMethod) {
                    if (is_object($paymentMethod) && !empty($paymentMethod->isSetdefaultCard)) {
                        $selectedPaymentMethod = $paymentMethod;
                        break;
                    }
                }

                if (!$selectedPaymentMethod && is_object($paymentMethods[0] ?? null)) {
                    $selectedPaymentMethod = $paymentMethods[0];
                }
            }
        }

        if ($selectedPaymentMethod) {
            if ($firstName === '') {
                $firstName = trim((string) (
                    $selectedPaymentMethod->cardHolderFirstName ??
                    $selectedPaymentMethod->CardHolderFirstName ??
                    ''
                ));
            }

            if ($lastName === '') {
                $lastName = trim((string) (
                    $selectedPaymentMethod->cardHolderLastName ??
                    $selectedPaymentMethod->CardHolderLastName ??
                    ''
                ));
            }

            if ($fullName === '' && ($firstName !== '' || $lastName !== '')) {
                $fullName = trim($firstName . ' ' . $lastName);
            }
        }

        return array(
            'full_name' => sanitize_text_field((string) $fullName),
            'first_name' => sanitize_text_field((string) $firstName),
            'last_name' => sanitize_text_field((string) $lastName),
        );
    }
}

if (!function_exists('krepling_new_legacy_checkout_contact_defaults')) {
    function krepling_new_legacy_checkout_contact_defaults()
    {
        $hasFirstNameRequest = function_exists('krepling_request_param')
            && null !== krepling_request_param('billing_first_name', 'POST', null);
        $hasLastNameRequest = function_exists('krepling_request_param')
            && null !== krepling_request_param('billing_last_name', 'POST', null);
        $hasEmailRequest = function_exists('krepling_request_param')
            && null !== krepling_request_param('billing_email', 'POST', null);
        $hasPhoneRequest = function_exists('krepling_request_param')
            && null !== krepling_request_param('billing_phone', 'POST', null);
        $userDetail = function_exists('krepling_wc_session_user_detail')
            ? krepling_wc_session_user_detail()
            : null;
        $userVm = (
            is_object($userDetail) &&
            isset($userDetail->userVM) &&
            is_object($userDetail->userVM)
        )
            ? $userDetail->userVM
            : null;
        $sessionToken = function_exists('krepling_wc_session_get')
            ? trim((string) krepling_wc_session_get('token_info', ''))
            : '';
        $isAuthenticatedUser = $userVm && ($sessionToken !== '' || !empty($userVm->userId));
        $verifiedIdentifier = krepling_new_legacy_checkout_verified_identifier_state();
        $verifiedType = isset($verifiedIdentifier['type']) ? (string) $verifiedIdentifier['type'] : '';
        $verifiedNormalized = isset($verifiedIdentifier['normalized']) ? trim((string) $verifiedIdentifier['normalized']) : '';
        $resolvedNames = function_exists('krepling_new_legacy_checkout_resolve_contact_name_parts')
            ? krepling_new_legacy_checkout_resolve_contact_name_parts($userDetail)
            : array(
                'full_name' => '',
                'first_name' => '',
                'last_name' => '',
            );
        $fullName = trim((string) ($resolvedNames['full_name'] ?? ''));
        $shouldResolveEmailFallback = false;
        $userEmail = $userVm && !empty($userVm->email)
            ? sanitize_email((string) $userVm->email)
            : '';
        $sessionEmail = function_exists('krepling_wc_session_login_email')
            ? sanitize_email((string) krepling_wc_session_login_email())
            : '';
        $wordpressAccountEmail = '';
        $nameParts = array(
            'first_name' => sanitize_text_field((string) ($resolvedNames['first_name'] ?? '')),
            'last_name' => sanitize_text_field((string) ($resolvedNames['last_name'] ?? '')),
        );
        $firstName = $hasFirstNameRequest && function_exists('krepling_request_string')
            ? krepling_request_string('billing_first_name')
            : krepling_new_legacy_checkout_customer_value('billing_first_name', 'get_billing_first_name');
        $lastName = $hasLastNameRequest && function_exists('krepling_request_string')
            ? krepling_request_string('billing_last_name')
            : krepling_new_legacy_checkout_customer_value('billing_last_name', 'get_billing_last_name');
        $email = $hasEmailRequest && function_exists('krepling_request_string')
            ? krepling_request_string('billing_email')
            : krepling_new_legacy_checkout_customer_value('billing_email', 'get_billing_email');
        $phone = $hasPhoneRequest && function_exists('krepling_request_string')
            ? krepling_request_string('billing_phone')
            : krepling_new_legacy_checkout_customer_value('billing_phone', 'get_billing_phone');

        if (
            !$hasFirstNameRequest &&
            $isAuthenticatedUser &&
            $nameParts['first_name'] !== ''
        ) {
            $firstName = $nameParts['first_name'];
        } elseif (!$hasFirstNameRequest && $firstName === '' && $nameParts['first_name'] !== '') {
            $firstName = $nameParts['first_name'];
        }

        if (
            !$hasLastNameRequest &&
            $isAuthenticatedUser &&
            $nameParts['last_name'] !== ''
        ) {
            $lastName = $nameParts['last_name'];
        } elseif (!$hasLastNameRequest && $lastName === '' && $nameParts['last_name'] !== '') {
            $lastName = $nameParts['last_name'];
        }

        if (!$hasEmailRequest) {
            if (function_exists('is_user_logged_in') && is_user_logged_in() && function_exists('wp_get_current_user')) {
                $currentUser = wp_get_current_user();

                if ($currentUser instanceof WP_User && !empty($currentUser->user_email)) {
                    $wordpressAccountEmail = sanitize_email((string) $currentUser->user_email);
                }
            }

            if ($isAuthenticatedUser && $userEmail !== '') {
                $email = $userEmail;
            } else {
                $shouldResolveEmailFallback = !function_exists('krepling_is_valid_email_address')
                    || !krepling_is_valid_email_address($email);
            }
        }

        if ($shouldResolveEmailFallback) {
            if ($userEmail !== '') {
                $email = $userEmail;
            } elseif ($wordpressAccountEmail !== '') {
                $email = $wordpressAccountEmail;
            } elseif ($sessionEmail !== '') {
                $email = $sessionEmail;
            } elseif (
                $verifiedType === 'email' &&
                function_exists('krepling_is_valid_email_address') &&
                krepling_is_valid_email_address($verifiedNormalized)
            ) {
                $email = $verifiedNormalized;
            }
        }

        if (!$hasPhoneRequest && $phone === '') {
            if ($userVm && !empty($userVm->phone)) {
                $phone = trim((string) $userVm->phone);
            } elseif ($verifiedType === 'phone' && $verifiedNormalized !== '') {
                $phone = $verifiedNormalized;
            }
        }

        return array(
            'first_name' => sanitize_text_field((string) $firstName),
            'last_name' => sanitize_text_field((string) $lastName),
            'email' => sanitize_email((string) $email),
            'phone' => sanitize_text_field((string) $phone),
        );
    }
}

