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
    define('KREPLING_GATEWAY_API_BASE', krepling_config_env_string('KREPLING_GATEWAY_API_BASE', 'https://krepling-gateway.krepling.com'));
}

if (!defined('KREPLING_STAGING_GATEWAY_API_BASE')) {
    define('KREPLING_STAGING_GATEWAY_API_BASE', krepling_config_env_string('KREPLING_STAGING_GATEWAY_API_BASE', ''));
}

if (!defined('KREPLING_IP_ADDRESS_API')) {
    define('KREPLING_IP_ADDRESS_API', krepling_config_env_string('KREPLING_IP_ADDRESS_API', 'https://ipinfo.io/json'));
}

if (!defined('KREPLING_GA_MEASUREMENT_ID')) {
    define('KREPLING_GA_MEASUREMENT_ID', krepling_config_env_string('KREPLING_GA_MEASUREMENT_ID', 'G-TSHZKNMZK0'));
}

// Default analytics consent stance: 'granted' (send by default, revocable via
// window.kreplingRevokeAnalyticsConsent()) or 'denied' (hold until granted).
if (!defined('KREPLING_GA_CONSENT_DEFAULT')) {
    define('KREPLING_GA_CONSENT_DEFAULT', krepling_config_env_string('KREPLING_GA_CONSENT_DEFAULT', 'granted'));
}

if (!defined('KREPLING_SERVICES_BASE')) {
    define('KREPLING_SERVICES_BASE', krepling_config_env_string('KREPLING_SERVICES_BASE', 'https://services.krepling.com'));
}

if (!defined('KREPLING_CHECKOUT_TOKENIZE_URL')) {
    define('KREPLING_CHECKOUT_TOKENIZE_URL', krepling_config_env_string('KREPLING_CHECKOUT_TOKENIZE_URL', 'https://pci.krepling.com/api/checkout/payment-method/tokenize/'));
}

if (!defined('KREPLING_HOSTED_FIELDS_IFRAME_ORIGIN')) {
    define('KREPLING_HOSTED_FIELDS_IFRAME_ORIGIN', krepling_config_env_string('KREPLING_HOSTED_FIELDS_IFRAME_ORIGIN', 'https://hosted-fields.krepling.com'));
}

// TODO: Move these Exchange Rate API configurations to Krepling BackendAPI
if (!defined('KREPLING_EXCHANGE_RATE_API_BASE')) {
    define('KREPLING_EXCHANGE_RATE_API_BASE', krepling_config_env_string('KREPLING_EXCHANGE_RATE_API_BASE', 'https://v6.exchangerate-api.com/v6'));
}

if (!defined('KREPLING_EXCHANGE_RATE_API_KEY')) {
    define('KREPLING_EXCHANGE_RATE_API_KEY', krepling_config_env_string('KREPLING_EXCHANGE_RATE_API_KEY', '27c2773712f3e422d9339c96'));
}
