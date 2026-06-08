<?php

defined('ABSPATH') || exit;

if (!function_exists('krepling_new_legacy_checkout_manual_shipping_address_payload')) {
    function krepling_new_legacy_checkout_manual_shipping_address_payload()
    {
        return function_exists('krepling_normalize_address_payload')
            ? krepling_normalize_address_payload(
                krepling_request_string('delivery_address_1'),
                krepling_request_string('delivery_address_2'),
                krepling_request_string('city'),
                krepling_request_string('state'),
                krepling_request_string('countryManually'),
                krepling_request_string('zip_code')
            )
            : [];
    }
}

if (!function_exists('krepling_new_legacy_checkout_manual_billing_address_payload')) {
    function krepling_new_legacy_checkout_manual_billing_address_payload()
    {
        return function_exists('krepling_normalize_address_payload')
            ? krepling_normalize_address_payload(
                krepling_request_string('billingAddress'),
                krepling_request_string('billingAddress1'),
                krepling_request_string('billingCity'),
                krepling_request_string('billingState'),
                krepling_request_string('billingCountry'),
                krepling_request_string('billingZip')
            )
            : [];
    }
}

if (!function_exists('krepling_new_legacy_checkout_has_manual_address_payload')) {
    function krepling_new_legacy_checkout_has_manual_address_payload()
    {
        $keys = [
            'delivery_address_1',
            'delivery_address_2',
            'city',
            'state',
            'countryManually',
            'zip_code',
            'billingAddress',
            'billingAddress1',
            'billingCity',
            'billingState',
            'billingCountry',
            'billingZip',
        ];

        if (!function_exists('krepling_request_string')) {
            return false;
        }

        foreach ($keys as $key) {
            if (trim((string) krepling_request_string($key)) !== '') {
                return true;
            }
        }

        return false;
    }
}

if (!function_exists('krepling_new_legacy_checkout_build_order_payload_from_manual_address')) {
    function krepling_new_legacy_checkout_build_order_payload_from_manual_address()
    {
        $contact = krepling_new_legacy_checkout_contact_payload();
        $shippingAddress = krepling_new_legacy_checkout_manual_shipping_address_payload();
        $billingAddress = function_exists('krepling_request_bool') && krepling_request_bool('is_sameBillingShipping')
            ? (function_exists('krepling_copy_billing_address_from_shipping')
                ? krepling_copy_billing_address_from_shipping($shippingAddress)
                : $shippingAddress)
            : krepling_new_legacy_checkout_manual_billing_address_payload();

        krepling_new_legacy_checkout_validate_contact_payload($contact);

        if (function_exists('krepling_validate_address_payload')) {
            $shippingAddress = krepling_validate_address_payload($shippingAddress, 'shipping');
            $billingAddress = krepling_validate_address_payload($billingAddress, 'billing');
        }

        return [
            'deliveryAddress' => $shippingAddress['streetAddress1'],
            'deliveryAddress1' => $shippingAddress['streetAddress2'],
            'deliveryZipCode' => $shippingAddress['zipCode'],
            'deliveryState' => $shippingAddress['state'],
            'deliveryCity' => $shippingAddress['city'],
            'deliveryCountry' => $shippingAddress['country'],
            'billingAddress' => $billingAddress['streetAddress1'],
            'billingAddress1' => $billingAddress['streetAddress2'],
            'billingZipCode' => $billingAddress['zipCode'],
            'billingState' => $billingAddress['state'],
            'billingCity' => $billingAddress['city'],
            'billingCountry' => $billingAddress['country'],
            'email' => $contact['email'],
            'phone_number' => $contact['phone'],
            'country_code' => function_exists('krepling_country_dial_code_from_iso2')
                ? preg_replace('/\D+/', '', (string) krepling_country_dial_code_from_iso2($billingAddress['country']))
                : '',
            'full_name' => trim($contact['first_name'] . ' ' . $contact['last_name']),
            'currency' => function_exists('krepling_current_charge_currency')
                ? krepling_current_charge_currency()
                : strtoupper((string) get_woocommerce_currency()),
        ];
    }
}

