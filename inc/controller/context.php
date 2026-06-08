<?php
defined('ABSPATH') || exit;

function krepling_controller_default_context()
{
    return array(
        'request' => array(
            'get' => array(),
            'post' => array(),
            'action' => '',
        ),
        'gateway' => array(
            'api_keys' => array(),
        ),
        'cart' => array(
            'wc_cart' => null,
            'total' => '0.00',
            'subtotal' => '0.00',
            'shipping' => '0.00',
            'discount' => '0.00',
            'tax' => '0.00',
            'cart_data' => array(),
            'count_product' => 0,
        ),
    );
}

function &krepling_controller_context_store()
{
    static $context = null;

    if (!is_array($context)) {
        $context = krepling_controller_default_context();
    }

    return $context;
}

function krepling_controller_set_context(array $context)
{
    $store =& krepling_controller_context_store();
    $store = array_replace_recursive($store, $context);

    return $store;
}

function krepling_controller_context($path = null, $default = null)
{
    $context = krepling_controller_context_store();

    if ($path === null || $path === '') {
        return $context;
    }

    $segments = is_array($path) ? $path : explode('.', (string) $path);
    $value = $context;

    foreach ($segments as $segment) {
        if (!is_array($value) || !array_key_exists($segment, $value)) {
            return $default;
        }

        $value = $value[$segment];
    }

    return $value;
}

function krepling_controller_request_data($method = 'POST')
{
    $key = strtoupper((string) $method) === 'GET' ? 'get' : 'post';
    $data = krepling_controller_context(array('request', $key), null);

    return is_array($data) ? $data : array();
}

function krepling_controller_request_action()
{
    return (string) krepling_controller_context(array('request', 'action'), '');
}

function krepling_controller_api_keys()
{
    $apiKeys = krepling_controller_context(array('gateway', 'api_keys'), array());

    return is_array($apiKeys) ? $apiKeys : array();
}

function krepling_controller_cart_metric($key, $default = '')
{
    return krepling_controller_context(array('cart', (string) $key), $default);
}

function krepling_controller_cart_data()
{
    $cartData = krepling_controller_cart_metric('cart_data', array());

    return is_array($cartData) ? $cartData : array();
}

function krepling_controller_count_product()
{
    return absint(krepling_controller_cart_metric('count_product', 0));
}
