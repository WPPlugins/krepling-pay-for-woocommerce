<?php
defined('ABSPATH') || exit;

function krepling_request_source($method = 'POST')
{
    $method = strtoupper((string) $method);
    $source = function_exists('krepling_controller_request_data')
        ? krepling_controller_request_data($method)
        : array();

    if (is_array($source) && !empty($source)) {
        return $source;
    }

    // phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended -- Shared request helper only reads request data; callers are responsible for nonce validation on mutating actions.
    if ($method === 'GET') {
        return isset($_GET) && is_array($_GET) ? wp_unslash($_GET) : array();
    }

    return isset($_POST) && is_array($_POST) ? wp_unslash($_POST) : array();
    // phpcs:enable WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended
}

function krepling_sanitize_request_array($value)
{
    if (!is_array($value)) {
        return sanitize_text_field(wp_unslash((string) $value));
    }

    $sanitized = array();

    foreach ($value as $key => $item) {
        $sanitizedKey = is_int($key) ? $key : sanitize_key((string) $key);
        $sanitized[$sanitizedKey] = krepling_sanitize_request_array($item);
    }

    return $sanitized;
}

function krepling_request_param($key, $method = 'POST', $default = null)
{
    $source = krepling_request_source($method);

    if (!isset($source[$key])) {
        return $default;
    }

    $value = $source[$key];

    if (is_array($value)) {
        return krepling_sanitize_request_array($value);
    }

    return wp_unslash((string) $value);
}

function krepling_request_string($key, $method = 'POST', $default = '')
{
    $value = krepling_request_param($key, $method, $default);

    if (is_array($value)) {
        return $default;
    }

    return trim(sanitize_text_field((string) $value));
}

/** The first non-empty POST value among $keys (sanitized, trimmed), or ''. */
function krepling_first_request_string(array $keys)
{
    foreach ($keys as $key) {
        $value = krepling_request_string($key);
        if ($value !== '') {
            return $value;
        }
    }

    return '';
}

function krepling_request_raw_string($key, $method = 'POST', $default = '')
{
    $value = krepling_request_param($key, $method, $default);

    if (is_array($value)) {
        return $default;
    }

    return trim((string) $value);
}

function krepling_request_checkout_post_data()
{
    static $parsedPostData = null;

    if (is_array($parsedPostData)) {
        return $parsedPostData;
    }

    $parsedPostData = array();
    $rawPostData = krepling_request_raw_string('post_data', 'POST', '');

    if ($rawPostData === '') {
        return $parsedPostData;
    }

    $decodedPostData = array();
    parse_str($rawPostData, $decodedPostData);

    if (is_array($decodedPostData)) {
        $parsedPostData = $decodedPostData;
    }

    return $parsedPostData;
}

function krepling_request_checkout_field($key)
{
    $source = krepling_request_source('POST');

    if (is_array($source) && array_key_exists($key, $source)) {
        $value = $source[$key];

        if (is_array($value)) {
            return array(
                'present' => true,
                'value' => '',
            );
        }

        return array(
            'present' => true,
            'value' => trim(sanitize_text_field((string) wp_unslash($value))),
        );
    }

    $parsedPostData = krepling_request_checkout_post_data();

    if (is_array($parsedPostData) && array_key_exists($key, $parsedPostData)) {
        $value = $parsedPostData[$key];

        if (is_array($value)) {
            return array(
                'present' => true,
                'value' => '',
            );
        }

        return array(
            'present' => true,
            'value' => trim(sanitize_text_field((string) wp_unslash($value))),
        );
    }

    return array(
        'present' => false,
        'value' => '',
    );
}

function krepling_request_email($key, $method = 'POST', $default = '')
{
    return sanitize_email((string) krepling_request_string($key, $method, $default));
}

function krepling_request_digits($key, $method = 'POST', $default = '')
{
    return preg_replace('/\D+/', '', (string) krepling_request_string($key, $method, $default));
}

function krepling_request_bool($key, $method = 'POST', $default = false)
{
    $value = krepling_request_param($key, $method, null);

    if ($value === null) {
        return (bool) $default;
    }

    if (is_bool($value)) {
        return $value;
    }

    $normalized = strtolower(trim((string) $value));

    if (in_array($normalized, array('1', 'true', 'yes', 'on'), true)) {
        return true;
    }

    if (in_array($normalized, array('0', 'false', 'no', 'off'), true)) {
        return false;
    }

    return (bool) $default;
}

function krepling_request_int($key, $method = 'POST', $default = 0)
{
    return absint(krepling_request_string($key, $method, (string) $default));
}

function krepling_request_int_array($key, $method = 'POST')
{
    $values = krepling_request_param($key, $method, array());

    if (!is_array($values)) {
        return array();
    }

    $normalized = array_map('absint', $values);

    return array_values(array_filter($normalized));
}
