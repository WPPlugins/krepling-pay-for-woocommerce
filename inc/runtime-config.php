<?php
defined('ABSPATH') || exit;

if (!function_exists('krepling_config_env_string')) {
    function krepling_config_env_string($name, $default = '')
    {
        $value = getenv((string) $name);

        if ($value === false || $value === '') {
            return (string) $default;
        }

        return trim((string) $value);
    }
}

if (!function_exists('krepling_config_env_flag')) {
    function krepling_config_env_flag($name, $default = false)
    {
        if (defined((string) $name)) {
            return (bool) constant((string) $name);
        }

        $value = getenv((string) $name);
        if ($value === false || $value === '') {
            return (bool) $default;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }
}

if (!defined('KREPLING_DEBUG_API_LOGS')) {
    define('KREPLING_DEBUG_API_LOGS', krepling_config_env_flag('KREPLING_DEBUG_API_LOGS', false));
}

if (!defined('KREPLING_GATEWAY_API_BASE')) {
    define('KREPLING_GATEWAY_API_BASE', krepling_config_env_string('KREPLING_GATEWAY_API_BASE', 'https://krepling-gateway.xiyx.ai'));
}

if (!defined('KREPLING_STAGING_GATEWAY_API_BASE')) {
    define('KREPLING_STAGING_GATEWAY_API_BASE', krepling_config_env_string('KREPLING_STAGING_GATEWAY_API_BASE', 'https://krepling-gateway.staging.krepling.com'));
}

if (!defined('KREPLING_IP_ADDRESS_API')) {
    define('KREPLING_IP_ADDRESS_API', krepling_config_env_string('KREPLING_IP_ADDRESS_API', 'https://ipinfo.io/json'));
}

if (!defined('KREPLING_SERVICES_BASE')) {
    define('KREPLING_SERVICES_BASE', krepling_config_env_string('KREPLING_SERVICES_BASE', 'https://services.staging.krepling.xiyx.ai'));
}

// TODO: Move these Exchange Rate API configurations to Krepling BackendAPI
if (!defined('KREPLING_EXCHANGE_RATE_API_BASE')) {
    define('KREPLING_EXCHANGE_RATE_API_BASE', krepling_config_env_string('KREPLING_EXCHANGE_RATE_API_BASE', 'https://v6.exchangerate-api.com/v6'));
}

if (!defined('KREPLING_EXCHANGE_RATE_API_KEY')) {
    define('KREPLING_EXCHANGE_RATE_API_KEY', krepling_config_env_string('KREPLING_EXCHANGE_RATE_API_KEY', '27c2773712f3e422d9339c96'));
}