if (!function_exists('krepling_new_legacy_checkout_build_order_payload')) {
    function krepling_new_legacy_checkout_build_order_payload()
    {
        $firstName = krepling_new_legacy_checkout_customer_value('billing_first_name', 'get_billing_first_name');
        $lastName = krepling_new_legacy_checkout_customer_value('billing_last_name', 'get_billing_last_name');
        $email = krepling_new_legacy_checkout_customer_value('billing_email', 'get_billing_email');
        $phone = krepling_new_legacy_checkout_customer_value('billing_phone', 'get_billing_phone');
        $billing = krepling_new_legacy_checkout_address_payload('billing');
        $shipping = krepling_new_legacy_checkout_address_payload('shipping');
        $countryCode = function_exists('krepling_wc_block_payment_country_dial_code')
            ? krepling_wc_block_payment_country_dial_code($billing['country'])
            : '';

        if (
            $shipping['address1'] === '' ||
            $shipping['city'] === '' ||
            $shipping['country'] === '' ||
            $shipping['postcode'] === ''
        ) {
            $shipping = $billing;
        }

        $countryCode = preg_replace('/[^\d]/', '', (string) $countryCode);

        return [
            'deliveryAddress' => $shipping['address1'],
            'deliveryAddress1' => $shipping['address2'],
            'deliveryZipCode' => $shipping['postcode'],
            'deliveryState' => $shipping['state'],
            'deliveryCity' => $shipping['city'],
            'deliveryCountry' => $shipping['country'],
            'billingAddress' => $billing['address1'],
            'billingAddress1' => $billing['address2'],
            'billingZipCode' => $billing['postcode'],
            'billingState' => $billing['state'],
            'billingCity' => $billing['city'],
            'billingCountry' => $billing['country'],
            'email' => sanitize_email($email),
            'phone_number' => preg_replace('/\D+/', '', (string) $phone),
            'country_code' => $countryCode,
            'full_name' => trim($firstName . ' ' . $lastName),
            'currency' => function_exists('krepling_current_charge_currency')
                ? krepling_current_charge_currency()
                : strtoupper((string) get_woocommerce_currency()),
        ];
    }
}

