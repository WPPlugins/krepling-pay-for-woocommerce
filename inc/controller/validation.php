<?php
defined('ABSPATH') || exit;

function krepling_validation_error($message, $extra = array(), $status = 422)
{
    krepling_fail_json($status, $message, $extra);
}

function krepling_is_valid_email_address($email)
{
    return !empty($email) && is_email($email);
}

function krepling_is_valid_name($name)
{
    return preg_match("/^[A-Za-z][A-Za-z' -]* [A-Za-z][A-Za-z' -]*$/", (string) $name) === 1;
}

function krepling_is_valid_phone_number($phone)
{
    $digits = preg_replace('/\D+/', '', (string) $phone);

    return (bool) preg_match('/^\d{7,15}$/', $digits);
}

function krepling_is_valid_country_dial_code($countryCode)
{
    return (bool) preg_match('/^\+?\d{1,4}$/', (string) $countryCode);
}

function krepling_normalize_country_dial_code($countryCode)
{
    $countryCode = preg_replace('/[^\d+]/', '', trim((string) $countryCode));

    if ($countryCode === '') {
        return '';
    }

    if ($countryCode[0] !== '+') {
        $countryCode = '+' . ltrim($countryCode, '+');
    }

    return krepling_is_valid_country_dial_code($countryCode) ? $countryCode : '';
}

function krepling_country_dial_code_from_iso2($countryIso2)
{
    $countryIso2 = strtoupper(substr(trim((string) $countryIso2), 0, 2));

    if ($countryIso2 === '' || !function_exists('WC')) {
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

    $callingCode = $wc->countries->get_country_calling_code($countryIso2);

    if (is_array($callingCode)) {
        $callingCode = reset($callingCode);
    }

    return krepling_normalize_country_dial_code($callingCode);
}

function krepling_build_phone_e164($phone, $countryCode)
{
    $phoneDigits = preg_replace('/\D+/', '', (string) $phone);
    $normalizedCountryCode = krepling_normalize_country_dial_code($countryCode);

    if ($phoneDigits === '' || $normalizedCountryCode === '') {
        return '';
    }

    return $normalizedCountryCode . $phoneDigits;
}

function krepling_is_valid_password($password)
{
    return (bool) preg_match('/^(?=.*\d)(?=.*[a-z])(?=.*[!@#$%&*]).{6,}$/', (string) $password);
}

function krepling_is_valid_expiry_parts($monthValue, $yearValue)
{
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

function krepling_validate_address_payload($address, $label = 'shipping', $extra = array())
{
    $prefix = strtolower((string) $label) === 'billing' ? 'billing' : 'shipping';

    if (empty($address['streetAddress1'])) {
        krepling_validation_error($prefix === 'billing' ? 'Enter your billing address' : 'Enter your shipping address', $extra);
    }

    if (empty($address['city'])) {
        krepling_validation_error('Enter your city', $extra);
    }

    if (empty($address['country'])) {
        krepling_validation_error('Select your country', $extra);
    }

    if (empty($address['zipCode'])) {
        krepling_validation_error('Enter your zip code', $extra);
    }

    if (empty($address['state'])) {
        krepling_validation_error('Select your state', $extra);
    }

    return $address;
}

/**
 * A newly entered card, as the hosted-fields iframe tokenized it (KRPL-564).
 *
 * The merchant page never holds the card number or security code: the browser posts
 * only the token identifiers plus brand, last 4 and expiry month/year. Fails (422)
 * when the identifiers are missing; there is no raw-card fallback.
 *
 * @return array{last4:string,expiry:string,card_holder_name:string,card_type:string,payment_method_id:string,customer_id:string}
 */
function krepling_validate_hosted_card_payload($cardHolderName, $extra = array())
{
    $paymentMethodId = krepling_first_request_string(array('payment_method_id', 'paymentMethodId', 'krepling_payment_method_id'));
    $customerId = krepling_first_request_string(array('customer_id', 'customerId', 'krepling_customer_id'));
    $cardType = sanitize_key(krepling_first_request_string(array('card_brand', 'payment_card_type', 'paymentCardType', 'card_type')));
    $last4 = substr(preg_replace('/\D+/', '', krepling_first_request_string(array('card_last4'))), -4);
    $expiryMonth = preg_replace('/\D+/', '', krepling_first_request_string(array('card_expiry_month')));
    $expiryYear = preg_replace('/\D+/', '', krepling_first_request_string(array('card_expiry_year')));

    if ($paymentMethodId === '' || $customerId === '') {
        krepling_validation_error(krepling_card_data_rejected_message(), $extra);
    }

    if (!krepling_is_valid_expiry_parts($expiryMonth, $expiryYear)) {
        krepling_validation_error('Enter a valid expiration date', $extra);
    }

    if (!krepling_is_valid_name($cardHolderName)) {
        krepling_validation_error("Enter your name exactly as it's written on your card", $extra);
    }

    return array(
        'last4' => $last4,
        'expiry' => str_pad(substr($expiryMonth, -2), 2, '0', STR_PAD_LEFT) . '/' . substr($expiryYear, -2),
        'card_holder_name' => trim((string) $cardHolderName),
        'card_type' => $cardType,
        'payment_method_id' => $paymentMethodId,
        'customer_id' => $customerId,
    );
}

function krepling_validate_wc_checkout_required_order_fields($extra = array(), $options = array())
{
    $requirePhone = !array_key_exists('require_phone', $options) || (bool) $options['require_phone'];
    $requiredFields = array(
        'billing_first_name' => array(
            'getter' => 'get_billing_first_name',
            'message' => 'First name is a required field',
        ),
        'billing_last_name' => array(
            'getter' => 'get_billing_last_name',
            'message' => 'Last name is a required field',
        ),
        'billing_email' => array(
            'getter' => 'get_billing_email',
            'message' => 'Email address is a required field',
        ),
        'billing_country' => array(
            'getter' => 'get_billing_country',
            'message' => 'Country is a required field',
        ),
        'billing_address_1' => array(
            'getter' => 'get_billing_address_1',
            'message' => 'Street address is a required field',
        ),
        'billing_city' => array(
            'getter' => 'get_billing_city',
            'message' => 'Town / City is a required field',
        ),
        'billing_state' => array(
            'getter' => 'get_billing_state',
            'message' => 'Province / State is a required field',
        ),
        'billing_postcode' => array(
            'getter' => 'get_billing_postcode',
            'message' => 'Postcode / ZIP is a required field',
        ),
    );

    if ($requirePhone) {
        $requiredFields['billing_phone'] = array(
            'getter' => 'get_billing_phone',
            'message' => 'Phone is a required field',
        );
    }

    $customer = null;
    if (function_exists('WC')) {
        $wc = WC();
        if ($wc && isset($wc->customer) && is_object($wc->customer)) {
            $customer = $wc->customer;
        }
    }

    foreach ($requiredFields as $requestKey => $fieldConfig) {
        $requestField = krepling_request_checkout_field($requestKey);
        $value = $requestField['value'];

        if (
            !$requestField['present'] &&
            $customer &&
            method_exists($customer, $fieldConfig['getter'])
        ) {
            $value = trim((string) $customer->{$fieldConfig['getter']}());
        }

        if (trim((string) $value) === '') {
            krepling_validation_error($fieldConfig['message'], $extra);
        }
    }
}
