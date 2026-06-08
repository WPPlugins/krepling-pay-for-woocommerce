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

function krepling_detect_card_type($cardNumber)
{
    $cardNumber = preg_replace('/\D+/', '', (string) $cardNumber);

    $patterns = array(
        'visa' => '/^4\d{12}(\d{3})?$/',
        'mastercard' => '/^(5[1-5]\d{14}|2(2(2[1-9]|[3-9]\d)|[3-6]\d{2}|7([01]\d|20))\d{12})$/',
        'discover' => '/^6(?:011|5\d{2})\d{12}$/',
        'amex' => '/^3[47]\d{13}$/',
        'diners' => '/^3(?:0[0-5]|[68]\d)\d{11}$/',
        'jcb' => '/^(?:2131|1800|35\d{3})\d{11}$/',
    );

    foreach ($patterns as $type => $pattern) {
        if (preg_match($pattern, $cardNumber)) {
            return $type;
        }
    }

    return '';
}

function krepling_passes_luhn($cardNumber)
{
    $cardNumber = preg_replace('/\D+/', '', (string) $cardNumber);
    $sum = 0;
    $alt = false;

    for ($i = strlen($cardNumber) - 1; $i >= 0; $i--) {
        $digit = (int) $cardNumber[$i];

        if ($alt) {
            $digit *= 2;
            if ($digit > 9) {
                $digit -= 9;
            }
        }

        $sum += $digit;
        $alt = !$alt;
    }

    return $cardNumber !== '' && $sum % 10 === 0;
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

function krepling_is_valid_expiry($expiry)
{
    $expiry = trim((string) $expiry);
    $matches = array();

    if (!preg_match('/^(\d{2})(?:\/)?(\d{2}|\d{4})$/', $expiry, $matches)) {
        return false;
    }

    return krepling_is_valid_expiry_parts($matches[1], $matches[2]);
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

function krepling_validate_card_payload($cardNumber, $expiry, $cvv, $cardHolderName, $providedCardType = '', $extra = array())
{
    $normalizedNumber = preg_replace('/\D+/', '', (string) $cardNumber);
    $normalizedCvv = preg_replace('/\D+/', '', (string) $cvv);
    $providedCardType = sanitize_key((string) $providedCardType);

    if ($normalizedNumber === '') {
        krepling_validation_error('Enter a valid card number', $extra);
    }

    if (!krepling_is_valid_expiry($expiry)) {
        krepling_validation_error('Enter a valid expiration date', $extra);
    }

    if (!preg_match('/^\d{3,4}$/', $normalizedCvv)) {
        krepling_validation_error('Enter a valid CVV or security code', $extra);
    }

    if (!krepling_is_valid_name($cardHolderName)) {
        krepling_validation_error("Enter your name exactly as it's written on your card", $extra);
    }

    $detectedCardType = krepling_detect_card_type($normalizedNumber);
    if ($detectedCardType === '' || !krepling_passes_luhn($normalizedNumber)) {
        krepling_validation_error('We accept only: Visa, American Express, MasterCard, Discover, JCB, Diners Club.', $extra);
    }

    if ($providedCardType !== '' && $providedCardType !== $detectedCardType) {
        krepling_validation_error('We accept only: Visa, American Express, MasterCard, Discover, JCB, Diners Club.', $extra);
    }

    return array(
        'number' => $normalizedNumber,
        'expiry' => trim((string) $expiry),
        'cvv' => $normalizedCvv,
        'card_holder_name' => trim((string) $cardHolderName),
        'card_type' => $detectedCardType,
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