if (!function_exists('krepling_new_legacy_checkout_build_order_payload_from_saved_address')) {
    function krepling_new_legacy_checkout_build_order_payload_from_saved_address(array $auth, $selectedAddress)
    {
        $userDetail = isset($auth['user_detail']) && is_object($auth['user_detail']) ? $auth['user_detail'] : null;
        $userVm = ($userDetail && isset($userDetail->userVM) && is_object($userDetail->userVM))
            ? $userDetail->userVM
            : null;
        $contact = krepling_new_legacy_checkout_contact_payload();
        $shippingAddress = [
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

        if (
            $billingAddress['address1'] === '' ||
            $billingAddress['city'] === '' ||
            $billingAddress['country'] === '' ||
            $billingAddress['zipCode'] === '' ||
            $billingAddress['state'] === ''
        ) {
            $billingAddress = $shippingAddress;
        }

        krepling_new_legacy_checkout_validate_contact_payload($contact);
        $countryCode = $userVm && !empty($userVm->countryCode)
            ? preg_replace('/\D+/', '', (string) $userVm->countryCode)
            : (
                function_exists('krepling_country_dial_code_from_iso2')
                    ? preg_replace('/\D+/', '', (string) krepling_country_dial_code_from_iso2($billingAddress['country']))
                    : ''
            );

        return [
            'deliveryAddress' => $shippingAddress['address1'],
            'deliveryAddress1' => $shippingAddress['address2'],
            'deliveryZipCode' => $shippingAddress['zipCode'],
            'deliveryState' => $shippingAddress['state'],
            'deliveryCity' => $shippingAddress['city'],
            'deliveryCountry' => $shippingAddress['country'],
            'billingAddress' => $billingAddress['address1'],
            'billingAddress1' => $billingAddress['address2'],
            'billingZipCode' => $billingAddress['zipCode'],
            'billingState' => $billingAddress['state'],
            'billingCity' => $billingAddress['city'],
            'billingCountry' => $billingAddress['country'],
            'email' => $contact['email'],
            'phone_number' => $contact['phone'],
            'country_code' => $countryCode,
            'full_name' => trim($contact['first_name'] . ' ' . $contact['last_name']),
            'currency' => function_exists('krepling_current_charge_currency')
                ? krepling_current_charge_currency()
                : strtoupper((string) get_woocommerce_currency()),
        ];
    }
}

if (!function_exists('krepling_new_legacy_checkout_order_from_request')) {
    function krepling_new_legacy_checkout_order_from_request($auth = null)
    {
        $postedOrderId = function_exists('krepling_request_int')
            ? absint(krepling_request_int('order_id'))
            : 0;
        $selectedAddressId = function_exists('krepling_request_int')
            ? absint(krepling_request_int('addressId'))
            : 0;

        if ($postedOrderId > 0) {
            $existingOrder = wc_get_order($postedOrderId);

            if ($existingOrder instanceof WC_Order) {
                return $existingOrder;
            }
        }

        if ($selectedAddressId > 0) {
            if (!is_array($auth)) {
                $auth = function_exists('krepling_require_checkout_authentication')
                    ? krepling_require_checkout_authentication([
                        'allow_missing_user_id' => true,
                        'context' => 'legacy_order_from_request',
                    ])
                    : null;
            }

            if (function_exists('krepling_debug_log')) {
                // TODO: remove temporary legacy order-from-request auth logging after saved-card legacy checkout is stable.
                krepling_debug_log('legacy_order_from_request_auth', [
                    'selected_address_id' => $selectedAddressId,
                    'auth_present' => is_array($auth),
                    'auth_user_id' => is_array($auth) ? absint($auth['user_id'] ?? 0) : 0,
                    'login_email' => is_array($auth) ? (string) ($auth['login_email'] ?? '') : '',
                    'token_present' => is_array($auth) ? !empty($auth['token']) : false,
                ]);
            }

            if (!is_array($auth) || !function_exists('krepling_require_checkout_address_by_id')) {
                return null;
            }

            $selectedAddress = krepling_require_checkout_address_by_id(
                $auth['user_detail'],
                $selectedAddressId,
                'Select the delivery address to make payment'
            );
            $orderData = krepling_new_legacy_checkout_build_order_payload_from_saved_address($auth, $selectedAddress);

            if (
                !function_exists('krepling_Get_Or_Create_Pending_Order') ||
                $orderData['deliveryAddress'] === '' ||
                $orderData['email'] === ''
            ) {
                return null;
            }

            $createdOrder = krepling_Get_Or_Create_Pending_Order($orderData);
            $createdOrderId = isset($createdOrder['orderId']) ? absint($createdOrder['orderId']) : 0;

            return $createdOrderId > 0 ? wc_get_order($createdOrderId) : null;
        }

        if (krepling_new_legacy_checkout_has_manual_address_payload()) {
            $orderData = krepling_new_legacy_checkout_build_order_payload_from_manual_address();
            $createdOrder = function_exists('krepling_Get_Or_Create_Pending_Order')
                ? krepling_Get_Or_Create_Pending_Order($orderData)
                : [];
            $createdOrderId = isset($createdOrder['orderId']) ? absint($createdOrder['orderId']) : 0;

            return $createdOrderId > 0 ? wc_get_order($createdOrderId) : null;
        }

        if (!function_exists('krepling_validate_wc_checkout_required_order_fields')) {
            return null;
        }

        krepling_validate_wc_checkout_required_order_fields([], ['require_phone' => false]);

        $orderData = krepling_new_legacy_checkout_build_order_payload();
        $createdOrder = function_exists('krepling_Get_Or_Create_Pending_Order')
            ? krepling_Get_Or_Create_Pending_Order($orderData)
            : [];
        $createdOrderId = isset($createdOrder['orderId']) ? absint($createdOrder['orderId']) : 0;

        return $createdOrderId > 0 ? wc_get_order($createdOrderId) : null;
    }
}
