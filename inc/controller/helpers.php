<?php
defined('ABSPATH') || exit;
require_once __DIR__ . '/context.php';
require_once __DIR__ . '/response.php';
require_once __DIR__ . '/request.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/validation.php';
require_once __DIR__ . '/gateway-client.php';

if (!function_exists('krepling_debug_api_logs_enabled')) {
    function krepling_debug_api_logs_enabled()
    {
        if (defined('KREPLING_DEBUG_API_LOGS')) {
            return (bool) KREPLING_DEBUG_API_LOGS;
        }

        $value = getenv('KREPLING_DEBUG_API_LOGS');
        if ($value === false || $value === '') {
            return false;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }
}

if (!function_exists('krepling_debug_enabled')) {
    function krepling_debug_enabled()
    {
        // Opt-in only (KREPLING_DEBUG_API_LOGS). Many hosts turn on WP_DEBUG_LOG by default,
        // and following it wrote several lines (some with shopper emails) on every page load.
        return krepling_debug_api_logs_enabled();
    }
}

if (!function_exists('krepling_log_debug_message')) {
    function krepling_log_debug_message($message)
    {
        if (!krepling_debug_enabled()) {
            return;
        }

        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug logging is gated behind plugin debug flags.
        error_log((string) $message);
    }
}

if (!function_exists('krepling_debug_log_key_is_sensitive')) {
    function krepling_debug_log_key_is_sensitive($key)
    {
        $lowerKey = strtolower((string) $key);

        if ($lowerKey === '') {
            return false;
        }

        if (preg_match('/(?:_present|_length|_count|_source|_status|_status_code|_keys)$/', $lowerKey)) {
            return false;
        }

        foreach (array(
            'authorization',
            'bearer',
            'cardnumber',
            'card_number',
            'card_num',
            'cardnum',
            'security_code',
            'securitycode',
            'cardtoken',
            'card_token',
            'cvv',
            'cvc',
            'nonce',
            'password',
            'secret',
            'shoppertoken',
            'shopper_token',
            'token',
            'usertoken',
            'user_token',
        ) as $needle) {
            if (strpos($lowerKey, $needle) !== false) {
                return true;
            }
        }

        return false;
    }
}

if (!function_exists('krepling_debug_log_key_should_decode_json')) {
    function krepling_debug_log_key_should_decode_json($key)
    {
        $lowerKey = strtolower((string) $key);

        foreach (array('body', 'payload', 'request', 'response', 'html', 'markup') as $needle) {
            if (strpos($lowerKey, $needle) !== false) {
                return true;
            }
        }

        return false;
    }
}

if (!function_exists('krepling_debug_log_sanitize_string')) {
    function krepling_debug_log_sanitize_string($value, $key = '')
    {
        $stringValue = (string) $value;

        if ($stringValue === '') {
            return '';
        }

        if (krepling_debug_log_key_is_sensitive($key)) {
            return '***redacted***';
        }

        if (krepling_debug_log_key_should_decode_json($key)) {
            $decoded = json_decode($stringValue, true);
            if (json_last_error() === JSON_ERROR_NONE && (is_array($decoded) || is_object($decoded))) {
                return krepling_debug_sanitize_for_log($decoded, $key);
            }
        }

        $normalized = preg_replace('/\s+/', ' ', $stringValue);
        $normalized = is_string($normalized) ? trim($normalized) : $stringValue;
        $limit = 512;

        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            if (mb_strlen($normalized) > $limit) {
                return mb_substr($normalized, 0, $limit) . '... [truncated len:' . mb_strlen($normalized) . ']';
            }

            return $normalized;
        }

        if (strlen($normalized) > $limit) {
            return substr($normalized, 0, $limit) . '... [truncated len:' . strlen($normalized) . ']';
        }

        return $normalized;
    }
}

if (!function_exists('krepling_debug_sanitize_for_log')) {
    function krepling_debug_sanitize_for_log($data, $key = '')
    {
        if (is_array($data)) {
            $sanitized = array();

            foreach ($data as $childKey => $childValue) {
                $sanitized[$childKey] = krepling_debug_sanitize_for_log(
                    $childValue,
                    is_scalar($childKey) ? (string) $childKey : ''
                );
            }

            return $sanitized;
        }

        if (is_object($data)) {
            return krepling_debug_sanitize_for_log((array) $data, $key);
        }

        if (is_string($data)) {
            return krepling_debug_log_sanitize_string($data, $key);
        }

        if (is_scalar($data) || $data === null) {
            return krepling_debug_log_key_is_sensitive($key) ? '***redacted***' : $data;
        }

        return krepling_debug_log_sanitize_string(wp_json_encode($data), $key);
    }
}

if (!function_exists('krepling_debug_build_log_suffix')) {
    function krepling_debug_build_log_suffix($data = null)
    {
        $sanitized = krepling_debug_sanitize_for_log($data);

        if (is_array($sanitized) || is_object($sanitized)) {
            return wp_json_encode($sanitized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return (string) $sanitized;
    }
}

if (!function_exists('krepling_debug_log')) {
    function krepling_debug_log($label, $data = null)
    {
        if (!krepling_debug_enabled()) {
            return;
        }

        $encoded = krepling_debug_build_log_suffix($data);
        krepling_log_debug_message('[KREPLING DEBUG] ' . $label . ($encoded !== '' ? ' => ' . $encoded : ''));
    }
}

if (!function_exists('krepling_exchange_rate_api_base')) {
    function krepling_exchange_rate_api_base()
    {
        if (defined('KREPLING_EXCHANGE_RATE_API_BASE') && KREPLING_EXCHANGE_RATE_API_BASE) {
            return untrailingslashit((string) KREPLING_EXCHANGE_RATE_API_BASE);
        }

        $env = getenv('KREPLING_EXCHANGE_RATE_API_BASE');
        if ($env) {
            return untrailingslashit((string) $env);
        }

        return 'https://v6.exchangerate-api.com/v6';
    }
}

if (!function_exists('krepling_exchange_rate_api_key')) {
    function krepling_exchange_rate_api_key()
    {
        if (defined('KREPLING_EXCHANGE_RATE_API_KEY') && KREPLING_EXCHANGE_RATE_API_KEY) {
            return trim((string) KREPLING_EXCHANGE_RATE_API_KEY);
        }

        $env = getenv('KREPLING_EXCHANGE_RATE_API_KEY');
        return $env ? trim((string) $env) : '';
    }
}

if (!function_exists('krepling_exchange_rate_api_enabled')) {
    function krepling_exchange_rate_api_enabled()
    {
        return krepling_exchange_rate_api_key() !== '';
    }
}

if (!function_exists('krepling_exchange_rate_api_latest')) {
    function krepling_exchange_rate_api_latest($baseCurrency)
    {
        $apiKey = krepling_exchange_rate_api_key();
        $apiBase = krepling_exchange_rate_api_base();
        $baseCurrency = strtoupper(sanitize_text_field((string) $baseCurrency));

        if ($apiKey === '') {
            return new WP_Error('krepling_exchange_rate_api_missing_key', 'ExchangeRate-API key is not configured.');
        }

        if ($baseCurrency === '') {
            return new WP_Error('krepling_exchange_rate_api_missing_base', 'Exchange base currency is missing.');
        }

        $url = $apiBase . '/latest/' . rawurlencode($baseCurrency);
        $headers = array(
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $apiKey,
        );

        if (function_exists('krepling_debug_log')) {
            krepling_debug_log('exchange_rate_api.request', array(
                'method' => 'GET',
                'url' => $url,
                'base_currency' => $baseCurrency,
                'headers' => array(
                    'Accept' => $headers['Accept'],
                    'Authorization' => '***present***',
                ),
                'authorization_present' => true,
                'authorization_scheme' => 'Bearer',
                'authorization_token_length' => strlen($apiKey),
            ));
        }

        $response = wp_remote_get($url, array(
            'timeout' => 25,
            'headers' => $headers,
        ));
        $response = krepling_normalize_transport_error($response, 'exchange rate GET');

        if (function_exists('krepling_debug_log')) {
            if (is_wp_error($response)) {
                krepling_debug_log('exchange_rate_api.response', array(
                    'wp_error' => true,
                    'code' => $response->get_error_code(),
                    'message' => $response->get_error_message(),
                    'data' => $response->get_error_data(),
                ));
            } else {
                krepling_debug_log('exchange_rate_api.response', array(
                    'wp_error' => false,
                    'status_code' => wp_remote_retrieve_response_code($response),
                    'body' => wp_remote_retrieve_body($response),
                ));
            }
        }

        return $response;
    }
}

function krepling_service_proxy_or_error($path, array $payload)
{
    $response = krepling_services_json_request('POST', $path, $payload, true);

    if (is_wp_error($response)) {
        krepling_fail_json(502, $response->get_error_message(), [
            'error_data' => $response->get_error_data(),
        ]);
    }

    $statusCode = (int) wp_remote_retrieve_response_code($response);
    $rawBody = (string) wp_remote_retrieve_body($response);
    $body = json_decode($rawBody, true);

    if ($rawBody === '' && in_array($statusCode, [200, 201, 202, 204], true)) {
        $body = array();
    }

    if (!is_array($body)) {
        krepling_fail_json(502, 'Invalid response from krepling-services.');
    }

    if (!isset($body['__http_status'])) {
        $body['__http_status'] = $statusCode;
    }

    return $body;
}

function krepling_service_decode_raw_body_payload($rawBody)
{
    if (!is_string($rawBody) || trim($rawBody) === '') {
        return array();
    }

    $candidates = array_values(array_unique(array_filter([
        trim($rawBody),
        trim(html_entity_decode($rawBody, ENT_QUOTES | ENT_HTML5, 'UTF-8')),
        trim(stripslashes($rawBody)),
    ], static function ($candidate) {
        return is_string($candidate) && $candidate !== '';
    })));

    foreach ($candidates as $candidate) {
        $decoded = json_decode($candidate, true);

        if (is_array($decoded) && !empty($decoded)) {
            return $decoded;
        }

        if (is_string($decoded) && trim($decoded) !== '') {
            $nestedCandidates = array_values(array_unique(array_filter([
                trim($decoded),
                trim(html_entity_decode($decoded, ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                trim(stripslashes($decoded)),
            ], static function ($nestedCandidate) {
                return is_string($nestedCandidate) && $nestedCandidate !== '';
            })));

            foreach ($nestedCandidates as $nestedCandidate) {
                $decodedNested = json_decode($nestedCandidate, true);

                if (is_array($decodedNested) && !empty($decodedNested)) {
                    return $decodedNested;
                }
            }
        }
    }

    return array();
}

function krepling_service_normalize_upstream_payload($payload)
{
    if (
        is_array($payload) &&
        isset($payload['raw_body']) &&
        is_string($payload['raw_body']) &&
        $payload['raw_body'] !== ''
    ) {
        $decoded = krepling_service_decode_raw_body_payload($payload['raw_body']);

        if (is_array($decoded) && !empty($decoded)) {
            return $decoded;
        }
    }

    return is_array($payload) ? $payload : array();
}

function krepling_service_maybe_decode_nested_array_payload($value)
{
    if (is_array($value)) {
        return $value;
    }

    if (is_object($value)) {
        $value = json_decode(wp_json_encode($value), true);
        return is_array($value) ? $value : array();
    }

    if (!is_string($value) || trim($value) === '') {
        return array();
    }

    $decoded = krepling_service_decode_raw_body_payload($value);
    return is_array($decoded) ? $decoded : array();
}

function krepling_service_extract_upstream_data(array $serviceBody)
{
    if (isset($serviceBody['data']) && is_array($serviceBody['data'])) {
        $upstream = krepling_service_normalize_upstream_payload($serviceBody['data']);
    } else {
        $upstream = krepling_service_normalize_upstream_payload($serviceBody);
    }

    if (!is_array($upstream)) {
        $upstream = array();
    }

    if (isset($serviceBody['__http_status']) && !isset($upstream['__http_status'])) {
        $upstream['__http_status'] = (int) $serviceBody['__http_status'];
    }

    return $upstream;
}

function krepling_service_extract_status(array $upstream, $default = 500)
{
    if (isset($upstream['status'])) {
        return (int) $upstream['status'];
    }

    if (isset($upstream['__http_status'])) {
        return (int) $upstream['__http_status'];
    }

    return (int) $default;
}

function krepling_service_extract_message(array $upstream, $default = 'Request failed.')
{
    if (!empty($upstream['message'])) {
        return (string) $upstream['message'];
    }

    if (!empty($upstream['detail']) && is_string($upstream['detail'])) {
        return (string) $upstream['detail'];
    }

    return (string) $default;
}

function krepling_service_private_upstream($path, array $payload)
{
    $serviceBody = krepling_service_proxy_or_error($path, $payload);
    return krepling_service_extract_upstream_data($serviceBody);
}

function krepling_service_private_response($path, array $payload)
{
    return krepling_service_proxy_or_error($path, $payload);
}

function krepling_service_extract_array_value(array $upstream, $key, $default = array())
{
    return (isset($upstream[$key]) && is_array($upstream[$key])) ? $upstream[$key] : $default;
}

function krepling_user_vm_key_variants($key)
{
    $variants = array((string) $key, ucfirst((string) $key));
    $explicitVariants = array(
        'userId' => array('UserId', 'id', 'Id'),
        'customerId' => array('CustomerId'),
        'userName' => array('UserName'),
        'zipCode' => array('ZipCode'),
        'countryCode' => array('CountryCode'),
        'isKreplingFast' => array('IsKreplingFast'),
        'isDefault' => array('IsDefault'),
        'addressId' => array('AddressId'),
        'cardType' => array('CardType'),
        'isPhoneVerified' => array('IsPhoneVerified'),
        'isEmailVerified' => array('IsEmailVerified'),
        'phoneSetDefault' => array('PhoneSetDefault'),
        'emailSetDefault' => array('EmailSetDefault'),
        'checkoutAddress' => array('CheckoutAddress'),
        'companyFullName' => array('CompanyFullName'),
        'billingAddress' => array('BillingAddress'),
        'billingAddress1' => array('BillingAddress1'),
        'billingAddress2' => array('BillingAddress2'),
        'billingZip' => array('BillingZip'),
        'billingCity' => array('BillingCity'),
        'billingState' => array('BillingState'),
        'billingCountry' => array('BillingCountry'),
    );

    if (isset($explicitVariants[$key]) && is_array($explicitVariants[$key])) {
        $variants = array_merge($variants, $explicitVariants[$key]);
    }

    return array_values(array_unique(array_filter(array_map('strval', $variants))));
}

function krepling_direct_account_login_upstream($loginEmail, $secret, $browserName, $context = 'checkout')
{
    $loginEmail = sanitize_email((string) $loginEmail);
    $secret = trim((string) $secret);
    $browserName = sanitize_text_field((string) $browserName);

    if (!function_exists('krepling_services_json_request') || !is_email($loginEmail) || $secret === '') {
        return array();
    }

    $response = krepling_services_json_request(
        'POST',
        '/account/login',
        array(
            'UserName'   => $loginEmail,
            'Password'   => $secret,
            'RememberMe' => false,
            'Browser'    => $browserName !== '' ? $browserName : 'Krepling Checkout',
            'Id'         => 0,
            'userAgent'  => wp_json_encode(array(
                'context' => (string) $context,
            )),
        ),
        false
    );

    if (is_wp_error($response)) {
        return array(
            'status' => 500,
            'message' => $response->get_error_message(),
        );
    }

    $statusCode = (int) wp_remote_retrieve_response_code($response);
    $body = wp_remote_retrieve_body($response);
    $decoded = json_decode((string) $body, true);

    if (is_array($decoded)) {
        $decoded = krepling_service_extract_upstream_data($decoded);
    }

    if (!is_array($decoded)) {
        return array(
            'status' => $statusCode > 0 ? $statusCode : 500,
            'message' => 'Invalid or empty direct login response',
        );
    }

    if (!isset($decoded['status']) && $statusCode > 0) {
        $decoded['status'] = $statusCode;
    }

    return krepling_service_normalize_upstream_payload($decoded);
}

function krepling_extract_authenticated_session_token_from_service(array $loginUpstream)
{
    $candidates = [
        isset($loginUpstream['token']) ? (string) $loginUpstream['token'] : '',
        isset($loginUpstream['Token']) ? (string) $loginUpstream['Token'] : '',
        isset($loginUpstream['userToken']) ? (string) $loginUpstream['userToken'] : '',
        isset($loginUpstream['UserToken']) ? (string) $loginUpstream['UserToken'] : '',
    ];

    if (isset($loginUpstream['user_detail']) && is_array($loginUpstream['user_detail'])) {
        $userDetail = $loginUpstream['user_detail'];
        $userVm = (isset($userDetail['userVM']) && is_array($userDetail['userVM']))
            ? $userDetail['userVM']
            : ((isset($userDetail['UserVM']) && is_array($userDetail['UserVM'])) ? $userDetail['UserVM'] : []);

        $candidates[] = isset($userDetail['token']) ? (string) $userDetail['token'] : '';
        $candidates[] = isset($userDetail['Token']) ? (string) $userDetail['Token'] : '';
        $candidates[] = isset($userDetail['userToken']) ? (string) $userDetail['userToken'] : '';
        $candidates[] = isset($userDetail['UserToken']) ? (string) $userDetail['UserToken'] : '';
        $candidates[] = isset($userVm['token']) ? (string) $userVm['token'] : '';
        $candidates[] = isset($userVm['Token']) ? (string) $userVm['Token'] : '';
        $candidates[] = isset($userVm['userToken']) ? (string) $userVm['userToken'] : '';
        $candidates[] = isset($userVm['UserToken']) ? (string) $userVm['UserToken'] : '';
    }

    foreach ($candidates as $candidate) {
        $candidate = trim($candidate);
        if ($candidate !== '') {
            return $candidate;
        }
    }

    return '';
}

function krepling_extract_authenticated_shopper_token_from_service(array $loginUpstream)
{
    $candidates = [
        isset($loginUpstream['shopperToken']) ? (string) $loginUpstream['shopperToken'] : '',
        isset($loginUpstream['ShopperToken']) ? (string) $loginUpstream['ShopperToken'] : '',
        isset($loginUpstream['token']) ? (string) $loginUpstream['token'] : '',
        isset($loginUpstream['Token']) ? (string) $loginUpstream['Token'] : '',
        isset($loginUpstream['userToken']) ? (string) $loginUpstream['userToken'] : '',
        isset($loginUpstream['UserToken']) ? (string) $loginUpstream['UserToken'] : '',
    ];

    if (isset($loginUpstream['user_detail']) && is_array($loginUpstream['user_detail'])) {
        $userDetail = $loginUpstream['user_detail'];
        $userVm = (isset($userDetail['userVM']) && is_array($userDetail['userVM']))
            ? $userDetail['userVM']
            : ((isset($userDetail['UserVM']) && is_array($userDetail['UserVM'])) ? $userDetail['UserVM'] : []);

        $candidates[] = isset($userDetail['shopperToken']) ? (string) $userDetail['shopperToken'] : '';
        $candidates[] = isset($userDetail['ShopperToken']) ? (string) $userDetail['ShopperToken'] : '';
        $candidates[] = isset($userVm['shopperToken']) ? (string) $userVm['shopperToken'] : '';
        $candidates[] = isset($userVm['ShopperToken']) ? (string) $userVm['ShopperToken'] : '';
        $candidates[] = isset($userDetail['token']) ? (string) $userDetail['token'] : '';
        $candidates[] = isset($userDetail['Token']) ? (string) $userDetail['Token'] : '';
        $candidates[] = isset($userDetail['userToken']) ? (string) $userDetail['userToken'] : '';
        $candidates[] = isset($userDetail['UserToken']) ? (string) $userDetail['UserToken'] : '';
        $candidates[] = isset($userVm['token']) ? (string) $userVm['token'] : '';
        $candidates[] = isset($userVm['Token']) ? (string) $userVm['Token'] : '';
        $candidates[] = isset($userVm['userToken']) ? (string) $userVm['userToken'] : '';
        $candidates[] = isset($userVm['UserToken']) ? (string) $userVm['UserToken'] : '';
    }

    foreach ($candidates as $candidate) {
        $candidate = trim((string) $candidate);
        if ($candidate !== '') {
            return $candidate;
        }
    }

    return '';
}

function krepling_extract_authenticated_session_token_candidates_from_user_detail($userDetail)
{
    $candidates = array();

    if (is_object($userDetail)) {
        $userDetail = json_decode(wp_json_encode($userDetail), true);
    }

    if (!is_array($userDetail)) {
        return $candidates;
    }

    $userVm = (isset($userDetail['userVM']) && is_array($userDetail['userVM']))
        ? $userDetail['userVM']
        : ((isset($userDetail['UserVM']) && is_array($userDetail['UserVM'])) ? $userDetail['UserVM'] : array());

    $tokenMap = array(
        'user_detail.token' => isset($userDetail['token']) ? (string) $userDetail['token'] : '',
        'user_detail.Token' => isset($userDetail['Token']) ? (string) $userDetail['Token'] : '',
        'user_detail.userToken' => isset($userDetail['userToken']) ? (string) $userDetail['userToken'] : '',
        'user_detail.UserToken' => isset($userDetail['UserToken']) ? (string) $userDetail['UserToken'] : '',
        'user_vm.token' => isset($userVm['token']) ? (string) $userVm['token'] : '',
        'user_vm.Token' => isset($userVm['Token']) ? (string) $userVm['Token'] : '',
        'user_vm.userToken' => isset($userVm['userToken']) ? (string) $userVm['userToken'] : '',
        'user_vm.UserToken' => isset($userVm['UserToken']) ? (string) $userVm['UserToken'] : '',
    );

    foreach ($tokenMap as $source => $token) {
        $token = trim($token);
        if ($token !== '' && !isset($candidates[$source])) {
            $candidates[$source] = $token;
        }
    }

    return $candidates;
}

function krepling_extract_authenticated_user_secret_from_service(array $loginUpstream)
{
    $candidates = [
        isset($loginUpstream['temporaryPassword']) ? (string) $loginUpstream['temporaryPassword'] : '',
        isset($loginUpstream['TemporaryPassword']) ? (string) $loginUpstream['TemporaryPassword'] : '',
        isset($loginUpstream['temproryPassword']) ? (string) $loginUpstream['temproryPassword'] : '',
        isset($loginUpstream['TemproryPassword']) ? (string) $loginUpstream['TemproryPassword'] : '',
    ];

    if (isset($loginUpstream['user_detail']) && is_array($loginUpstream['user_detail'])) {
        $userDetail = $loginUpstream['user_detail'];
        $userVm = (isset($userDetail['userVM']) && is_array($userDetail['userVM']))
            ? $userDetail['userVM']
            : ((isset($userDetail['UserVM']) && is_array($userDetail['UserVM'])) ? $userDetail['UserVM'] : []);

        $candidates[] = isset($userDetail['password']) ? (string) $userDetail['password'] : '';
        $candidates[] = isset($userDetail['Password']) ? (string) $userDetail['Password'] : '';
        $candidates[] = isset($userVm['password']) ? (string) $userVm['password'] : '';
        $candidates[] = isset($userVm['Password']) ? (string) $userVm['Password'] : '';
        $candidates[] = isset($userVm['userPassword']) ? (string) $userVm['userPassword'] : '';
        $candidates[] = isset($userVm['UserPassword']) ? (string) $userVm['UserPassword'] : '';
    }

    foreach ($candidates as $candidate) {
        $candidate = trim($candidate);
        if ($candidate !== '') {
            return $candidate;
        }
    }

    return '';
}

function krepling_extract_authenticated_user_id_from_service(array $loginUpstream)
{
    $candidates = array();

    if (isset($loginUpstream['user_detail']) && is_array($loginUpstream['user_detail'])) {
        $userDetail = $loginUpstream['user_detail'];
        $userVm = (isset($userDetail['userVM']) && is_array($userDetail['userVM']))
            ? $userDetail['userVM']
            : ((isset($userDetail['UserVM']) && is_array($userDetail['UserVM'])) ? $userDetail['UserVM'] : array());

        foreach (array('userId', 'UserId', 'id', 'Id') as $key) {
            if (isset($userVm[$key])) {
                $candidates[] = absint($userVm[$key]);
            }

            if (isset($userDetail[$key])) {
                $candidates[] = absint($userDetail[$key]);
            }
        }
    }

    $userCheckoutVm = (isset($loginUpstream['userCheckoutVM']) && is_array($loginUpstream['userCheckoutVM']))
        ? $loginUpstream['userCheckoutVM']
        : ((isset($loginUpstream['UserCheckoutVM']) && is_array($loginUpstream['UserCheckoutVM']))
            ? $loginUpstream['UserCheckoutVM']
            : array());

    foreach (array('userId', 'UserId', 'id', 'Id') as $key) {
        if (isset($userCheckoutVm[$key])) {
            $candidates[] = absint($userCheckoutVm[$key]);
        }
    }

    foreach ($candidates as $candidate) {
        if ($candidate > 0) {
            return $candidate;
        }
    }

    return 0;
}

function krepling_normalize_authenticated_user_detail_payload($userDetail, array $sources = array())
{
    if (is_object($userDetail)) {
        $userDetail = json_decode(wp_json_encode($userDetail), true);
    }

    $userDetail = is_array($userDetail) ? $userDetail : array();
    if (isset($userDetail['userVM'])) {
        $decodedUserVm = krepling_service_maybe_decode_nested_array_payload($userDetail['userVM']);
        if (!empty($decodedUserVm)) {
            $userDetail['userVM'] = $decodedUserVm;
        }
    }
    if (isset($userDetail['UserVM'])) {
        $decodedUserVm = krepling_service_maybe_decode_nested_array_payload($userDetail['UserVM']);
        if (!empty($decodedUserVm)) {
            $userDetail['UserVM'] = $decodedUserVm;
        }
    }
    if (isset($userDetail['paymentMethodVM'])) {
        $decodedPaymentMethodVm = krepling_service_maybe_decode_nested_array_payload($userDetail['paymentMethodVM']);
        if (!empty($decodedPaymentMethodVm)) {
            $userDetail['paymentMethodVM'] = $decodedPaymentMethodVm;
        }
    }
    if (isset($userDetail['PaymentMethodVM'])) {
        $decodedPaymentMethodVm = krepling_service_maybe_decode_nested_array_payload($userDetail['PaymentMethodVM']);
        if (!empty($decodedPaymentMethodVm)) {
            $userDetail['PaymentMethodVM'] = $decodedPaymentMethodVm;
        }
    }
    $userVm = (isset($userDetail['userVM']) && is_array($userDetail['userVM']))
        ? $userDetail['userVM']
        : ((isset($userDetail['UserVM']) && is_array($userDetail['UserVM'])) ? $userDetail['UserVM'] : array());
    $fallbackUserVm = array();
    $fallbackPaymentMethods = array();
    $fallbackCheckoutAddresses = array();
    $mergeCheckoutAddressPool = static function (array $currentAddresses, array $nextAddresses) {
        $normalizedNextAddresses = array_values(array_filter(array_map('krepling_normalize_authenticated_checkout_address_entry', $nextAddresses)));

        if (empty($normalizedNextAddresses)) {
            return $currentAddresses;
        }

        if (empty($currentAddresses)) {
            return $normalizedNextAddresses;
        }

        return function_exists('krepling_merge_authenticated_checkout_addresses')
            ? krepling_merge_authenticated_checkout_addresses($currentAddresses, $normalizedNextAddresses)
            : array_merge($currentAddresses, $normalizedNextAddresses);
    };
    $mergePaymentMethodPool = static function (array $currentMethods, array $nextMethods) {
        $normalizedNextMethods = array_values(array_filter(array_map('krepling_normalize_authenticated_payment_method_entry', $nextMethods)));

        if (empty($normalizedNextMethods)) {
            return $currentMethods;
        }

        if (empty($currentMethods)) {
            return $normalizedNextMethods;
        }

        return function_exists('krepling_merge_authenticated_payment_methods')
            ? krepling_merge_authenticated_payment_methods($currentMethods, $normalizedNextMethods)
            : array_merge($currentMethods, $normalizedNextMethods);
    };

    $knownUserVmKeys = array(
        'userId',
        'customerId',
        'email',
        'password',
        'userName',
        'fullName',
        'address',
        'address2',
        'city',
        'state',
        'country',
        'zipCode',
        'phone',
        'countryCode',
        'merchantId',
        'isKreplingFast',
        'isDefault',
        'addressId',
        'cardType',
        'isPhoneVerified',
        'isEmailVerified',
        'phoneSetDefault',
        'emailSetDefault',
        'checkoutAddress',
        'companyFullName',
        'billingAddress',
        'billingAddress1',
        'billingAddress2',
        'billingZip',
        'billingCity',
        'billingState',
        'billingCountry',
    );

    foreach ($knownUserVmKeys as $key) {
        $variants = function_exists('krepling_user_vm_key_variants')
            ? krepling_user_vm_key_variants($key)
            : array($key, ucfirst($key));

        foreach ($variants as $variantKey) {
            if (!array_key_exists($key, $userVm) && array_key_exists($variantKey, $userVm)) {
                $userVm[$key] = $userVm[$variantKey];
                break;
            }
        }

        if (array_key_exists($key, $userDetail) && !array_key_exists($key, $userVm)) {
            $userVm[$key] = $userDetail[$key];
        } elseif (!array_key_exists($key, $userVm)) {
            foreach ($variants as $variantKey) {
                if (array_key_exists($variantKey, $userDetail)) {
                    $userVm[$key] = $userDetail[$variantKey];
                    break;
                }
            }
        }
    }

    foreach ($sources as $source) {
        if (is_object($source)) {
            $source = json_decode(wp_json_encode($source), true);
        }

        if (!is_array($source)) {
            continue;
        }

        if (isset($source['user_detail']) && is_array($source['user_detail'])) {
            $sourceUserDetail = $source['user_detail'];
            if (isset($sourceUserDetail['userVM'])) {
                $decodedSourceUserVm = krepling_service_maybe_decode_nested_array_payload($sourceUserDetail['userVM']);
                if (!empty($decodedSourceUserVm)) {
                    $sourceUserDetail['userVM'] = $decodedSourceUserVm;
                }
            }
            if (isset($sourceUserDetail['UserVM'])) {
                $decodedSourceUserVm = krepling_service_maybe_decode_nested_array_payload($sourceUserDetail['UserVM']);
                if (!empty($decodedSourceUserVm)) {
                    $sourceUserDetail['UserVM'] = $decodedSourceUserVm;
                }
            }
            $sourceUserVm = (isset($sourceUserDetail['userVM']) && is_array($sourceUserDetail['userVM']))
                ? $sourceUserDetail['userVM']
                : ((isset($sourceUserDetail['UserVM']) && is_array($sourceUserDetail['UserVM']))
                    ? $sourceUserDetail['UserVM']
                    : array());

            if (isset($sourceUserDetail['paymentMethodVM']) && is_array($sourceUserDetail['paymentMethodVM'])) {
                $fallbackPaymentMethods = $mergePaymentMethodPool($fallbackPaymentMethods, $sourceUserDetail['paymentMethodVM']);
            } elseif (isset($sourceUserDetail['PaymentMethodVM']) && is_array($sourceUserDetail['PaymentMethodVM'])) {
                $fallbackPaymentMethods = $mergePaymentMethodPool($fallbackPaymentMethods, $sourceUserDetail['PaymentMethodVM']);
            }

            if (isset($sourceUserVm['checkoutAddress']) && is_array($sourceUserVm['checkoutAddress'])) {
                $fallbackCheckoutAddresses = $mergeCheckoutAddressPool($fallbackCheckoutAddresses, $sourceUserVm['checkoutAddress']);
            } elseif (isset($sourceUserDetail['checkoutAddress']) && is_array($sourceUserDetail['checkoutAddress'])) {
                $fallbackCheckoutAddresses = $mergeCheckoutAddressPool($fallbackCheckoutAddresses, $sourceUserDetail['checkoutAddress']);
            }

            foreach ($knownUserVmKeys as $key) {
                $variants = function_exists('krepling_user_vm_key_variants')
                    ? krepling_user_vm_key_variants($key)
                    : array($key, ucfirst($key));

                foreach ($variants as $variantKey) {
                    if (!array_key_exists($key, $sourceUserVm) && array_key_exists($variantKey, $sourceUserVm)) {
                        $sourceUserVm[$key] = $sourceUserVm[$variantKey];
                        break;
                    }
                }

                if (array_key_exists($key, $sourceUserVm) && !array_key_exists($key, $fallbackUserVm)) {
                    $fallbackUserVm[$key] = $sourceUserVm[$key];
                }

                if (
                    array_key_exists($key, $sourceUserDetail) &&
                    !array_key_exists($key, $fallbackUserVm)
                ) {
                    $fallbackUserVm[$key] = $sourceUserDetail[$key];
                } elseif (!array_key_exists($key, $fallbackUserVm)) {
                    foreach ($variants as $variantKey) {
                        if (array_key_exists($variantKey, $sourceUserDetail)) {
                            $fallbackUserVm[$key] = $sourceUserDetail[$variantKey];
                            break;
                        }
                    }
                }
            }
        }

        $sourceUserCheckoutVm = (isset($source['userCheckoutVM']) && is_array($source['userCheckoutVM']))
            ? $source['userCheckoutVM']
            : ((isset($source['UserCheckoutVM']) && is_array($source['UserCheckoutVM']))
                ? $source['UserCheckoutVM']
                : array());

        if (!empty($sourceUserCheckoutVm)) {
            foreach ($knownUserVmKeys as $key) {
                $variants = function_exists('krepling_user_vm_key_variants')
                    ? krepling_user_vm_key_variants($key)
                    : array($key, ucfirst($key));

                foreach ($variants as $variantKey) {
                    if (!array_key_exists($key, $sourceUserCheckoutVm) && array_key_exists($variantKey, $sourceUserCheckoutVm)) {
                        $sourceUserCheckoutVm[$key] = $sourceUserCheckoutVm[$variantKey];
                        break;
                    }
                }

                if (array_key_exists($key, $sourceUserCheckoutVm) && !array_key_exists($key, $fallbackUserVm)) {
                    $fallbackUserVm[$key] = $sourceUserCheckoutVm[$key];
                }
            }

            if (isset($sourceUserCheckoutVm['checkoutAddress']) && is_array($sourceUserCheckoutVm['checkoutAddress'])) {
                $fallbackCheckoutAddresses = $mergeCheckoutAddressPool($fallbackCheckoutAddresses, $sourceUserCheckoutVm['checkoutAddress']);
            }
        }

        if (isset($source['paymentMethodVM']) && is_array($source['paymentMethodVM'])) {
            $fallbackPaymentMethods = $mergePaymentMethodPool($fallbackPaymentMethods, $source['paymentMethodVM']);
        } elseif (isset($source['PaymentMethodVM']) && is_array($source['PaymentMethodVM'])) {
            $fallbackPaymentMethods = $mergePaymentMethodPool($fallbackPaymentMethods, $source['PaymentMethodVM']);
        }
    }

    if (!empty($fallbackUserVm)) {
        foreach ($fallbackUserVm as $key => $value) {
            $currentValue = $userVm[$key] ?? null;
            $isCurrentEmpty = $currentValue === null || $currentValue === '' || $currentValue === array();

            if (in_array($key, array('userId', 'addressId'), true) && absint($currentValue) <= 0) {
                $isCurrentEmpty = true;
            }

            if ($isCurrentEmpty && $value !== null && $value !== '' && $value !== array()) {
                $userVm[$key] = $value;
            }
        }
    }

    if (empty($fallbackCheckoutAddresses)) {
        if (isset($userDetail['checkoutAddress']) && is_array($userDetail['checkoutAddress'])) {
            $fallbackCheckoutAddresses = $userDetail['checkoutAddress'];
        } elseif (isset($fallbackUserVm['checkoutAddress']) && is_array($fallbackUserVm['checkoutAddress'])) {
            $fallbackCheckoutAddresses = $fallbackUserVm['checkoutAddress'];
        }
    }

    $primaryCheckoutAddresses = isset($userVm['checkoutAddress']) && is_array($userVm['checkoutAddress'])
        ? $userVm['checkoutAddress']
        : array();

    if (!empty($fallbackCheckoutAddresses)) {
        $userVm['checkoutAddress'] = !empty($primaryCheckoutAddresses)
            ? krepling_merge_authenticated_checkout_addresses($primaryCheckoutAddresses, $fallbackCheckoutAddresses)
            : array_values(array_filter(array_map('krepling_normalize_authenticated_checkout_address_entry', $fallbackCheckoutAddresses)));
    } elseif (!isset($userVm['checkoutAddress']) || !is_array($userVm['checkoutAddress'])) {
        $userVm['checkoutAddress'] = array();
    }

    if (!empty($userVm)) {
        $userDetail['userVM'] = $userVm;
    }

    $primaryPaymentMethods = isset($userDetail['paymentMethodVM']) && is_array($userDetail['paymentMethodVM'])
        ? krepling_filter_deleted_payment_methods($userDetail['paymentMethodVM'])
        : array();

    if (!empty($primaryPaymentMethods)) {
        $userDetail['paymentMethodVM'] = $primaryPaymentMethods;
    }

    if (!empty($fallbackPaymentMethods)) {
        $userDetail['paymentMethodVM'] = !empty($primaryPaymentMethods)
            ? krepling_filter_deleted_payment_methods(
                krepling_merge_authenticated_payment_methods($primaryPaymentMethods, $fallbackPaymentMethods)
            )
            : krepling_filter_deleted_payment_methods($fallbackPaymentMethods);
    }

    if (
        (!isset($userDetail['userVM']) || !is_array($userDetail['userVM']) || empty($userDetail['userVM']['userId'])) &&
        !empty($userDetail['paymentMethodVM']) &&
        is_array($userDetail['paymentMethodVM'])
    ) {
        foreach ($userDetail['paymentMethodVM'] as $paymentMethodEntry) {
            if (!is_array($paymentMethodEntry)) {
                continue;
            }

            $paymentMethodUserId = absint($paymentMethodEntry['userId'] ?? ($paymentMethodEntry['UserId'] ?? 0));
            if ($paymentMethodUserId <= 0) {
                continue;
            }

            if (!isset($userDetail['userVM']) || !is_array($userDetail['userVM'])) {
                $userDetail['userVM'] = array();
            }

            $userDetail['userVM']['userId'] = $paymentMethodUserId;
            break;
        }
    }

    return $userDetail;
}

function krepling_normalize_authenticated_payment_method_entry($paymentMethod)
{
    if (is_object($paymentMethod)) {
        $paymentMethod = json_decode(wp_json_encode($paymentMethod), true);
    }

    return is_array($paymentMethod) ? $paymentMethod : array();
}

function krepling_filter_deleted_payment_methods(array $paymentMethods)
{
    $deletedIds = function_exists('krepling_wc_session_deleted_payment_method_ids')
        ? krepling_wc_session_deleted_payment_method_ids()
        : [];

    $normalizedMethods = array_values(array_filter(array_map(
        'krepling_normalize_authenticated_payment_method_entry',
        $paymentMethods
    )));

    if (empty($deletedIds)) {
        return $normalizedMethods;
    }

    $deletedMap = array_fill_keys(array_map('strval', $deletedIds), true);

    return array_values(array_filter($normalizedMethods, static function ($paymentMethod) use ($deletedMap) {
        $cardId = sanitize_text_field((string) ($paymentMethod['cardId'] ?? ''));

        return $cardId === '' || !isset($deletedMap[$cardId]);
    }));
}

function krepling_normalize_authenticated_checkout_address_entry($address)
{
    if (is_object($address)) {
        $address = json_decode(wp_json_encode($address), true);
    }

    if (!is_array($address)) {
        return array();
    }

    $hasExplicitBillingFields = false;
    $explicitBillingFieldKeys = array(
        'billingAddress',
        'billingAddress1',
        'billingAddress2',
        'billingCity',
        'billingState',
        'billingCountry',
        'billingZip',
        'billingZipCode',
        'BillingAddress',
        'BillingAddress1',
        'BillingAddress2',
        'BillingCity',
        'BillingState',
        'BillingCountry',
        'BillingZip',
        'BillingZipCode',
    );

    foreach ($explicitBillingFieldKeys as $billingFieldKey) {
        if (!array_key_exists($billingFieldKey, $address)) {
            continue;
        }

        $billingFieldValue = $address[$billingFieldKey];

        if (is_bool($billingFieldValue)) {
            continue;
        }

        if (is_array($billingFieldValue) || is_object($billingFieldValue)) {
            if (!empty($billingFieldValue)) {
                $hasExplicitBillingFields = true;
                break;
            }

            continue;
        }

        if (trim((string) $billingFieldValue) !== '') {
            $hasExplicitBillingFields = true;
            break;
        }
    }

    $rawBillingAddress = $address['billingAddress'] ?? null;
    $rawBillingAddress1 = $address['billingAddress1'] ?? null;

    if (
        array_key_exists('billingAddress', $address) &&
        !is_bool($rawBillingAddress) &&
        !is_array($rawBillingAddress) &&
        !is_object($rawBillingAddress) &&
        trim((string) $rawBillingAddress) !== ''
    ) {
        if (
            !isset($address['billingAddress2']) &&
            array_key_exists('billingAddress1', $address) &&
            !is_bool($rawBillingAddress1) &&
            !is_array($rawBillingAddress1) &&
            !is_object($rawBillingAddress1) &&
            trim((string) $rawBillingAddress1) !== ''
        ) {
            $address['billingAddress2'] = $rawBillingAddress1;
        }

        $address['billingAddress1'] = $rawBillingAddress;
    }

    $aliasMap = array(
        'id' => array('Id'),
        'streetAddress1' => array('StreetAddress1', 'line1'),
        'streetAddress2' => array('StreetAddress2', 'line2'),
        'city' => array('City'),
        'state' => array('State'),
        'country' => array('Country'),
        'zipCode' => array('ZipCode', 'postalCode', 'zip'),
        'billingAddress' => array('BillingAddress'),
        'billingAddress1' => array('BillingAddress1'),
        'billingAddress2' => array('BillingAddress2'),
        'billingCity' => array('BillingCity'),
        'billingState' => array('BillingState'),
        'billingCountry' => array('BillingCountry'),
        'billingZipCode' => array('BillingZipCode', 'billingZipCode'),
        'billingZip' => array('BillingZip', 'BillingZipCode', 'billingZipCode'),
    );

    foreach ($aliasMap as $normalizedKey => $aliases) {
        if (isset($address[$normalizedKey])) {
            continue;
        }

        foreach ($aliases as $alias) {
            if (!isset($address[$alias])) {
                continue;
            }

            $address[$normalizedKey] = $address[$alias];
            break;
        }
    }

    if (!isset($address['id']) && isset($address['Id'])) {
        $address['id'] = $address['Id'];
    }

    if (!isset($address['streetAddress1']) && isset($address['line1'])) {
        $address['streetAddress1'] = $address['line1'];
    }

    if (!isset($address['streetAddress2']) && isset($address['line2'])) {
        $address['streetAddress2'] = $address['line2'];
    }

    if (!isset($address['zipCode'])) {
        if (isset($address['postalCode'])) {
            $address['zipCode'] = $address['postalCode'];
        } elseif (isset($address['zip'])) {
            $address['zipCode'] = $address['zip'];
        }
    }

    if (!isset($address['billingAddress'])) {
        $address['billingAddress'] = true;
    }

    if (empty($address['billingAddress1']) && !empty($address['streetAddress1'])) {
        $address['billingAddress1'] = $address['streetAddress1'];
    }

    if (empty($address['billingAddress2']) && !empty($address['streetAddress2'])) {
        $address['billingAddress2'] = $address['streetAddress2'];
    }

    if (empty($address['billingCity']) && !empty($address['city'])) {
        $address['billingCity'] = $address['city'];
    }

    if (empty($address['billingState']) && !empty($address['state'])) {
        $address['billingState'] = $address['state'];
    }

    if (empty($address['billingCountry']) && !empty($address['country'])) {
        $address['billingCountry'] = $address['country'];
    }

    if (empty($address['billingZip'])) {
        if (!empty($address['billingZipCode'])) {
            $address['billingZip'] = $address['billingZipCode'];
        } elseif (!empty($address['zipCode'])) {
            $address['billingZip'] = $address['zipCode'];
        }
    }

    $address['__billing_fields_from_shipping'] = !$hasExplicitBillingFields;

    return $address;
}

function krepling_merge_authenticated_checkout_addresses(array $primaryAddresses, array $fallbackAddresses)
{
    $mergedAddresses = array();
    $fallbackById = array();
    $fallbackBySignature = array();
    $billingFieldKeys = array(
        'billingAddress',
        'billingAddress1',
        'billingAddress2',
        'billingCity',
        'billingState',
        'billingCountry',
        'billingZip',
        'billingZipCode',
    );
    $billingMatchesShipping = static function (array $address) {
        $normalize = static function ($value) {
            return strtolower(trim((string) $value));
        };

        $shipping = array(
            $normalize($address['streetAddress1'] ?? ''),
            $normalize($address['streetAddress2'] ?? ''),
            $normalize($address['city'] ?? ''),
            $normalize($address['state'] ?? ''),
            $normalize($address['country'] ?? ''),
            $normalize($address['zipCode'] ?? ''),
        );
        $billing = array(
            $normalize($address['billingAddress1'] ?? ''),
            $normalize($address['billingAddress2'] ?? ''),
            $normalize($address['billingCity'] ?? ''),
            $normalize($address['billingState'] ?? ''),
            $normalize($address['billingCountry'] ?? ''),
            $normalize($address['billingZip'] ?? ($address['billingZipCode'] ?? '')),
        );

        foreach ($billing as $value) {
            if ($value !== '') {
                return $billing === $shipping;
            }
        }

        return true;
    };
    $buildSignature = static function (array $address) {
        $parts = array(
            sanitize_text_field((string) ($address['streetAddress1'] ?? '')),
            sanitize_text_field((string) ($address['streetAddress2'] ?? '')),
            sanitize_text_field((string) ($address['city'] ?? '')),
            sanitize_text_field((string) ($address['state'] ?? '')),
            sanitize_text_field((string) ($address['country'] ?? '')),
            sanitize_text_field((string) ($address['zipCode'] ?? '')),
            sanitize_text_field((string) ($address['billingAddress1'] ?? '')),
            sanitize_text_field((string) ($address['billingAddress2'] ?? '')),
            sanitize_text_field((string) ($address['billingCity'] ?? '')),
            sanitize_text_field((string) ($address['billingState'] ?? '')),
            sanitize_text_field((string) ($address['billingCountry'] ?? '')),
            sanitize_text_field((string) ($address['billingZip'] ?? ($address['billingZipCode'] ?? ''))),
        );

        return implode('|', $parts);
    };

    foreach ($fallbackAddresses as $address) {
        $address = krepling_normalize_authenticated_checkout_address_entry($address);

        if (empty($address)) {
            continue;
        }

        $addressId = absint($address['id'] ?? ($address['Id'] ?? 0));
        if ($addressId > 0) {
            $fallbackById[$addressId] = $address;
            continue;
        }

        $signature = $buildSignature($address);
        if ($signature !== '') {
            $fallbackBySignature[$signature] = $address;
        }
    }

    foreach ($primaryAddresses as $address) {
        $address = krepling_normalize_authenticated_checkout_address_entry($address);

        if (empty($address)) {
            continue;
        }

        $addressId = absint($address['id'] ?? ($address['Id'] ?? 0));
        $signature = $buildSignature($address);
        $fallback = array();

        if ($addressId > 0 && isset($fallbackById[$addressId])) {
            $fallback = $fallbackById[$addressId];
            unset($fallbackById[$addressId]);
        } elseif ($signature !== '' && isset($fallbackBySignature[$signature])) {
            $fallback = $fallbackBySignature[$signature];
            unset($fallbackBySignature[$signature]);
        }

        if (!empty($fallback)) {
            $addressBillingFromShipping = !empty($address['__billing_fields_from_shipping']);
            $fallbackHasExplicitBilling = empty($fallback['__billing_fields_from_shipping']);
            $addressBillingSameAsShipping = $billingMatchesShipping($address);
            $fallbackBillingSameAsShipping = $billingMatchesShipping($fallback);

            foreach ($fallback as $key => $value) {
                $currentValue = $address[$key] ?? null;
                $isCurrentEmpty = $currentValue === null || $currentValue === '' || $currentValue === array();
                $isAuthoritativeFallbackField = in_array($key, array(
                    'isDefault',
                    'IsDefault',
                    'label',
                    'eta',
                ), true);
                $shouldPromoteExplicitFallbackBilling = (
                    ($addressBillingFromShipping || $addressBillingSameAsShipping) &&
                    $fallbackHasExplicitBilling &&
                    !$fallbackBillingSameAsShipping &&
                    in_array($key, $billingFieldKeys, true) &&
                    $value !== null &&
                    $value !== '' &&
                    $value !== array()
                );

                if (
                    ($isCurrentEmpty || $isAuthoritativeFallbackField || $shouldPromoteExplicitFallbackBilling) &&
                    $value !== null &&
                    $value !== '' &&
                    $value !== array()
                ) {
                    $address[$key] = $value;
                }
            }

            if (($addressBillingFromShipping || $addressBillingSameAsShipping) && $fallbackHasExplicitBilling && !$fallbackBillingSameAsShipping) {
                $address['__billing_fields_from_shipping'] = false;
            }
        }

        $mergedAddresses[] = $address;
    }

    foreach ($fallbackById as $address) {
        $mergedAddresses[] = $address;
    }

    foreach ($fallbackBySignature as $address) {
        $mergedAddresses[] = $address;
    }

    return $mergedAddresses;
}

function krepling_apply_authoritative_checkout_addresses(array $authoritativeAddresses, array $supplementalAddresses = array())
{
    $buildSignature = static function (array $address) {
        $parts = array(
            sanitize_text_field((string) ($address['streetAddress1'] ?? '')),
            sanitize_text_field((string) ($address['streetAddress2'] ?? '')),
            sanitize_text_field((string) ($address['city'] ?? '')),
            sanitize_text_field((string) ($address['state'] ?? '')),
            sanitize_text_field((string) ($address['country'] ?? '')),
            sanitize_text_field((string) ($address['zipCode'] ?? '')),
            sanitize_text_field((string) ($address['billingAddress1'] ?? '')),
            sanitize_text_field((string) ($address['billingAddress2'] ?? '')),
            sanitize_text_field((string) ($address['billingCity'] ?? '')),
            sanitize_text_field((string) ($address['billingState'] ?? '')),
            sanitize_text_field((string) ($address['billingCountry'] ?? '')),
            sanitize_text_field((string) ($address['billingZip'] ?? ($address['billingZipCode'] ?? ''))),
        );

        return implode('|', $parts);
    };

    $authoritativeKeys = array();

    foreach ($authoritativeAddresses as $address) {
        $address = krepling_normalize_authenticated_checkout_address_entry($address);

        if (empty($address)) {
            continue;
        }

        $addressId = absint($address['id'] ?? ($address['Id'] ?? 0));
        if ($addressId > 0) {
            $authoritativeKeys['id:' . $addressId] = true;
            continue;
        }

        $signature = $buildSignature($address);
        if ($signature !== '') {
            $authoritativeKeys['sig:' . $signature] = true;
        }
    }

    $merged = krepling_merge_authenticated_checkout_addresses($authoritativeAddresses, $supplementalAddresses);

    return array_values(array_filter($merged, static function ($address) use ($authoritativeKeys, $buildSignature) {
        $address = krepling_normalize_authenticated_checkout_address_entry($address);

        if (empty($address)) {
            return false;
        }

        $addressId = absint($address['id'] ?? ($address['Id'] ?? 0));
        if ($addressId > 0) {
            return !empty($authoritativeKeys['id:' . $addressId]);
        }

        $signature = $buildSignature($address);
        return $signature !== '' && !empty($authoritativeKeys['sig:' . $signature]);
    }));
}

function krepling_merge_authenticated_payment_methods(array $primaryMethods, array $fallbackMethods)
{
    $mergedMethods = array();
    $fallbackByCardId = array();

    foreach ($fallbackMethods as $paymentMethod) {
        $paymentMethod = krepling_normalize_authenticated_payment_method_entry($paymentMethod);

        if (empty($paymentMethod)) {
            continue;
        }

        $cardId = isset($paymentMethod['cardId']) ? trim((string) $paymentMethod['cardId']) : '';
        if ($cardId !== '') {
            $fallbackByCardId[$cardId] = $paymentMethod;
        }
    }

    foreach ($primaryMethods as $paymentMethod) {
        $paymentMethod = krepling_normalize_authenticated_payment_method_entry($paymentMethod);

        if (empty($paymentMethod)) {
            continue;
        }

        $cardId = isset($paymentMethod['cardId']) ? trim((string) $paymentMethod['cardId']) : '';
        if ($cardId !== '' && isset($fallbackByCardId[$cardId])) {
            foreach ($fallbackByCardId[$cardId] as $key => $value) {
                $currentValue = $paymentMethod[$key] ?? null;
                $isCurrentEmpty = $currentValue === null || $currentValue === '' || $currentValue === array();

                if ($isCurrentEmpty && $value !== null && $value !== '' && $value !== array()) {
                    $paymentMethod[$key] = $value;
                }
            }

            unset($fallbackByCardId[$cardId]);
        }

        $mergedMethods[] = $paymentMethod;
    }

    foreach ($fallbackByCardId as $paymentMethod) {
        $mergedMethods[] = $paymentMethod;
    }

    return $mergedMethods;
}

function krepling_recent_post_payment_attached_payment_methods_source($loginEmail = '')
{
    if (!function_exists('krepling_wc_session_get')) {
        return array();
    }

    $sessionMarker = krepling_wc_session_get('krepling_new_legacy_signup_created', array());
    $loginEmail = sanitize_email((string) $loginEmail);

    if (!is_array($sessionMarker) || empty($sessionMarker['attached_payment_methods'])) {
        return array();
    }

    if (
        $loginEmail !== '' &&
        !empty($sessionMarker['login_email']) &&
        strcasecmp($loginEmail, sanitize_email((string) $sessionMarker['login_email'])) !== 0
    ) {
        return array();
    }

    $paymentMethods = is_array($sessionMarker['attached_payment_methods'])
        ? krepling_filter_deleted_payment_methods($sessionMarker['attached_payment_methods'])
        : array();

    if (empty($paymentMethods)) {
        return array();
    }

    return array(
        'paymentMethodVM' => $paymentMethods,
    );
}

function krepling_recent_post_payment_attached_addresses_source($loginEmail = '')
{
    if (!function_exists('krepling_wc_session_get')) {
        return array();
    }

    $sessionMarker = krepling_wc_session_get('krepling_new_legacy_signup_created', array());
    $loginEmail = sanitize_email((string) $loginEmail);

    if (!is_array($sessionMarker) || empty($sessionMarker['attached_addresses'])) {
        return array();
    }

    if (
        $loginEmail !== '' &&
        !empty($sessionMarker['login_email']) &&
        strcasecmp($loginEmail, sanitize_email((string) $sessionMarker['login_email'])) !== 0
    ) {
        return array();
    }

    $addresses = is_array($sessionMarker['attached_addresses'])
        ? array_values(array_filter(array_map('krepling_normalize_authenticated_checkout_address_entry', $sessionMarker['attached_addresses'])))
        : array();

    if (empty($addresses)) {
        return array();
    }

    return array(
        'user_detail' => array(
            'userVM' => array(
                'checkoutAddress' => $addresses,
            ),
        ),
    );
}

function krepling_store_authenticated_user_session_from_service(array $loginUpstream, $browserName, $deviceLocation, $fallbackEmail = '', array $options = array())
{
    $options = wp_parse_args($options, array(
        'skip_account_login_exchange' => false,
        'store_shopper_token' => true,
        'session_token_source' => '',
    ));
    $token = krepling_extract_authenticated_session_token_from_service($loginUpstream);
    $initialToken = $token;
    $shopperTokenSource = $loginUpstream;
    $shopperToken = krepling_extract_authenticated_shopper_token_from_service($shopperTokenSource);
    $userDetail = krepling_service_extract_array_value($loginUpstream, 'user_detail', array());
    $secret = krepling_extract_authenticated_user_secret_from_service($loginUpstream);
    $sessionTokenSource = trim((string) $options['session_token_source']) !== ''
        ? trim((string) $options['session_token_source'])
        : 'otp_data_token';
    $exchangeToken = '';

    if ($token === '' || empty($userDetail)) {
        return false;
    }

    $loginEmail = sanitize_email((string) $fallbackEmail);

    if (
        isset($loginUpstream['userCheckoutVM']) &&
        is_array($loginUpstream['userCheckoutVM']) &&
        !empty($loginUpstream['userCheckoutVM']['email'])
    ) {
        $loginEmail = sanitize_email((string) $loginUpstream['userCheckoutVM']['email']);
    }

    if ($loginEmail === '') {
        return false;
    }

    if ($secret !== '' && empty($options['skip_account_login_exchange'])) {
        $exchangeUpstream = krepling_service_private_upstream(
            '/account/login',
            array(
                'UserName'   => $loginEmail,
                'Password'   => $secret,
                'RememberMe' => false,
                'Browser'    => $browserName !== '' ? $browserName : 'Krepling Checkout',
                'Id'         => 0,
                'userAgent'  => wp_json_encode(array(
                    'context' => 'checkout_authenticated_session_exchange',
                )),
            )
        );

        if (
            (
                !isset($exchangeUpstream['status']) ||
                (int) $exchangeUpstream['status'] !== 1 ||
                empty($exchangeUpstream['token']) ||
                empty($exchangeUpstream['user_detail']) ||
                !is_array($exchangeUpstream['user_detail'])
            ) &&
            function_exists('krepling_direct_account_login_upstream')
        ) {
            $exchangeUpstream = krepling_direct_account_login_upstream(
                $loginEmail,
                $secret,
                $browserName,
                'checkout_authenticated_session_exchange_direct'
            );
        }

        if (
            isset($exchangeUpstream['status']) &&
            (int) $exchangeUpstream['status'] === 1 &&
            !empty(krepling_extract_authenticated_session_token_from_service($exchangeUpstream)) &&
            !empty($exchangeUpstream['user_detail']) &&
            is_array($exchangeUpstream['user_detail'])
        ) {
            $exchangeToken = krepling_extract_authenticated_session_token_from_service($exchangeUpstream);
            $token = $exchangeToken;
            $userDetail = krepling_service_extract_array_value($exchangeUpstream, 'user_detail', array());
            $shopperTokenSource = $exchangeUpstream;
            $exchangedSecret = krepling_extract_authenticated_user_secret_from_service($exchangeUpstream);
            if ($exchangedSecret !== '') {
                $secret = $exchangedSecret;
            }
            $sessionTokenSource = 'account_login_exchange';
        }
    }

    $shopperToken = krepling_extract_authenticated_shopper_token_from_service($shopperTokenSource);

    $normalizationSources = array(
        $loginUpstream,
        isset($exchangeUpstream) && is_array($exchangeUpstream) ? $exchangeUpstream : array(),
    );
    $shopperProfileSource = !empty($shopperToken)
        ? krepling_gateway_shopper_profile_source($shopperToken, $loginEmail)
        : array();
    if (!empty($shopperProfileSource)) {
        $normalizationSources[] = $shopperProfileSource;
    }
    $shopperCardsSource = !empty($shopperToken)
        ? krepling_gateway_shopper_cards_source($shopperToken)
        : array();
    if (!empty($shopperCardsSource)) {
        $normalizationSources[] = $shopperCardsSource;
    }
    $recentAttachedMethodsSource = krepling_recent_post_payment_attached_payment_methods_source($loginEmail);
    if (!empty($recentAttachedMethodsSource)) {
        $normalizationSources[] = $recentAttachedMethodsSource;
    }
    $shopperAddressesSource = !empty($shopperToken)
        ? krepling_gateway_shopper_addresses_source($shopperToken)
        : array();
    if (!empty($shopperAddressesSource)) {
        $normalizationSources[] = $shopperAddressesSource;
    }
    $recentAttachedAddressesSource = krepling_recent_post_payment_attached_addresses_source($loginEmail);
    if (!empty($recentAttachedAddressesSource)) {
        $normalizationSources[] = $recentAttachedAddressesSource;
    }

    $userDetail = krepling_normalize_authenticated_user_detail_payload(
        $userDetail,
        $normalizationSources
    );

    if (
        !empty($shopperAddressesSource['user_detail']['userVM']['checkoutAddress']) &&
        is_array($shopperAddressesSource['user_detail']['userVM']['checkoutAddress'])
    ) {
        $userDetailCheckoutAddresses = (
            isset($userDetail['userVM']) &&
            is_array($userDetail['userVM']) &&
            isset($userDetail['userVM']['checkoutAddress']) &&
            is_array($userDetail['userVM']['checkoutAddress'])
        ) ? $userDetail['userVM']['checkoutAddress'] : array();

        if (!isset($userDetail['userVM']) || !is_array($userDetail['userVM'])) {
            $userDetail['userVM'] = array();
        }

        $userDetail['userVM']['checkoutAddress'] = krepling_apply_authoritative_checkout_addresses(
            $shopperAddressesSource['user_detail']['userVM']['checkoutAddress'],
            $userDetailCheckoutAddresses
        );
    }

    $serviceUserId = function_exists('krepling_extract_authenticated_user_id_from_service')
        ? krepling_extract_authenticated_user_id_from_service($loginUpstream)
        : 0;
    $normalizedSessionUserId = (
        isset($userDetail['userVM']) &&
        is_array($userDetail['userVM']) &&
        !empty($userDetail['userVM']['userId'])
    ) ? absint($userDetail['userVM']['userId']) : 0;

    if ($normalizedSessionUserId <= 0 && $serviceUserId > 0) {
        if (!isset($userDetail['userVM']) || !is_array($userDetail['userVM'])) {
            $userDetail['userVM'] = array();
        }

        $userDetail['userVM']['userId'] = $serviceUserId;
        $normalizedSessionUserId = $serviceUserId;
    }

    if ($normalizedSessionUserId <= 0 && function_exists('krepling_service_private_upstream')) {
        $userDetailsUpstream = krepling_service_private_upstream(
            '/account/user-details',
            array(
                'Email' => $loginEmail,
                'UserToken' => $token,
            )
        );

        if (
            isset($userDetailsUpstream['status']) &&
            (int) $userDetailsUpstream['status'] === 200 &&
            !empty($userDetailsUpstream['user_detail']) &&
            is_array($userDetailsUpstream['user_detail'])
        ) {
            if ($shopperToken === '') {
                $shopperToken = krepling_extract_authenticated_shopper_token_from_service($userDetailsUpstream);
            }

            $userDetail = krepling_normalize_authenticated_user_detail_payload(
                $userDetailsUpstream['user_detail'],
                array_merge(array($userDetail), $normalizationSources, array($userDetailsUpstream))
            );

            if (
                $serviceUserId > 0 &&
                (
                    empty($userDetail['userVM']) ||
                    !is_array($userDetail['userVM']) ||
                    empty($userDetail['userVM']['userId'])
                )
            ) {
                if (!isset($userDetail['userVM']) || !is_array($userDetail['userVM'])) {
                    $userDetail['userVM'] = array();
                }

                $userDetail['userVM']['userId'] = $serviceUserId;
            }
        }
    }

    if ($shopperToken === '' && !empty($userDetail) && is_array($userDetail)) {
        $shopperToken = krepling_extract_authenticated_shopper_token_from_service(array(
            'user_detail' => $userDetail,
        ));
    }

    krepling_regenerate_session_after_login();
    if ($initialToken !== '') {
        krepling_wc_session_set('otp_token_info', $initialToken);
    }
    krepling_wc_session_set('token_info', $token);
    krepling_wc_session_set('token_info_source', $sessionTokenSource);
    if (!empty($options['store_shopper_token']) && $shopperToken !== '') {
        krepling_wc_session_set('shopper_token', $shopperToken);
    } else {
        krepling_wc_session_forget('shopper_token');
    }
    krepling_wc_session_set('current_browserName', $browserName);
    krepling_wc_session_set('current_deviceLocation', $deviceLocation);
    krepling_wc_session_set('login_data', array(
        'email' => $loginEmail,
    ));

    $userDetailObject = json_decode(wp_json_encode($userDetail));
    if ($userDetailObject) {
        krepling_store_user_detail_state($userDetailObject);
    }

    if (function_exists('krepling_temporary_otp_gateway_debug_log')) {
        krepling_temporary_otp_gateway_debug_log('session_token_resolution', array(
            'token_info_source' => $sessionTokenSource,
            'otp_token_present' => $initialToken !== '',
            'shopper_token_present' => $shopperToken !== '',
            'exchange_attempted' => $secret !== '',
            'exchange_token_present' => $exchangeToken !== '',
            'session_token_matches_otp_token' => $token !== '' && $initialToken !== '' && hash_equals($initialToken, $token),
            'session_token_matches_exchange_token' => $token !== '' && $exchangeToken !== '' && hash_equals($exchangeToken, $token),
            'token_info_length' => strlen($token),
        ));
    }

    if (function_exists('krepling_wc_session_commit')) {
        krepling_wc_session_commit();
    }

    return true;
}

function krepling_wc_session_shopper_token()
{
    return trim((string) krepling_wc_session_get('shopper_token', ''));
}

function krepling_wc_session_otp_token()
{
    return trim((string) krepling_wc_session_get('otp_token_info', ''));
}

function krepling_wc_session_checkout_service_token()
{
    $otpTokenInfo = krepling_wc_session_otp_token();
    if ($otpTokenInfo !== '') {
        return $otpTokenInfo;
    }

    $tokenInfo = trim((string) krepling_wc_session_get('token_info', ''));
    if ($tokenInfo !== '') {
        return $tokenInfo;
    }

    return '';
}

function krepling_services_authenticated_checkout_request($method, $path, $bearerToken, array $payload = array())
{
    $base = defined('KREPLING_SERVICES_BASE') ? untrailingslashit((string) KREPLING_SERVICES_BASE) : '';
    $bearerToken = trim((string) $bearerToken);

    if ($base === '') {
        return new WP_Error('krepling_missing_services_base', 'Krepling services base URL is not configured.');
    }

    if ($bearerToken === '') {
        return new WP_Error('krepling_missing_checkout_service_token', 'Checkout service token is missing.');
    }

    $url = $base . '/' . ltrim((string) $path, '/');
    $response = wp_remote_request(
        $url,
        array(
            'method' => strtoupper((string) $method),
            'timeout' => 25,
            'headers' => array(
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $bearerToken,
            ),
            'body' => wp_json_encode($payload),
        )
    );
    $response = krepling_normalize_transport_error($response, 'checkout service ' . strtoupper((string) $method) . ' /' . ltrim((string) $path, '/'));

    if (is_wp_error($response)) {
        return $response;
    }

    krepling_log_api_response(
        'Krepling Services Checkout',
        $path,
        (int) wp_remote_retrieve_response_code($response),
        (string) wp_remote_retrieve_body($response)
    );

    return $response;
}

function krepling_try_reauthenticate_checkout_auth(array $auth, $context = 'checkout')
{
    $loginEmail = !empty($auth['login_email'])
        ? sanitize_email((string) $auth['login_email'])
        : krepling_wc_session_login_email();
    $token = !empty($auth['token'])
        ? trim((string) $auth['token'])
        : trim((string) krepling_wc_session_get('token_info', ''));
    $shopperToken = !empty($auth['shopper_token'])
        ? trim((string) $auth['shopper_token'])
        : (function_exists('krepling_wc_session_shopper_token') ? krepling_wc_session_shopper_token() : '');
    $browserName = sanitize_text_field((string) krepling_wc_session_get('current_browserName', 'Krepling Checkout'));
    $deviceLocation = (string) krepling_wc_session_get('current_deviceLocation', '');
    $debug = [
        'debug_version' => 'session-refresh-v3',
        'login_email_present' => is_email($loginEmail),
        'token_present' => $token !== '',
        'shopper_token_present_before_refresh' => $shopperToken !== '',
        'refresh_attempted' => false,
        'refresh_succeeded' => false,
        'user_detail_ready' => false,
    ];

    if (!is_email($loginEmail) || $token === '') {
        return [
            'ok' => false,
            'auth' => null,
            'debug' => $debug,
        ];
    }

    if (!function_exists('krepling_refresh_authenticated_user_detail_state')) {
        return [
            'ok' => false,
            'auth' => null,
            'debug' => $debug,
        ];
    }

    $debug['refresh_attempted'] = true;
    $debug['refresh_succeeded'] = (bool) krepling_refresh_authenticated_user_detail_state([
        'token' => $token,
        'login_email' => $loginEmail,
        'user_detail' => isset($auth['user_detail']) ? $auth['user_detail'] : null,
        'user_id' => !empty($auth['user_id']) ? absint($auth['user_id']) : 0,
        'shopper_token' => $shopperToken,
        'browser_name' => $browserName,
        'device_location' => $deviceLocation,
        'context' => (string) $context,
    ]);

    if (!$debug['refresh_succeeded']) {
        return [
            'ok' => false,
            'auth' => null,
            'debug' => $debug,
        ];
    }

    $userDetail = krepling_wc_session_user_detail();
    $nativeUserId = function_exists('krepling_authenticated_native_user_id_from_user_detail')
        ? krepling_authenticated_native_user_id_from_user_detail($userDetail)
        : '';
    $customerId = function_exists('krepling_authenticated_customer_id_from_user_detail')
        ? krepling_authenticated_customer_id_from_user_detail($userDetail)
        : '';

    if (
        !is_object($userDetail) ||
        !isset($userDetail->userVM) ||
        !is_object($userDetail->userVM) ||
        (
            empty($userDetail->userVM->userId) &&
            $nativeUserId === '' &&
            $customerId === ''
        )
    ) {
        return [
            'ok' => false,
            'auth' => null,
            'debug' => $debug,
        ];
    }
    $debug['user_detail_ready'] = true;

    return [
        'ok' => true,
        'auth' => [
            'token' => trim((string) krepling_wc_session_get('token_info', '')),
            'login_email' => krepling_wc_session_login_email(),
            'user_detail' => $userDetail,
            'user_id' => absint($userDetail->userVM->userId),
            'native_user_id' => $nativeUserId,
            'customer_id' => $customerId,
        ],
        'debug' => $debug,
    ];
}

function krepling_authenticated_native_user_id_value($candidate)
{
    $candidate = sanitize_text_field((string) $candidate);

    if ($candidate === '' || $candidate === '0') {
        return '';
    }

    if (preg_match('/^\d+$/', $candidate)) {
        $numericCandidate = absint($candidate);

        return $numericCandidate > 0 ? (string) $numericCandidate : '';
    }

    return $candidate;
}

function krepling_authenticated_native_user_id_from_user_detail($userDetail, array $fallback = array())
{
    $candidates = array();

    if (is_object($userDetail)) {
        if (isset($userDetail->userVM) && is_object($userDetail->userVM)) {
            $candidates[] = $userDetail->userVM->userId ?? '';
            $candidates[] = $userDetail->userVM->UserId ?? '';
            $candidates[] = $userDetail->userVM->id ?? '';
            $candidates[] = $userDetail->userVM->Id ?? '';
            $candidates[] = $userDetail->userVM->nativeUserId ?? '';
            $candidates[] = $userDetail->userVM->NativeUserId ?? '';
            $candidates[] = $userDetail->userVM->shopperUserId ?? '';
            $candidates[] = $userDetail->userVM->ShopperUserId ?? '';
        }

        $candidates[] = $userDetail->userId ?? '';
        $candidates[] = $userDetail->UserId ?? '';
        $candidates[] = $userDetail->id ?? '';
        $candidates[] = $userDetail->Id ?? '';
        $candidates[] = $userDetail->nativeUserId ?? '';
        $candidates[] = $userDetail->NativeUserId ?? '';
        $candidates[] = $userDetail->shopperUserId ?? '';
        $candidates[] = $userDetail->ShopperUserId ?? '';
    } elseif (is_array($userDetail)) {
        $userVm = isset($userDetail['userVM']) && is_array($userDetail['userVM'])
            ? $userDetail['userVM']
            : (
                isset($userDetail['UserVM']) && is_array($userDetail['UserVM'])
                    ? $userDetail['UserVM']
                    : array()
            );

        if (!empty($userVm)) {
            $candidates[] = $userVm['userId'] ?? '';
            $candidates[] = $userVm['UserId'] ?? '';
            $candidates[] = $userVm['id'] ?? '';
            $candidates[] = $userVm['Id'] ?? '';
            $candidates[] = $userVm['nativeUserId'] ?? '';
            $candidates[] = $userVm['NativeUserId'] ?? '';
            $candidates[] = $userVm['shopperUserId'] ?? '';
            $candidates[] = $userVm['ShopperUserId'] ?? '';
        }

        $candidates[] = $userDetail['userId'] ?? '';
        $candidates[] = $userDetail['UserId'] ?? '';
        $candidates[] = $userDetail['id'] ?? '';
        $candidates[] = $userDetail['Id'] ?? '';
        $candidates[] = $userDetail['nativeUserId'] ?? '';
        $candidates[] = $userDetail['NativeUserId'] ?? '';
        $candidates[] = $userDetail['shopperUserId'] ?? '';
        $candidates[] = $userDetail['ShopperUserId'] ?? '';
    }

    $candidates[] = $fallback['native_user_id'] ?? '';
    $candidates[] = $fallback['nativeUserId'] ?? '';
    $candidates[] = $fallback['shopper_user_id'] ?? '';
    $candidates[] = $fallback['shopperUserId'] ?? '';

    foreach ($candidates as $candidate) {
        $normalizedCandidate = krepling_authenticated_native_user_id_value($candidate);

        if ($normalizedCandidate !== '') {
            return $normalizedCandidate;
        }
    }

    return '';
}

function krepling_extract_local_phone_digits_from_e164($phoneE164, $countryCode = '', $countryIso2 = '')
{
    $phoneDigits = preg_replace('/\D+/', '', (string) $phoneE164);

    if ($phoneDigits === '') {
        return '';
    }

    $normalizedCountryCode = krepling_normalize_country_dial_code($countryCode);
    if ($normalizedCountryCode === '' && $countryIso2 !== '') {
        $normalizedCountryCode = krepling_country_dial_code_from_iso2($countryIso2);
    }

    $dialDigits = preg_replace('/\D+/', '', (string) $normalizedCountryCode);

    if (
        $dialDigits !== '' &&
        strpos($phoneDigits, $dialDigits) === 0 &&
        strlen($phoneDigits) > strlen($dialDigits)
    ) {
        return substr($phoneDigits, strlen($dialDigits));
    }

    return $phoneDigits;
}

function krepling_resolve_account_identifier_state(
    $email,
    $phone,
    $countryCode,
    $identifierTypeHint = '',
    $normalizedIdentifierHint = '',
    $countryIso2 = ''
) {
    $email = sanitize_email((string) $email);
    $phone = preg_replace('/\D+/', '', (string) $phone);
    $countryCode = krepling_normalize_country_dial_code($countryCode);
    $identifierTypeHint = strtolower(trim((string) $identifierTypeHint));
    $normalizedIdentifierHint = trim((string) $normalizedIdentifierHint);
    $countryIso2 = strtoupper(substr(trim((string) $countryIso2), 0, 2));

    $state = [
        'identifier_type' => '',
        'identifier' => '',
        'normalized_identifier' => '',
        'email' => krepling_is_valid_email_address($email) ? $email : '',
        'phone' => krepling_is_valid_phone_number($phone) ? $phone : '',
        'country_code' => $countryCode,
        'country_iso2' => $countryIso2,
        'phone_e164' => '',
    ];

    if ($state['country_code'] === '' && $state['country_iso2'] !== '') {
        $state['country_code'] = krepling_country_dial_code_from_iso2($state['country_iso2']);
    }

    if ($identifierTypeHint === 'email') {
        $hintEmail = sanitize_email(
            $normalizedIdentifierHint !== '' ? $normalizedIdentifierHint : $email
        );

        if (krepling_is_valid_email_address($hintEmail)) {
            $state['identifier_type'] = 'email';
            $state['identifier'] = $hintEmail;
            $state['normalized_identifier'] = $hintEmail;
            $state['email'] = $hintEmail;
        }
    }

    if ($identifierTypeHint === 'phone' && $state['identifier_type'] === '') {
        $hintPhoneE164 = preg_match('/^\+\d{7,15}$/', $normalizedIdentifierHint)
            ? $normalizedIdentifierHint
            : '';

        if ($hintPhoneE164 !== '') {
            $state['phone_e164'] = $hintPhoneE164;

            if ($state['country_code'] === '' && $state['country_iso2'] !== '') {
                $state['country_code'] = krepling_country_dial_code_from_iso2($state['country_iso2']);
            }

            $localPhone = krepling_extract_local_phone_digits_from_e164(
                $hintPhoneE164,
                $state['country_code'],
                $state['country_iso2']
            );

            if ($state['phone'] === '' && krepling_is_valid_phone_number($localPhone)) {
                $state['phone'] = $localPhone;
            }

            $state['identifier_type'] = 'phone';
            $state['identifier'] = $hintPhoneE164;
            $state['normalized_identifier'] = $hintPhoneE164;
        }
    }

    if ($state['phone_e164'] === '' && $state['phone'] !== '' && $state['country_code'] !== '') {
        $state['phone_e164'] = krepling_build_phone_e164($state['phone'], $state['country_code']);
    }

    if ($state['identifier_type'] === '' && $state['email'] !== '') {
        $state['identifier_type'] = 'email';
        $state['identifier'] = $state['email'];
        $state['normalized_identifier'] = $state['email'];
    }

    if (
        $state['identifier_type'] === '' &&
        $state['phone'] !== '' &&
        $state['country_code'] !== ''
    ) {
        $phoneIdentifier = $state['phone_e164'] !== ''
            ? $state['phone_e164']
            : krepling_build_phone_e164($state['phone'], $state['country_code']);

        if ($phoneIdentifier !== '') {
            $state['identifier_type'] = 'phone';
            $state['identifier'] = $phoneIdentifier;
            $state['normalized_identifier'] = $phoneIdentifier;
            $state['phone_e164'] = $phoneIdentifier;
        }
    }

    if ($state['identifier_type'] === 'email' && $state['normalized_identifier'] === '' && $state['email'] !== '') {
        $state['identifier'] = $state['email'];
        $state['normalized_identifier'] = $state['email'];
    }

    if (
        $state['identifier_type'] === 'phone' &&
        $state['normalized_identifier'] === '' &&
        $state['phone_e164'] !== ''
    ) {
        $state['identifier'] = $state['phone_e164'];
        $state['normalized_identifier'] = $state['phone_e164'];
    }

    return $state;
}

function krepling_validate_account_identifier_state(array $state, $extra = [])
{
    $identifierType = isset($state['identifier_type']) ? (string) $state['identifier_type'] : '';

    if ($identifierType === 'email') {
        if (!krepling_is_valid_email_address($state['email'] ?? '')) {
            krepling_validation_error('Enter a valid email address', $extra);
        }

        return $state;
    }

    if ($identifierType === 'phone') {
        if (!krepling_is_valid_phone_number($state['phone'] ?? '')) {
            krepling_validation_error('Enter a valid phone number', $extra);
        }

        if (!krepling_is_valid_country_dial_code($state['country_code'] ?? '')) {
            krepling_validation_error('Select your country code', $extra);
        }

        return $state;
    }

    krepling_validation_error('Enter a valid email address or phone number', $extra);
}

function krepling_account_identifier_payload_fields(array $state)
{
    $identifier = trim((string) ($state['identifier'] ?? ''));
    $normalizedIdentifier = trim((string) ($state['normalized_identifier'] ?? ''));
    $phoneE164 = trim((string) ($state['phone_e164'] ?? ''));
    $countryIso2 = strtoupper(substr(trim((string) ($state['country_iso2'] ?? '')), 0, 2));

    if ($identifier === '') {
        $identifier = $normalizedIdentifier;
    }

    if ($normalizedIdentifier === '') {
        $normalizedIdentifier = $identifier;
    }

    return [
        'EmailId' => !empty($state['email']) ? sanitize_email((string) $state['email']) : null,
        'Phone' => !empty($state['phone']) ? preg_replace('/\D+/', '', (string) $state['phone']) : null,
        'CountryCode' => !empty($state['country_code'])
            ? krepling_normalize_country_dial_code($state['country_code'])
            : null,
        'IdentifierType' => !empty($state['identifier_type']) ? (string) $state['identifier_type'] : null,
        'Identifier' => $identifier !== '' ? $identifier : null,
        'NormalizedIdentifier' => $normalizedIdentifier !== '' ? $normalizedIdentifier : null,
        'PhoneE164' => $phoneE164 !== '' ? $phoneE164 : null,
        'IdentifierCountryIso2' => $countryIso2 !== '' ? $countryIso2 : null,
    ];
}

function krepling_is_valid_otp($otp)
{
    return (bool) preg_match('/^\d{6}$/', (string) $otp);
}

function krepling_mask_email_destination($email)
{
    $normalizedEmail = strtolower(trim((string) $email));

    if (!krepling_is_valid_email_address($normalizedEmail) || strpos($normalizedEmail, '@') === false) {
        return '';
    }

    list($localPart, $domainPart) = explode('@', $normalizedEmail, 2);
    $localHead = substr($localPart, 0, 1);

    return $localHead . '....@' . $domainPart;
}

function krepling_mask_phone_destination($phone)
{
    $digits = preg_replace('/\D+/', '', (string) $phone);

    if (!krepling_is_valid_phone_number($digits)) {
        return '';
    }

    return 'your phone ending in ..' . substr($digits, -4);
}

function krepling_resolve_smart_identifier_state_masked_destination(array $state)
{
    $selectedChannel = krepling_normalize_smart_identifier_channel(
        (string) ($state['selected_channel'] ?? ($state['channel'] ?? ''))
    );
    $channelDestinations = isset($state['channel_destinations']) && is_array($state['channel_destinations'])
        ? $state['channel_destinations']
        : array();
    $channelPayloads = isset($state['channel_payloads']) && is_array($state['channel_payloads'])
        ? $state['channel_payloads']
        : array();
    $currentMaskedDestination = trim((string) ($state['masked_destination'] ?? ''));

    if ($selectedChannel !== '' && !empty($channelDestinations[$selectedChannel])) {
        return (string) $channelDestinations[$selectedChannel];
    }

    if (
        $selectedChannel !== '' &&
        !empty($channelPayloads[$selectedChannel]) &&
        is_array($channelPayloads[$selectedChannel])
    ) {
        $selectedPayload = $channelPayloads[$selectedChannel];
        $payloadMaskedDestination = trim((string) ($selectedPayload['masked_destination'] ?? ''));

        if ($payloadMaskedDestination !== '') {
            return $payloadMaskedDestination;
        }

        $payloadNormalized = trim((string) ($selectedPayload['normalized'] ?? ($selectedPayload['identifier'] ?? '')));
        if ($selectedChannel === 'email') {
            $payloadMaskedDestination = krepling_mask_email_destination($payloadNormalized);
        } elseif ($selectedChannel === 'sms') {
            $payloadMaskedDestination = krepling_mask_phone_destination($payloadNormalized);
        }

        if ($payloadMaskedDestination !== '') {
            return $payloadMaskedDestination;
        }
    }

    if ($selectedChannel === 'email') {
        $normalizedIdentifier = trim((string) ($state['normalized'] ?? ''));
        $identifierType = strtolower(trim((string) ($state['type'] ?? '')));
        $resolvedEmail = $identifierType === 'email'
            ? $normalizedIdentifier
            : trim((string) ($channelPayloads['email']['normalized'] ?? ($channelPayloads['email']['identifier'] ?? '')));

        $currentMaskedDestination = krepling_mask_email_destination($resolvedEmail);
        if ($currentMaskedDestination !== '') {
            return $currentMaskedDestination;
        }
    } elseif ($selectedChannel === 'sms') {
        $normalizedIdentifier = trim((string) ($state['normalized'] ?? ''));
        $identifierType = strtolower(trim((string) ($state['type'] ?? '')));
        $resolvedPhone = $identifierType === 'phone'
            ? $normalizedIdentifier
            : trim((string) ($channelPayloads['sms']['normalized'] ?? ($channelPayloads['sms']['identifier'] ?? '')));

        $currentMaskedDestination = krepling_mask_phone_destination($resolvedPhone);
        if ($currentMaskedDestination !== '') {
            return $currentMaskedDestination;
        }
    }

    return $currentMaskedDestination;
}

function krepling_normalize_smart_identifier_channel($channel)
{
    $normalizedChannel = strtolower(trim((string) $channel));

    if (in_array($normalizedChannel, array('email', 'mail'), true)) {
        return 'email';
    }

    if (in_array($normalizedChannel, array('sms', 'text', 'phone'), true)) {
        return 'sms';
    }

    return '';
}

function krepling_normalize_smart_identifier_channel_list($value)
{
    if (is_string($value)) {
        $value = preg_split('/[\s,]+/', trim($value));
    }

    if (!is_array($value)) {
        return array();
    }

    $channels = array();

    foreach ($value as $channel) {
        $normalizedChannel = krepling_normalize_smart_identifier_channel($channel);

        if ($normalizedChannel !== '' && !in_array($normalizedChannel, $channels, true)) {
            $channels[] = $normalizedChannel;
        }
    }

    return $channels;
}

function krepling_extract_smart_identifier_channel_value(array $body, array $candidateKeys)
{
    foreach ($candidateKeys as $candidateKey) {
        if (!array_key_exists($candidateKey, $body)) {
            continue;
        }

        $value = trim((string) $body[$candidateKey]);
        if ($value !== '') {
            return $value;
        }
    }

    return '';
}

function krepling_extract_smart_identifier_channel_meta(array $identifier, array $body)
{
    $identifierType = isset($identifier['type']) ? (string) $identifier['type'] : '';
    $normalizedIdentifier = isset($identifier['normalized']) ? (string) $identifier['normalized'] : '';
    $identifierCountryIso2 = isset($identifier['country_iso2']) ? strtoupper((string) $identifier['country_iso2']) : '';
    $identifierDialCode = krepling_normalize_country_dial_code((string) ($identifier['identifier_dial_code'] ?? ''));
    $enteredChannel = $identifierType === 'phone' ? 'sms' : ($identifierType === 'email' ? 'email' : '');
    $requestedChannel = krepling_normalize_smart_identifier_channel($identifier['requested_channel'] ?? '');
    $selectedChannel = krepling_normalize_smart_identifier_channel(
        $body['selected_channel'] ??
        ($body['channel'] ?? ($body['deliveryMethod'] ?? ($body['delivery_method'] ?? '')))
    );
    $selectedIdentifier = trim((string) ($body['selected_identifier'] ?? ''));
    $availableChannels = krepling_normalize_smart_identifier_channel_list(
        $body['available_channels'] ??
        ($body['availableChannels'] ?? ($body['channels'] ?? array()))
    );
    $fallbackChannels = krepling_normalize_smart_identifier_channel_list(
        $body['fallback_channels'] ??
        ($body['fallbackChannels'] ??
            ($body['alternative_channels'] ?? ($body['alternativeChannels'] ?? ($body['another_channels'] ?? array()))))
    );
    $alternateIdentifier = trim((string) ($body['another_identifier'] ?? ''));
    $alternateIdentifierType = strtolower(trim((string) ($body['another_identifier_type'] ?? '')));
    if ($alternateIdentifierType === 'sms') {
        $alternateIdentifierType = 'phone';
    }
    $alternateIdentifierEmail = sanitize_email((string) ($body['another_identifier_email'] ?? ''));
    $alternateIdentifierPhone = preg_replace('/\D+/', '', (string) ($body['another_identifier_phone_number'] ?? ''));
    $alternateIdentifierCountryCode = krepling_normalize_country_dial_code(
        (string) ($body['another_country_code'] ?? ($body['another_identifier_country_code'] ?? ''))
    );
    $channelDestinations = array(
        'email' => krepling_extract_smart_identifier_channel_value(
            $body,
            array('email_masked_destination', 'masked_email_destination', 'masked_email')
        ),
        'sms' => krepling_extract_smart_identifier_channel_value(
            $body,
            array('sms_masked_destination', 'masked_sms_destination', 'masked_phone_destination', 'masked_phone')
        ),
    );
    $selectedDestination = trim((string) ($body['masked_destination'] ?? ''));
    $channelExplanation = trim((string) ($body['channel_explanation'] ?? ''));
    $channelPayloads = array();
    $selectedIdentifierEmail = '';
    $selectedIdentifierPhone = '';
    $selectedIdentifierCountryCode = krepling_normalize_country_dial_code(
        (string) ($body['selected_country_code'] ?? ($body['selected_identifier_country_code'] ?? ''))
    );
    $selectedNormalizedPhone = '';

    if ($alternateIdentifierType === '' && in_array('sms', $fallbackChannels, true)) {
        $alternateIdentifierType = 'phone';
    } elseif ($alternateIdentifierType === '' && in_array('email', $fallbackChannels, true)) {
        $alternateIdentifierType = 'email';
    }

    if ($alternateIdentifierType === '' && $alternateIdentifierEmail !== '') {
        $alternateIdentifierType = 'email';
    } elseif ($alternateIdentifierType === '' && $alternateIdentifierPhone !== '') {
        $alternateIdentifierType = 'phone';
    }

    if ($alternateIdentifierEmail === '' && $alternateIdentifier !== '') {
        if ($alternateIdentifierType === 'email' || is_email($alternateIdentifier)) {
            $alternateIdentifierEmail = sanitize_email($alternateIdentifier);
        }
    }

    if ($alternateIdentifierPhone === '' && $alternateIdentifier !== '') {
        $alternateIdentifierDigits = preg_replace('/\D+/', '', $alternateIdentifier);

        if (
            $alternateIdentifierDigits !== '' &&
            (
                $alternateIdentifierType === 'phone' ||
                ($alternateIdentifierType === '' && !is_email($alternateIdentifier))
            )
        ) {
            $alternateIdentifierPhone = $alternateIdentifierDigits;
        }
    }

    if ($alternateIdentifierType === '' && $alternateIdentifierEmail !== '') {
        $alternateIdentifierType = 'email';
    } elseif ($alternateIdentifierType === '' && $alternateIdentifierPhone !== '') {
        $alternateIdentifierType = 'phone';
    }

    if ($selectedChannel === '') {
        if ($requestedChannel !== '') {
            $selectedChannel = $requestedChannel;
        } else {
            $selectedChannel = $enteredChannel !== '' ? $enteredChannel : 'email';
        }
    }

    if ($selectedIdentifier !== '') {
        if ($selectedChannel === 'email' || is_email($selectedIdentifier)) {
            $selectedIdentifierEmail = sanitize_email($selectedIdentifier);
        } else {
            $selectedIdentifierPhone = preg_replace('/\D+/', '', $selectedIdentifier);
            if ($selectedIdentifierPhone !== '') {
                if (strpos($selectedIdentifier, '+') === 0) {
                    $selectedNormalizedPhone = $selectedIdentifier;
                } else {
                    $resolvedSelectedCountryCode = $selectedIdentifierCountryCode !== ''
                        ? $selectedIdentifierCountryCode
                        : $identifierDialCode;
                    if ($resolvedSelectedCountryCode !== '') {
                        $selectedNormalizedPhone = krepling_build_phone_e164(
                            $selectedIdentifierPhone,
                            $resolvedSelectedCountryCode
                        );
                    }
                }
            }
        }
    }

    if (empty($availableChannels)) {
        $availableChannels[] = $selectedChannel;
    } elseif (!in_array($selectedChannel, $availableChannels, true)) {
        array_unshift($availableChannels, $selectedChannel);
    }

    if ($identifierType === 'email' && $channelDestinations['email'] === '') {
        $channelDestinations['email'] = krepling_mask_email_destination($normalizedIdentifier);
    }

    if ($identifierType === 'phone' && $channelDestinations['sms'] === '') {
        $channelDestinations['sms'] = krepling_mask_phone_destination($normalizedIdentifier);
    }

    if ($selectedChannel === 'email' && $selectedIdentifierEmail !== '' && $channelDestinations['email'] === '') {
        $channelDestinations['email'] = krepling_mask_email_destination($selectedIdentifierEmail);
    }

    if ($selectedChannel === 'sms' && $selectedIdentifier !== '' && $channelDestinations['sms'] === '') {
        $selectedPhoneMaskValue = $selectedNormalizedPhone !== '' ? $selectedNormalizedPhone : $selectedIdentifier;
        $channelDestinations['sms'] = krepling_mask_phone_destination($selectedPhoneMaskValue);
    }

    if ($identifierType === 'email' && $normalizedIdentifier !== '') {
        $channelPayloads['email'] = array(
            'type' => 'email',
            'identifier' => $normalizedIdentifier,
            'normalized' => $normalizedIdentifier,
            'country_iso2' => '',
            'identifier_dial_code' => '',
            'masked_destination' => $channelDestinations['email'] !== ''
                ? $channelDestinations['email']
                : krepling_mask_email_destination($normalizedIdentifier),
        );
    }

    if ($identifierType === 'phone' && $normalizedIdentifier !== '') {
        $channelPayloads['sms'] = array(
            'type' => 'phone',
            'identifier' => $normalizedIdentifier,
            'normalized' => $normalizedIdentifier,
            'country_iso2' => $identifierCountryIso2,
            'identifier_dial_code' => $identifierDialCode,
            'lookup_phone' => preg_replace('/\D+/', '', $normalizedIdentifier),
            'masked_destination' => $channelDestinations['sms'] !== ''
                ? $channelDestinations['sms']
                : krepling_mask_phone_destination($normalizedIdentifier),
        );
    }

    if (
        $alternateIdentifierType === 'email' &&
        $alternateIdentifierEmail !== '' &&
        $channelDestinations['email'] === ''
    ) {
        $channelDestinations['email'] = krepling_mask_email_destination($alternateIdentifierEmail);
    }

    if (
        $alternateIdentifierType === 'phone' &&
        $alternateIdentifierPhone !== '' &&
        $channelDestinations['sms'] === ''
    ) {
        $alternatePhoneMaskValue = $alternateIdentifierPhone;

        if ($alternateIdentifierCountryCode !== '') {
            $alternatePhoneMaskValue = krepling_build_phone_e164(
                $alternateIdentifierPhone,
                $alternateIdentifierCountryCode
            );
        }

        $channelDestinations['sms'] = krepling_mask_phone_destination($alternatePhoneMaskValue);
    }

    if ($alternateIdentifierType === 'email' && $alternateIdentifierEmail !== '') {
        $channelPayloads['email'] = array(
            'type' => 'email',
            'identifier' => $alternateIdentifierEmail,
            'normalized' => $alternateIdentifierEmail,
            'country_iso2' => '',
            'identifier_dial_code' => '',
            'masked_destination' => $channelDestinations['email'] !== ''
                ? $channelDestinations['email']
                : krepling_mask_email_destination($alternateIdentifierEmail),
        );
    }

    if ($alternateIdentifierType === 'phone' && $alternateIdentifierPhone !== '') {
        $alternateNormalizedPhone = $alternateIdentifierCountryCode !== ''
            ? krepling_build_phone_e164($alternateIdentifierPhone, $alternateIdentifierCountryCode)
            : '';

        if ($alternateNormalizedPhone !== '') {
            $channelPayloads['sms'] = array(
                'type' => 'phone',
                'identifier' => $alternateNormalizedPhone,
                'normalized' => $alternateNormalizedPhone,
                'country_iso2' => '',
                'identifier_dial_code' => $alternateIdentifierCountryCode,
                'lookup_phone' => $alternateIdentifierPhone,
                'masked_destination' => $channelDestinations['sms'] !== ''
                    ? $channelDestinations['sms']
                    : krepling_mask_phone_destination($alternateNormalizedPhone),
            );
        }
    }

    if ($selectedDestination === '') {
        $selectedDestination = $channelDestinations[$selectedChannel] ?? '';
    } else {
        $channelDestinations[$selectedChannel] = $selectedDestination;
    }

    foreach (array('email', 'sms') as $channelKey) {
        if ($channelDestinations[$channelKey] !== '' && !in_array($channelKey, $availableChannels, true)) {
            $availableChannels[] = $channelKey;
        }
    }

    if (empty($fallbackChannels)) {
        $fallbackChannels = array_values(
            array_filter(
                $availableChannels,
                static function ($channel) use ($selectedChannel) {
                    return $channel !== $selectedChannel;
                }
            )
        );
    }

    if ($channelExplanation === '' && $enteredChannel !== '' && $enteredChannel !== $selectedChannel) {
        $channelExplanation = $selectedChannel === 'sms'
            ? 'This account is set up to receive checkout codes by SMS.'
            : 'This account is set up to receive checkout codes by email.';
    }

    return array(
        'entered_channel' => $enteredChannel,
        'requested_channel' => $requestedChannel,
        'selected_channel' => $selectedChannel,
        'selected_identifier' => $selectedIdentifier,
        'available_channels' => $availableChannels,
        'fallback_channels' => $fallbackChannels,
        'masked_destination' => $selectedDestination,
        'channel_destinations' => $channelDestinations,
        'channel_explanation' => $channelExplanation,
        'channel_payloads' => $channelPayloads,
    );
}

function krepling_smart_identifier_response_fields_from_state(array $state)
{
    return array(
        'identifier_type' => isset($state['type']) ? (string) $state['type'] : '',
        'normalized_identifier' => isset($state['normalized']) ? (string) $state['normalized'] : '',
        'masked_destination' => krepling_resolve_smart_identifier_state_masked_destination($state),
        'country_iso2' => isset($state['country_iso2']) ? (string) $state['country_iso2'] : '',
        'identifier_dial_code' => isset($state['identifier_dial_code']) ? (string) $state['identifier_dial_code'] : '',
        'otp_channel' => isset($state['channel']) ? (string) $state['channel'] : '',
        'selected_channel' => isset($state['selected_channel']) ? (string) $state['selected_channel'] : '',
        'selected_identifier' => isset($state['selected_identifier']) ? (string) $state['selected_identifier'] : '',
        'available_channels' => isset($state['available_channels']) && is_array($state['available_channels'])
            ? array_values($state['available_channels'])
            : array(),
        'fallback_channels' => isset($state['fallback_channels']) && is_array($state['fallback_channels'])
            ? array_values($state['fallback_channels'])
            : array(),
        'channel_destinations' => isset($state['channel_destinations']) && is_array($state['channel_destinations'])
            ? $state['channel_destinations']
            : array(),
        'channel_explanation' => isset($state['channel_explanation']) ? (string) $state['channel_explanation'] : '',
        'channel_payloads' => isset($state['channel_payloads']) && is_array($state['channel_payloads'])
            ? $state['channel_payloads']
            : array(),
        'last_used_channel' => isset($state['last_used_channel']) ? (string) $state['last_used_channel'] : '',
    );
}

function krepling_sync_authenticated_channel_preference($selectedChannel, $userDetail = null)
{
    $selectedChannel = krepling_normalize_smart_identifier_channel($selectedChannel);

    if (
        $selectedChannel === '' ||
        !is_object($userDetail) ||
        !isset($userDetail->userVM) ||
        !is_object($userDetail->userVM) ||
        empty($userDetail->userVM->userId)
    ) {
        return false;
    }

    $userId = absint($userDetail->userVM->userId);
    $email = isset($userDetail->userVM->email) ? sanitize_email((string) $userDetail->userVM->email) : '';
    $phone = isset($userDetail->userVM->phone) ? preg_replace('/\D+/', '', (string) $userDetail->userVM->phone) : '';
    $countryCode = isset($userDetail->userVM->countryCode)
        ? krepling_normalize_country_dial_code((string) $userDetail->userVM->countryCode)
        : '';
    $phoneSetDefault = !empty($userDetail->userVM->phoneSetDefault);
    $emailSetDefault = !empty($userDetail->userVM->emailSetDefault);
    $endpoint = '/checkout/preferences/set-default';
    $requestPayload = null;
    $response = null;

    if ($selectedChannel === 'sms') {
        if ($phone === '' || $countryCode === '' || $phoneSetDefault) {
            return $phoneSetDefault;
        }

        $requestPayload = array(
            'Status'      => 0,
            'Message'     => null,
            'CountryCode' => $countryCode,
            'PhoneNumber' => $phone,
            'Resendsms'   => true,
            'Id'          => $userId,
            'Email'       => null,
        );
    } else {
        if ($email === '' || $emailSetDefault) {
            return $emailSetDefault;
        }

        $requestPayload = array(
            'Status'      => 0,
            'Message'     => null,
            'CountryCode' => null,
            'PhoneNumber' => null,
            'Resendsms'   => true,
            'Id'          => $userId,
            'Email'       => $email,
        );
    }

    $response = krepling_services_json_request('POST', $endpoint, $requestPayload, true);

    if (function_exists('krepling_debug_log')) {
        krepling_debug_log('smartIdentifier preference_sync_request', array(
            'selected_channel' => $selectedChannel,
            'endpoint' => $endpoint,
            'payload' => $requestPayload,
        ));
    }

    if (is_wp_error($response)) {
        krepling_log_debug_message(
            '[krepling-smart-identifier] Channel preference sync request failed: ' . $response->get_error_message()
        );
        return false;
    }

    $statusCode = (int) wp_remote_retrieve_response_code($response);
    $decodedBody = json_decode((string) wp_remote_retrieve_body($response), true);

    if (function_exists('krepling_debug_log')) {
        krepling_debug_log('smartIdentifier preference_sync_response', array(
            'selected_channel' => $selectedChannel,
            'status_code' => $statusCode,
            'body' => $decodedBody,
        ));
    }

    if ($statusCode >= 400) {
        krepling_log_debug_message(
            '[krepling-smart-identifier] Channel preference sync HTTP failure: ' .
            wp_json_encode(array('status_code' => $statusCode, 'body' => $decodedBody))
        );
        return false;
    }

    $upstream = isset($decodedBody['data']) && is_array($decodedBody['data'])
        ? $decodedBody['data']
        : $decodedBody;
    $upstreamStatus = isset($upstream['status']) ? (int) $upstream['status'] : 1;

    if ($upstreamStatus !== 1) {
        krepling_log_debug_message(
            '[krepling-smart-identifier] Channel preference sync upstream failure: ' .
            wp_json_encode($decodedBody)
        );
        return false;
    }

    if ($selectedChannel === 'sms') {
        $userDetail->userVM->phoneSetDefault = 1;
        $userDetail->userVM->emailSetDefault = 0;
    } else {
        $userDetail->userVM->phoneSetDefault = 0;
        $userDetail->userVM->emailSetDefault = 1;
    }

    krepling_store_user_detail_state($userDetail);
    return true;
}

function krepling_gateway_api_base_url()
{
    $defaultBase = defined('KREPLING_GATEWAY_API_BASE') && KREPLING_GATEWAY_API_BASE
        ? (string) KREPLING_GATEWAY_API_BASE
        : krepling_config_env_string('KREPLING_GATEWAY_API_BASE', '');

    return untrailingslashit(
        esc_url_raw(
            apply_filters('krepling_gateway_api_base_url', $defaultBase)
        )
    );
}

function krepling_staging_gateway_api_base_url()
{
    $defaultBase = defined('KREPLING_STAGING_GATEWAY_API_BASE') && KREPLING_STAGING_GATEWAY_API_BASE
        ? (string) KREPLING_STAGING_GATEWAY_API_BASE
        : krepling_config_env_string('KREPLING_STAGING_GATEWAY_API_BASE', '');

    return untrailingslashit(
        esc_url_raw(
            apply_filters('krepling_staging_gateway_api_base_url', $defaultBase)
        )
    );
}

function krepling_is_temporary_otp_gateway_debug_path($path)
{
    $normalizedPath = '/' . ltrim((string) $path, '/');

    return in_array($normalizedPath, array(
        '/api/otp/generate/',
        '/api/otp/validate/',
        '/api/shopper/auth/otp/request',
        '/api/shopper/auth/otp/verify',
        '/api/shopper/profile/change-phone/request-otp',
        '/api/shopper/profile/change-phone/verify-otp',
        '/api/shopper/me',
        '/api/shopper/addresses',
    ), true);
}

function krepling_gateway_change_phone_user_identifier($legacyUserId, $nativeUserId = '')
{
    $normalizedIdentifier = krepling_authenticated_native_user_id_value($legacyUserId);
    if ($normalizedIdentifier !== '') {
        return $normalizedIdentifier;
    }

    $normalizedNativeIdentifier = krepling_authenticated_native_user_id_value($nativeUserId);
    if ($normalizedNativeIdentifier !== '') {
        return $normalizedNativeIdentifier;
    }

    return '0';
}

function krepling_checkout_account_identifier($legacyUserId, $nativeUserId = '')
{
    $normalizedIdentifier = krepling_authenticated_native_user_id_value($legacyUserId);
    if ($normalizedIdentifier !== '') {
        return $normalizedIdentifier;
    }

    $normalizedNativeIdentifier = krepling_authenticated_native_user_id_value($nativeUserId);
    if ($normalizedNativeIdentifier !== '') {
        return $normalizedNativeIdentifier;
    }

    return '';
}

function krepling_build_gateway_change_phone_request_payload($legacyUserId, $phoneNumber, $countryCode, $nativeUserId = '', $emailAddress = '')
{
    $normalizedCountryCode = krepling_normalize_country_dial_code($countryCode);
    $phoneE164 = krepling_normalize_gateway_change_phone_number($phoneNumber, $normalizedCountryCode);
    $userIdentifier = krepling_gateway_change_phone_user_identifier($legacyUserId, $nativeUserId);
    $normalizedEmail = sanitize_email((string) $emailAddress);

    return array_filter(array(
        'legacy_user_id' => $userIdentifier,
        'phone_number' => $phoneE164 !== '' ? $phoneE164 : trim((string) $phoneNumber),
        'country_code' => $normalizedCountryCode,
        'email' => krepling_is_valid_email_address($normalizedEmail) ? $normalizedEmail : '',
    ), static function ($value) {
        return $value !== '';
    });
}

function krepling_build_gateway_change_phone_verify_payload($phoneNumber, $otp, $countryCode)
{
    $normalizedCountryCode = krepling_normalize_country_dial_code($countryCode);
    $phoneE164 = krepling_normalize_gateway_change_phone_number($phoneNumber, $normalizedCountryCode);

    return array_filter(array(
        'phone_number' => $phoneE164 !== '' ? $phoneE164 : trim((string) $phoneNumber),
        'code' => trim((string) $otp),
        'country_code' => $normalizedCountryCode,
    ), static function ($value) {
        return $value !== '';
    });
}

function krepling_merge_verified_phone_into_authenticated_state($phoneNumber, $countryCode, $loginEmail = '')
{
    if (
        !function_exists('krepling_wc_session_get') ||
        !function_exists('krepling_wc_session_set') ||
        !function_exists('krepling_store_user_detail_state')
    ) {
        return false;
    }

    $normalizedCountryCode = krepling_normalize_country_dial_code($countryCode);
    $phoneDigits = preg_replace('/\D+/', '', (string) $phoneNumber);
    $normalizedPhone = $normalizedCountryCode !== '' && $phoneDigits !== ''
        ? krepling_build_phone_e164($phoneDigits, $normalizedCountryCode)
        : '';
    $normalizedEmail = sanitize_email((string) $loginEmail);
    $userDetail = function_exists('krepling_wc_session_user_detail')
        ? krepling_wc_session_user_detail()
        : null;

    if (!is_object($userDetail)) {
        $userDetail = (object) array();
    }

    if (!isset($userDetail->userVM) || !is_object($userDetail->userVM)) {
        $userDetail->userVM = (object) array();
    }

    if ($phoneDigits !== '') {
        $userDetail->userVM->phone = $phoneDigits;
        $userDetail->userVM->phoneNumber = $phoneDigits;
    }

    if ($normalizedCountryCode !== '') {
        $userDetail->userVM->countryCode = $normalizedCountryCode;
    }

    $userDetail->userVM->isPhoneVerified = true;

    if (
        $normalizedEmail !== '' &&
        empty($userDetail->userVM->email) &&
        empty($userDetail->userVM->Email)
    ) {
        $userDetail->userVM->email = $normalizedEmail;
    }

    krepling_store_user_detail_state($userDetail);
    krepling_wc_session_set('isPhoneVerified', true);

    $verifiedState = krepling_wc_session_get('krepling_verified_smart_identifier', array());
    $verifiedState = is_array($verifiedState) ? $verifiedState : array();

    $channelDestinations = isset($verifiedState['channel_destinations']) && is_array($verifiedState['channel_destinations'])
        ? $verifiedState['channel_destinations']
        : array();
    $channelPayloads = isset($verifiedState['channel_payloads']) && is_array($verifiedState['channel_payloads'])
        ? $verifiedState['channel_payloads']
        : array();
    $availableChannels = isset($verifiedState['available_channels']) && is_array($verifiedState['available_channels'])
        ? array_values($verifiedState['available_channels'])
        : array();

    if ($normalizedEmail !== '' && empty($channelPayloads['email'])) {
        $channelPayloads['email'] = array(
            'type' => 'email',
            'identifier' => $normalizedEmail,
            'normalized' => $normalizedEmail,
            'country_iso2' => '',
            'identifier_dial_code' => '',
            'masked_destination' => krepling_mask_email_destination($normalizedEmail),
        );
    }

    if ($normalizedEmail !== '' && empty($channelDestinations['email'])) {
        $channelDestinations['email'] = krepling_mask_email_destination($normalizedEmail);
    }

    if ($normalizedPhone !== '') {
        $channelPayloads['sms'] = array(
            'type' => 'phone',
            'identifier' => $normalizedPhone,
            'normalized' => $normalizedPhone,
            'country_iso2' => '',
            'identifier_dial_code' => $normalizedCountryCode,
            'lookup_phone' => $phoneDigits,
            'masked_destination' => krepling_mask_phone_destination($normalizedPhone),
        );
        $channelDestinations['sms'] = krepling_mask_phone_destination($normalizedPhone);
    }

    foreach (array('email', 'sms') as $channel) {
        if (
            !empty($channelPayloads[$channel]) &&
            !in_array($channel, $availableChannels, true)
        ) {
            $availableChannels[] = $channel;
        }
    }

    $selectedChannel = krepling_normalize_smart_identifier_channel((string) ($verifiedState['selected_channel'] ?? ''));
    if ($selectedChannel === '') {
        $selectedChannel = !empty($channelPayloads['email']) ? 'email' : 'sms';
    }

    $fallbackChannels = array_values(array_filter(
        $availableChannels,
        static function ($channel) use ($selectedChannel) {
            return $channel !== $selectedChannel;
        }
    ));

    $updatedVerifiedState = array_merge($verifiedState, array_filter(array(
        'type' => isset($verifiedState['type']) && $verifiedState['type'] !== ''
            ? (string) $verifiedState['type']
            : ($normalizedEmail !== '' ? 'email' : 'phone'),
        'normalized' => isset($verifiedState['normalized']) && $verifiedState['normalized'] !== ''
            ? (string) $verifiedState['normalized']
            : ($normalizedEmail !== '' ? $normalizedEmail : $normalizedPhone),
        'masked_destination' => isset($channelDestinations[$selectedChannel]) ? (string) $channelDestinations[$selectedChannel] : '',
        'country_iso2' => isset($verifiedState['country_iso2']) ? (string) $verifiedState['country_iso2'] : '',
        'identifier_dial_code' => isset($verifiedState['identifier_dial_code']) && $verifiedState['identifier_dial_code'] !== ''
            ? (string) $verifiedState['identifier_dial_code']
            : $normalizedCountryCode,
        'channel' => isset($verifiedState['channel']) && $verifiedState['channel'] !== ''
            ? (string) $verifiedState['channel']
            : $selectedChannel,
        'selected_channel' => $selectedChannel,
        'available_channels' => $availableChannels,
        'fallback_channels' => $fallbackChannels,
        'channel_destinations' => $channelDestinations,
        'channel_payloads' => $channelPayloads,
    ), static function ($value) {
        return $value !== null;
    }));

    krepling_wc_session_set('krepling_verified_smart_identifier', $updatedVerifiedState);

    $postPaymentMarker = krepling_wc_session_get('krepling_post_payment_ephemeral_auth', array());
    if (is_array($postPaymentMarker) && !empty($postPaymentMarker)) {
        $postPaymentMarker['verified_identifier_state'] = $updatedVerifiedState;
        if ($normalizedEmail !== '' && empty($postPaymentMarker['login_email'])) {
            $postPaymentMarker['login_email'] = $normalizedEmail;
        }
        krepling_wc_session_set('krepling_post_payment_ephemeral_auth', $postPaymentMarker);
    }

    if (function_exists('krepling_wc_session_commit')) {
        krepling_wc_session_commit();
    }

    return true;
}

function krepling_normalize_gateway_change_phone_number($phoneNumber, $countryCode)
{
    $normalizedCountryCode = krepling_normalize_country_dial_code($countryCode);
    $trimmedPhone = trim((string) $phoneNumber);

    if ($trimmedPhone === '') {
        return '';
    }

    if ($trimmedPhone[0] === '+') {
        return $trimmedPhone;
    }

    return krepling_build_phone_e164($trimmedPhone, $normalizedCountryCode);
}

function krepling_authenticated_customer_id_from_user_detail($userDetail, array $fallback = array())
{
    $candidate = '';

    if (is_object($userDetail)) {
        if (isset($userDetail->userVM) && is_object($userDetail->userVM)) {
            $candidate = sanitize_text_field((string) (
                $userDetail->userVM->customerId ??
                $userDetail->userVM->CustomerId ??
                ''
            ));
        }

        if ($candidate === '') {
            $candidate = sanitize_text_field((string) (
                $userDetail->customerId ??
                $userDetail->CustomerId ??
                ''
            ));
        }
    } elseif (is_array($userDetail)) {
        $userVm = isset($userDetail['userVM']) && is_array($userDetail['userVM'])
            ? $userDetail['userVM']
            : (
                isset($userDetail['UserVM']) && is_array($userDetail['UserVM'])
                    ? $userDetail['UserVM']
                    : array()
            );

        if (!empty($userVm)) {
            $candidate = sanitize_text_field((string) (
                $userVm['customerId'] ??
                $userVm['CustomerId'] ??
                ''
            ));
        }

        if ($candidate === '') {
            $candidate = sanitize_text_field((string) (
                $userDetail['customerId'] ??
                $userDetail['CustomerId'] ??
                ''
            ));
        }
    }

    if ($candidate !== '') {
        return $candidate;
    }

    return sanitize_text_field((string) ($fallback['customer_id'] ?? ''));
}

function krepling_gateway_shopper_profile_source($shopperToken, $fallbackEmail = '')
{
    $shopperToken = trim((string) $shopperToken);
    $fallbackEmail = sanitize_email((string) $fallbackEmail);

    if ($shopperToken === '') {
        return array();
    }

    $response = krepling_gateway_authenticated_request('GET', '/api/shopper/me', $shopperToken);
    $gateway = krepling_gateway_parse_response($response, 'Unable to load shopper profile.');
    $body = is_array($gateway['body']) ? $gateway['body'] : array();
    $payload = isset($body['data']) && is_array($body['data']) ? $body['data'] : $body;

    if (function_exists('krepling_debug_log')) {
        krepling_debug_log('shopper_profile_source.response', array(
            'ok' => !empty($gateway['ok']),
            'status_code' => isset($gateway['status_code']) ? (int) $gateway['status_code'] : 0,
            'body_keys' => is_array($body) ? array_values(array_map('strval', array_keys($body))) : array(),
            'payload_keys' => is_array($payload) ? array_values(array_map('strval', array_keys($payload))) : array(),
            'fallback_email' => $fallbackEmail,
        ));
    }

    if (!is_array($payload) || empty($payload)) {
        return array();
    }

    $nativeUserId = krepling_authenticated_native_user_id_value(
        $payload['id'] ??
        $payload['userId'] ??
        $payload['Id'] ??
        $payload['UserId'] ??
        ''
    );
    $customerId = sanitize_text_field((string) (
        $payload['customerId'] ??
        $payload['CustomerId'] ??
        ''
    ));
    $email = sanitize_email((string) (
        $payload['email'] ??
        $payload['Email'] ??
        $payload['emailId'] ??
        $payload['EmailId'] ??
        $fallbackEmail
    ));
    $userName = sanitize_text_field((string) (
        $payload['userName'] ??
        $payload['UserName'] ??
        $payload['email'] ??
        $payload['Email'] ??
        $email
    ));
    $fullName = sanitize_text_field((string) (
        $payload['fullName'] ??
        $payload['FullName'] ??
        $payload['name'] ??
        $payload['Name'] ??
        trim((string) (
            ($payload['firstName'] ?? $payload['FirstName'] ?? '') . ' ' .
            ($payload['lastName'] ?? $payload['LastName'] ?? '')
        ))
    ));
    $phone = sanitize_text_field((string) (
        $payload['phone'] ??
        $payload['Phone'] ??
        $payload['phoneNumber'] ??
        $payload['PhoneNumber'] ??
        ''
    ));
    $countryCode = sanitize_text_field((string) (
        $payload['countryCode'] ??
        $payload['CountryCode'] ??
        ''
    ));
    $userVm = array();

    if ($nativeUserId !== '') {
        $userVm['userId'] = $nativeUserId;
    }

    if ($customerId !== '') {
        $userVm['customerId'] = $customerId;
    }

    if ($email !== '') {
        $userVm['email'] = $email;
        $userVm['emailId'] = $email;
    }

    if ($userName !== '') {
        $userVm['userName'] = $userName;
    }

    if ($fullName !== '') {
        $userVm['fullName'] = $fullName;
    }

    if ($phone !== '') {
        $userVm['phone'] = $phone;
    }

    if ($countryCode !== '') {
        $userVm['countryCode'] = $countryCode;
    }

    if (array_key_exists('phoneVerified', $payload) || array_key_exists('PhoneVerified', $payload)) {
        $userVm['isPhoneVerified'] = !empty($payload['phoneVerified'] ?? $payload['PhoneVerified'] ?? false);
    }

    if (array_key_exists('emailVerified', $payload) || array_key_exists('EmailVerified', $payload)) {
        $userVm['isEmailVerified'] = !empty($payload['emailVerified'] ?? $payload['EmailVerified'] ?? false);
    }

    if (function_exists('krepling_debug_log')) {
        krepling_debug_log('shopper_profile_source.identity', array(
            'native_user_id' => $nativeUserId,
            'customer_id' => $customerId,
            'email' => $email,
            'phone_present' => $phone !== '',
        ));
    }

    if (empty($userVm)) {
        return array();
    }

    return array(
        'user_detail' => array(
            'userVM' => $userVm,
        ),
        'userCheckoutVM' => $userVm,
        'profile' => $payload,
    );
}

function krepling_gateway_shopper_cards_source($shopperToken)
{
    $shopperToken = trim((string) $shopperToken);

    if ($shopperToken === '') {
        return array();
    }

    $response = krepling_gateway_authenticated_request('GET', '/api/shopper/cards', $shopperToken);
    $gateway = krepling_gateway_parse_response($response, 'Unable to load shopper cards.');
    $body = is_array($gateway['body']) ? $gateway['body'] : array();
    $payload = isset($body['data']) && is_array($body['data']) ? $body['data'] : $body;

    if (function_exists('krepling_debug_log')) {
        krepling_debug_log('shopper_cards_source.response', array(
            'ok' => !empty($gateway['ok']),
            'status_code' => isset($gateway['status_code']) ? (int) $gateway['status_code'] : 0,
            'payload_count' => is_array($payload) ? count($payload) : 0,
        ));
    }

    if (!is_array($payload) || empty($payload)) {
        return array();
    }

    $paymentMethods = array();

    foreach ($payload as $card) {
        if (is_object($card)) {
            $card = json_decode(wp_json_encode($card), true);
        }

        if (!is_array($card)) {
            continue;
        }

        $cardId = sanitize_text_field((string) (
            $card['cardId'] ??
            $card['paymentMethodId'] ??
            $card['id'] ??
            ''
        ));
        if ($cardId === '') {
            continue;
        }

        $paymentMethodId = sanitize_text_field((string) (
            $card['paymentMethodId'] ??
            $card['PaymentMethodId'] ??
            ''
        ));
        $customerId = sanitize_text_field((string) (
            $card['customerId'] ??
            $card['CustomerId'] ??
            ''
        ));
        $last4 = preg_replace('/\D+/', '', (string) (
            $card['last4'] ??
            $card['maskedCardNumber'] ??
            ''
        ));
        $expiryDate = sanitize_text_field((string) (
            $card['expiryDate'] ??
            $card['expiration'] ??
            ''
        ));

        if ($expiryDate === '') {
            $expMonth = preg_replace('/\D+/', '', (string) ($card['expMonth'] ?? $card['expiryMonth'] ?? ''));
            $expYear = preg_replace('/\D+/', '', (string) ($card['expYear'] ?? $card['expiryYear'] ?? ''));

            if ($expMonth !== '' && $expYear !== '') {
                $expiryDate = str_pad(substr($expMonth, -2), 2, '0', STR_PAD_LEFT) . '/' . substr($expYear, -2);
            }
        }

        $paymentMethods[] = array(
            'cardId' => $cardId,
            'paymentMethodId' => $paymentMethodId,
            'customerId' => $customerId,
            'cardType' => sanitize_key((string) ($card['cardType'] ?? $card['brand'] ?? '')),
            'maskedCardNumber' => $last4 !== '' ? ('****' . $last4) : '',
            'expiryDate' => $expiryDate,
            'isSetdefaultCard' => !empty($card['isDefault'] ?? $card['default'] ?? false),
            'cardHolderFirstName' => sanitize_text_field((string) ($card['cardHolderFirstName'] ?? '')),
            'cardHolderLastName' => sanitize_text_field((string) ($card['cardHolderLastName'] ?? '')),
            'cardToken' => sanitize_text_field((string) ($card['cardToken'] ?? $card['token'] ?? '')),
            'cvvMasking' => sanitize_text_field((string) ($card['cvvMasking'] ?? '')),
        );
    }

    if (function_exists('krepling_debug_log')) {
        krepling_debug_log('shopper_cards_source.cards', array(
            'card_count' => count($paymentMethods),
            'card_ids' => array_values(array_map(static function ($paymentMethod) {
                return isset($paymentMethod['cardId']) ? (string) $paymentMethod['cardId'] : '';
            }, $paymentMethods)),
        ));
    }

    $paymentMethods = krepling_filter_deleted_payment_methods($paymentMethods);

    if (empty($paymentMethods)) {
        return array();
    }

    return array(
        'paymentMethodVM' => $paymentMethods,
    );
}

function krepling_prune_deleted_payment_method_from_local_state($cardId)
{
    $cardId = sanitize_text_field((string) $cardId);

    if ($cardId === '') {
        return false;
    }

    if (function_exists('krepling_wc_session_mark_deleted_payment_method_id')) {
        krepling_wc_session_mark_deleted_payment_method_id($cardId);
    }

    $didUpdate = false;

    if (
        function_exists('krepling_wc_session_user_detail') &&
        function_exists('krepling_store_user_detail_state')
    ) {
        $sessionUserDetail = krepling_wc_session_user_detail();
        $normalizedUserDetail = function_exists('krepling_normalize_authenticated_user_detail_payload')
            ? krepling_normalize_authenticated_user_detail_payload($sessionUserDetail)
            : null;

        if (is_array($normalizedUserDetail) && !empty($normalizedUserDetail)) {
            $normalizedObject = json_decode(wp_json_encode($normalizedUserDetail));

            if ($normalizedObject) {
                krepling_store_user_detail_state($normalizedObject);
                $didUpdate = true;
            }
        }
    }

    if (function_exists('krepling_wc_session_get') && function_exists('krepling_wc_session_set')) {
        $sessionKey = 'krepling_new_legacy_signup_created';
        $sessionMarker = krepling_wc_session_get($sessionKey, []);

        if (
            is_array($sessionMarker) &&
            isset($sessionMarker['attached_payment_methods']) &&
            is_array($sessionMarker['attached_payment_methods'])
        ) {
            $sessionMarker['attached_payment_methods'] = krepling_filter_deleted_payment_methods(
                $sessionMarker['attached_payment_methods']
            );
            krepling_wc_session_set($sessionKey, $sessionMarker);
            $didUpdate = true;
        }
    }

    if ($didUpdate && function_exists('krepling_wc_session_commit')) {
        krepling_wc_session_commit();
    }

    return $didUpdate;
}

function krepling_gateway_change_phone_bearer_token()
{
    if (!function_exists('krepling_services_get_token')) {
        return new WP_Error(
            'krepling_missing_change_phone_merchant_token_helper',
            'Unable to authenticate change-phone request.'
        );
    }

    $token = krepling_services_get_token(false);
    if (is_wp_error($token)) {
        return $token;
    }

    $token = trim((string) $token);
    if ($token === '') {
        return new WP_Error(
            'krepling_missing_change_phone_merchant_token',
            'Merchant token is missing for change-phone request.'
        );
    }

    return $token;
}

function krepling_gateway_change_phone_upstream($path, $bearerToken, array $payload, $defaultMessage)
{
    $bearerToken = trim((string) $bearerToken);
    $base = krepling_staging_gateway_api_base_url();
    if ($base === '') {
        $base = krepling_gateway_api_base_url();
    }

    if ($base === '') {
        return array(
            'status' => 502,
            'message' => 'Krepling staging gateway base URL is not configured.',
            '__http_status' => 502,
        );
    }

    $url = $base . '/' . ltrim((string) $path, '/');
    $requestMethod = 'POST';

    krepling_log_temporary_otp_gateway_request($requestMethod, $url, $payload);

    $requestArgs = array(
        'method'  => $requestMethod,
        'timeout' => 25,
        'headers' => array(
            'Accept'       => 'application/json',
            'Content-Type' => 'application/json',
        ),
        'body' => wp_json_encode($payload),
    );

    if ($bearerToken !== '') {
        $requestArgs['headers']['Authorization'] = 'Bearer ' . $bearerToken;
    }

    $response = wp_remote_request($url, $requestArgs);

    krepling_log_temporary_otp_gateway_response($requestMethod, $url, $response);
    $response = krepling_normalize_transport_error($response, 'gateway ' . $requestMethod . ' ' . $url);

    if (is_wp_error($response)) {
        return array(
            'status' => 502,
            'message' => $response->get_error_message(),
            '__http_status' => 502,
        );
    }

    $statusCode = (int) wp_remote_retrieve_response_code($response);
    $rawBody = (string) wp_remote_retrieve_body($response);
    $body = json_decode($rawBody, true);

    if (!is_array($body)) {
        return array(
            'status' => $statusCode > 0 ? $statusCode : 502,
            'message' => (string) $defaultMessage,
            'raw_body' => $rawBody,
            'content_type' => (string) wp_remote_retrieve_header($response, 'content-type'),
            '__http_status' => $statusCode > 0 ? $statusCode : 502,
        );
    }

    $upstream = isset($body['data']) && is_array($body['data']) ? $body['data'] : $body;

    if (!is_array($upstream)) {
        $upstream = array();
    }

    if (!isset($upstream['status'])) {
        $upstream['status'] = ($statusCode >= 200 && $statusCode < 300) ? 1 : $statusCode;
    }

    if (empty($upstream['message'])) {
        if (!empty($body['message'])) {
            $upstream['message'] = (string) $body['message'];
        } elseif (!empty($body['detail']) && is_string($body['detail'])) {
            $upstream['message'] = (string) $body['detail'];
        } else {
            $upstream['message'] = ($statusCode >= 200 && $statusCode < 300)
                ? 'Request completed successfully.'
                : (string) $defaultMessage;
        }
    }

    if (!isset($upstream['detail']) && !empty($body['detail']) && is_string($body['detail'])) {
        $upstream['detail'] = (string) $body['detail'];
    }

    if (!isset($upstream['__http_status'])) {
        $upstream['__http_status'] = $statusCode;
    }

    return $upstream;
}

function krepling_temporary_otp_gateway_debug_log($label, $data = null)
{
    if (!krepling_debug_enabled()) {
        return;
    }

    $encoded = krepling_debug_build_log_suffix($data);
    krepling_log_debug_message('[KREPLING OTP DEBUG] ' . $label . ($encoded !== '' ? ' => ' . $encoded : ''));
}

function krepling_log_temporary_otp_gateway_request($method, $url, array $payload)
{
    krepling_temporary_otp_gateway_debug_log('request', array(
        'method' => strtoupper((string) $method),
        'url' => (string) $url,
        'payload' => $payload,
    ));
}

function krepling_log_temporary_otp_gateway_response($method, $url, $response)
{
    if (is_wp_error($response)) {
        krepling_temporary_otp_gateway_debug_log('response', array(
            'method' => strtoupper((string) $method),
            'url' => (string) $url,
            'wp_error' => array(
                'message' => $response->get_error_message(),
                'code' => $response->get_error_code(),
                'data' => $response->get_error_data(),
            ),
        ));

        return;
    }

    $rawBody = (string) wp_remote_retrieve_body($response);
    $decodedBody = json_decode($rawBody, true);
    $paymentMethodSummary = array();

    if (
        is_array($decodedBody) &&
        isset($decodedBody['data']['user_detail']['paymentMethodVM']) &&
        is_array($decodedBody['data']['user_detail']['paymentMethodVM'])
    ) {
        foreach ($decodedBody['data']['user_detail']['paymentMethodVM'] as $paymentMethod) {
            if (!is_array($paymentMethod)) {
                continue;
            }

            $paymentMethodSummary[] = array(
                'card_id' => isset($paymentMethod['cardId']) ? sanitize_text_field((string) $paymentMethod['cardId']) : '',
                'card_type' => isset($paymentMethod['cardType']) ? sanitize_key((string) $paymentMethod['cardType']) : '',
                'masked_card_number' => isset($paymentMethod['maskedCardNumber']) ? sanitize_text_field((string) $paymentMethod['maskedCardNumber']) : '',
                'card_token_present' => !empty($paymentMethod['cardToken']),
            );
        }
    }

    krepling_temporary_otp_gateway_debug_log('response', array(
        'method' => strtoupper((string) $method),
        'url' => (string) $url,
        'http_status' => (int) wp_remote_retrieve_response_code($response),
        'body_keys' => is_array($decodedBody) ? array_keys($decodedBody) : [],
        'has_data_wrapper' => is_array($decodedBody) && !empty($decodedBody['data']) && is_array($decodedBody['data']),
        'payment_method_summary' => $paymentMethodSummary,
        'payment_method_count' => count($paymentMethodSummary),
    ));
}

function krepling_gateway_shopper_addresses_source($shopperToken)
{
    $shopperToken = trim((string) $shopperToken);

    if ($shopperToken === '') {
        return array();
    }

    $response = krepling_gateway_authenticated_request('GET', '/api/shopper/addresses', $shopperToken);
    $gateway = krepling_gateway_parse_response($response, 'Unable to load shopper addresses.');
    $body = is_array($gateway['body']) ? $gateway['body'] : array();
    $payload = array();

    if (isset($body['data']) && is_array($body['data'])) {
        $payload = $body['data'];
    } elseif (isset($body['addresses']) && is_array($body['addresses'])) {
        $payload = $body['addresses'];
    } elseif (is_array($body)) {
        $payload = $body;
    }

    if (isset($payload['addresses']) && is_array($payload['addresses'])) {
        $payload = $payload['addresses'];
    }

    $addresses = array();

    foreach ($payload as $address) {
        $normalizedAddress = krepling_normalize_authenticated_checkout_address_entry($address);

        if (empty($normalizedAddress)) {
            continue;
        }

        $addressId = absint($normalizedAddress['id'] ?? ($normalizedAddress['Id'] ?? 0));
        $streetAddress1 = trim((string) ($normalizedAddress['streetAddress1'] ?? ''));

        if ($addressId <= 0 || $streetAddress1 === '') {
            continue;
        }

        $addresses[] = $normalizedAddress;
    }

    if (function_exists('krepling_debug_log')) {
        // TODO: remove temporary shopper address-book response logging after authenticated address hydration is stable.
        krepling_debug_log('shopper_address_book_response', array(
            'ok' => !empty($gateway['ok']),
            'status_code' => isset($gateway['status_code']) ? (int) $gateway['status_code'] : 0,
            'count' => count($addresses),
            'ids' => array_values(array_map(static function ($address) {
                return isset($address['id']) ? (string) $address['id'] : '';
            }, $addresses)),
            'body' => $body,
        ));
    }

    if (empty($addresses)) {
        return array();
    }

    return array(
        'user_detail' => array(
            'userVM' => array(
                'checkoutAddress' => $addresses,
            ),
            ),
        );
    }

function krepling_extract_legacy_existence_value($value)
{
    if (is_bool($value)) {
        return $value;
    }

    if (is_int($value) || is_float($value)) {
        return ((float) $value) > 0;
    }

    if (is_string($value)) {
        $trimmedValue = trim($value);

        if ($trimmedValue === '') {
            return null;
        }

        $normalizedValue = strtolower($trimmedValue);

        if ($normalizedValue === 'true') {
            return true;
        }

        if ($normalizedValue === 'false') {
            return false;
        }

        if (ctype_digit($trimmedValue) || is_numeric($trimmedValue)) {
            return ((float) $trimmedValue) > 0;
        }

        $decodedValue = json_decode($trimmedValue, true);
        if (json_last_error() === JSON_ERROR_NONE && $decodedValue !== null) {
            return krepling_extract_legacy_existence_value($decodedValue);
        }

        return null;
    }

    if (!is_array($value)) {
        return null;
    }

    $candidateKeys = array(
        'exists',
        'exist',
        'phoneExists',
        'phone_exists',
        'emailExists',
        'email_exists',
        'isPhoneNumberExist',
        'is_phone_number_exist',
        'isPhoneExist',
        'is_phone_exist',
        'isEmailExist',
        'is_email_exist',
        'value',
        'result',
        'data',
        'count',
        'total',
    );

    foreach ($candidateKeys as $candidateKey) {
        if (!array_key_exists($candidateKey, $value)) {
            continue;
        }

        $candidateValue = krepling_extract_legacy_existence_value($value[$candidateKey]);
        if ($candidateValue !== null) {
            return $candidateValue;
        }
    }

    if (count($value) === 1) {
        return krepling_extract_legacy_existence_value(reset($value));
    }

    return null;
}

function krepling_signup_check_services_base()
{
    if (defined('KREPLING_SIGNUP_CHECK_BASE') && KREPLING_SIGNUP_CHECK_BASE) {
        return untrailingslashit((string) KREPLING_SIGNUP_CHECK_BASE);
    }

    $env = getenv('KREPLING_SIGNUP_CHECK_BASE');
    if ($env) {
        return untrailingslashit((string) $env);
    }

    if (function_exists('krepling_services_get_base')) {
        $servicesBase = krepling_services_get_base();
        if ($servicesBase !== '') {
            return $servicesBase;
        }
    }

    if (defined('KREPLING_SERVICES_BASE') && KREPLING_SERVICES_BASE) {
        return untrailingslashit((string) KREPLING_SERVICES_BASE);
    }

    $servicesEnv = getenv('KREPLING_SERVICES_BASE');
    if ($servicesEnv) {
        return untrailingslashit((string) $servicesEnv);
    }

    return '';
}

function krepling_signup_check_services_request($path, array $payload, $logLabel)
{
    $base = krepling_signup_check_services_base();

    if ($base === '') {
        return new WP_Error(
            'krepling_signup_check_missing_base',
            'Signup check service base URL is not configured.'
        );
    }

    if (!function_exists('krepling_services_get_token')) {
        return new WP_Error(
            'krepling_signup_check_missing_token_helper',
            'Unable to authenticate signup check request.'
        );
    }

    $token = krepling_services_get_token(false);
    if (is_wp_error($token)) {
        krepling_debug_log('smartIdentifier ' . $logLabel . '_token_error', array(
            'message' => $token->get_error_message(),
            'code' => $token->get_error_code(),
        ));
        return $token;
    }

    $url = $base . '/' . ltrim((string) $path, '/');
    $requestBody = wp_json_encode($payload);

    krepling_debug_log('smartIdentifier ' . $logLabel . '_request', array(
        'method' => 'POST',
        'url' => $url,
        'body' => $requestBody,
    ));

    $response = wp_remote_post(
        $url,
        array(
            'timeout' => 20,
            'headers' => array(
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $token,
            ),
            'body' => $requestBody,
        )
    );
    $response = krepling_normalize_transport_error($response, 'smartIdentifier ' . $logLabel);

    if (is_wp_error($response)) {
        krepling_debug_log('smartIdentifier ' . $logLabel . '_wp_error', array(
            'message' => $response->get_error_message(),
            'code' => $response->get_error_code(),
        ));
        return $response;
    }

    $statusCode = wp_remote_retrieve_response_code($response);
    $body = trim((string) wp_remote_retrieve_body($response));

    krepling_debug_log('smartIdentifier ' . $logLabel . '_response', array(
        'http_code' => $statusCode,
        'body' => $body,
    ));

    if ($statusCode >= 400) {
        $decodedError = json_decode($body, true);
        $message = is_array($decodedError) && !empty($decodedError['message'])
            ? (string) $decodedError['message']
            : 'Unable to verify this value right now.';

        return new WP_Error(
            'krepling_signup_check_http_error',
            $message,
            array(
                'status_code' => $statusCode,
                'body' => $decodedError ?: $body,
            )
        );
    }

    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        return new WP_Error(
            'krepling_signup_check_invalid_response',
            'Unexpected response while checking the identifier.'
        );
    }

    return $decoded;
}

function krepling_legacy_email_exists($email)
{
    $email = sanitize_email((string) $email);

    if ($email === '') {
        return false;
    }

    $response = krepling_signup_check_services_request(
        '/checkout/signup/check-email',
        array(
            'Email' => $email,
        ),
        'email_lookup'
    );

    if (is_wp_error($response)) {
        return $response;
    }

    $body = wp_json_encode($response);
    $exists = krepling_extract_legacy_existence_value($body);

    if ($exists !== null) {
        krepling_debug_log('smartIdentifier email_lookup_result', array(
            'exists' => (bool) $exists,
            'source' => isset($response['source']) ? (string) $response['source'] : '',
        ));
        return $exists;
    }

    krepling_log_debug_message('[krepling-smart-identifier] Unexpected email lookup response: ' . $body);

    return new WP_Error('krepling_invalid_email_lookup_response', 'Unexpected response while checking the email address.');
}

function krepling_infer_lookup_country_code(array $identifier)
{
    $countryCode = krepling_country_dial_code_from_iso2((string) ($identifier['country_iso2'] ?? ''));
    if ($countryCode !== '') {
        return $countryCode;
    }

    $normalizedDigits = preg_replace('/\D+/', '', (string) ($identifier['normalized'] ?? ''));
    $localDigits = preg_replace('/\D+/', '', (string) ($identifier['lookup_phone'] ?? ''));

    if (
        $normalizedDigits !== '' &&
        $localDigits !== '' &&
        strlen($normalizedDigits) > strlen($localDigits) &&
        substr($normalizedDigits, -strlen($localDigits)) === $localDigits
    ) {
        $prefixDigits = substr($normalizedDigits, 0, strlen($normalizedDigits) - strlen($localDigits));
        if ($prefixDigits !== '') {
            return '+' . $prefixDigits;
        }
    }

    return '';
}

function krepling_legacy_phone_exists(array $identifier)
{
    $phoneDigits = preg_replace('/\D+/', '', (string) ($identifier['lookup_phone'] ?? ''));
    $phoneNumber = trim((string) ($identifier['normalized'] ?? ''));
    $countryCode = krepling_infer_lookup_country_code($identifier);

    if ($phoneNumber === '' && $phoneDigits !== '' && $countryCode !== '') {
        $phoneNumber = krepling_build_phone_e164($phoneDigits, $countryCode);
    }

    if ($phoneNumber === '' && $phoneDigits !== '') {
        $phoneNumber = $phoneDigits;
    }

    if ($phoneNumber === '' || $countryCode === '') {
        return false;
    }

    $response = krepling_signup_check_services_request(
        '/checkout/signup/check-phone',
        array(
            'PhoneNumber' => $phoneNumber,
            'CountryCode' => $countryCode,
        ),
        'phone_lookup'
    );

    if (is_wp_error($response)) {
        return $response;
    }

    $body = wp_json_encode($response);
    $exists = krepling_extract_legacy_existence_value($body);

    if ($exists !== null) {
        krepling_debug_log('smartIdentifier phone_lookup_result', array(
            'exists' => (bool) $exists,
            'source' => isset($response['source']) ? (string) $response['source'] : '',
        ));
        return $exists;
    }

    krepling_log_debug_message('[krepling-smart-identifier] Unexpected phone lookup response: ' . $body);

    return new WP_Error('krepling_invalid_phone_lookup_response', 'Unexpected response while checking the phone number.');
}

function krepling_smart_identifier_exists(array $identifier)
{
    if (($identifier['type'] ?? '') === 'email') {
        return krepling_legacy_email_exists($identifier['normalized'] ?? '');
    }

    if (($identifier['type'] ?? '') === 'phone') {
        return krepling_legacy_phone_exists($identifier);
    }

    return false;
}

function krepling_build_smart_identifier_otp_payload(array $identifier, $otp = '')
{
    $identifierType = isset($identifier['type']) ? (string) $identifier['type'] : '';
    $normalizedIdentifier = isset($identifier['normalized']) ? (string) $identifier['normalized'] : '';
    $requestedChannel = krepling_normalize_smart_identifier_channel($identifier['requested_channel'] ?? '');
    $otpRequestId = sanitize_text_field((string) ($identifier['otp_request_id'] ?? ''));
    $payload = array(
        'identifier' => $normalizedIdentifier,
        'identifier_type' => $identifierType,
        'purpose' => 'signin',
    );

    if ($identifierType === 'email') {
        $payload['email'] = $normalizedIdentifier;
    } elseif ($identifierType === 'phone') {
        $payload['phone'] = $normalizedIdentifier;
    }

    if ($otp !== '') {
        $payload['otp'] = trim((string) $otp);
    }

    if ($requestedChannel !== '') {
        $payload['requested_channel'] = $requestedChannel;
        $payload['channel'] = $requestedChannel;
    }

    if ($otpRequestId !== '') {
        $payload['otp_request_id'] = $otpRequestId;
    }

    return $payload;
}

function krepling_build_shopper_otp_request_payload(array $identifier, array $pendingState = array())
{
    $identifierType = isset($identifier['type']) ? (string) $identifier['type'] : '';
    $normalizedIdentifier = isset($identifier['normalized']) ? (string) $identifier['normalized'] : '';
    $requestedChannel = krepling_normalize_smart_identifier_channel($identifier['requested_channel'] ?? '');
    $otpRequestId = sanitize_text_field((string) ($identifier['otp_request_id'] ?? ''));
    $payload = array();

    if ($requestedChannel !== '') {
        $payload['requested_channel'] = $requestedChannel;
    }

    if ($identifierType === 'email') {
        $payload['email'] = sanitize_email($normalizedIdentifier);
    } elseif ($identifierType === 'phone') {
        $payload['phoneNumber'] = trim((string) $normalizedIdentifier);
    }

    if ($otpRequestId !== '') {
        $payload['otp_request_id'] = $otpRequestId;
    }

    $pendingMatchesIdentifier = false;

    if (!empty($pendingState)) {
        $pendingMatchesIdentifier = (
            isset($pendingState['type'], $pendingState['normalized']) &&
            (string) $pendingState['type'] === $identifierType &&
            (string) $pendingState['normalized'] === $normalizedIdentifier
        );

        if (
            !$pendingMatchesIdentifier &&
            isset($pendingState['channel_payloads']) &&
            is_array($pendingState['channel_payloads'])
        ) {
            foreach ($pendingState['channel_payloads'] as $channelPayload) {
                if (
                    !is_array($channelPayload) ||
                    empty($channelPayload['type']) ||
                    empty($channelPayload['normalized'])
                ) {
                    continue;
                }

                if (
                    (string) $channelPayload['type'] === $identifierType &&
                    (string) $channelPayload['normalized'] === $normalizedIdentifier
                ) {
                    $pendingMatchesIdentifier = true;
                    break;
                }
            }
        }
    }

    if (
        $pendingMatchesIdentifier &&
        isset($pendingState['channel_payloads']) &&
        is_array($pendingState['channel_payloads'])
    ) {
        foreach ($pendingState['channel_payloads'] as $channelPayload) {
            if (
                !is_array($channelPayload) ||
                empty($channelPayload['type']) ||
                empty($channelPayload['normalized'])
            ) {
                continue;
            }

            $payloadType = (string) $channelPayload['type'];
            $payloadNormalized = (string) $channelPayload['normalized'];

            if ($payloadType === 'email' && empty($payload['email'])) {
                $payload['email'] = sanitize_email($payloadNormalized);
            } elseif ($payloadType === 'phone' && empty($payload['phoneNumber'])) {
                $payload['phoneNumber'] = trim($payloadNormalized);
            }
        }
    }

    return array_filter($payload, static function ($value) {
        return $value !== '';
    });
}

function krepling_build_shopper_otp_verify_payload(array $identifier, $otp = '')
{
    $payload = krepling_build_shopper_otp_request_payload($identifier);

    if (trim((string) $otp) !== '') {
        $payload['code'] = trim((string) $otp);
    }

    return $payload;
}

function krepling_smart_identifier_not_found_response(array $identifier)
{
    $message = ($identifier['type'] ?? '') === 'phone'
        ? 'No account was found for this phone number.'
        : 'No account was found for this email address.';

    return array(
        'status' => 404,
        'message' => $message,
        'field_error' => true,
        'identifier_type' => isset($identifier['type']) ? (string) $identifier['type'] : '',
    );
}

function krepling_is_expired_otp_message($message)
{
    $normalizedMessage = strtolower(trim((string) $message));

    return $normalizedMessage !== '' &&
        (
            strpos($normalizedMessage, 'expired') !== false ||
            strpos($normalizedMessage, 'expire') !== false
        );
}

function krepling_smart_identifier_gateway_message(array $body, $default = '')
{
    if (isset($body['data']) && is_array($body['data']) && !empty($body['data']['message'])) {
        return (string) $body['data']['message'];
    }

    if (isset($body['data']) && is_array($body['data']) && !empty($body['data']['detail'])) {
        return (string) $body['data']['detail'];
    }

    if (!empty($body['message'])) {
        return (string) $body['message'];
    }

    if (!empty($body['detail'])) {
        return (string) $body['detail'];
    }

    return (string) $default;
}

function krepling_extract_smart_identifier_login_upstream(array $body)
{
    if (!isset($body['data']) || !is_array($body['data'])) {
        return null;
    }

    $upstream = $body['data'];
    $statusCode = isset($body['status_code']) ? (int) $body['status_code'] : 200;
    $isGatewayOk = !array_key_exists('ok', $body) || !empty($body['ok']);
    $isUpstreamOk = isset($upstream['status']) ? (int) $upstream['status'] === 1 : false;

    if (
        !$isGatewayOk ||
        $statusCode >= 400 ||
        !$isUpstreamOk ||
        empty($upstream['token']) ||
        empty($upstream['user_detail']) ||
        !is_array($upstream['user_detail'])
    ) {
        return null;
    }

    foreach (array('temporaryPassword', 'TemporaryPassword', 'temproryPassword', 'TemproryPassword', 'password', 'Password') as $key) {
        if (!isset($upstream[$key]) && isset($body[$key])) {
            $upstream[$key] = $body[$key];
        }
    }

    return $upstream;
}

function krepling_normalize_smart_identifier($rawIdentifier, $normalizedHint = '', $countryIso2 = '')
{
    $rawIdentifier = trim((string) $rawIdentifier);
    $normalizedHint = preg_replace('/[^+\d]/', '', (string) $normalizedHint);
    $countryIso2 = strtoupper(substr(trim((string) $countryIso2), 0, 2));
    $emailCandidate = sanitize_email(strtolower($rawIdentifier));

    if (krepling_is_valid_email_address($emailCandidate)) {
        return array(
            'type' => 'email',
            'normalized' => $emailCandidate,
            'masked_destination' => krepling_mask_email_destination($emailCandidate),
            'country_iso2' => '',
        );
    }

    $digits = preg_replace('/\D+/', '', $rawIdentifier);
    $normalizedPhone = '';

    if (preg_match('/^\+\d{7,15}$/', $normalizedHint)) {
        $normalizedPhone = $normalizedHint;
        $digits = preg_replace('/\D+/', '', $normalizedHint);
    }

    if ($normalizedPhone !== '' && krepling_is_valid_phone_number($digits)) {
        return array(
            'type' => 'phone',
            'normalized' => $normalizedPhone,
            'lookup_phone' => $digits,
            'masked_destination' => krepling_mask_phone_destination($normalizedPhone),
            'country_iso2' => $countryIso2,
        );
    }

    return null;
}

function krepling_lookup_smart_identifier(array $identifier)
{
    if (!in_array(($identifier['type'] ?? ''), array('email', 'phone'), true)) {
        return array(
            'status' => 0,
            'recognized' => false,
            'message' => 'Enter a valid email address or phone number.',
        );
    }

    $exists = krepling_smart_identifier_exists($identifier);
    if (is_wp_error($exists)) {
        return array(
            'status' => 502,
            'recognized' => false,
            'message' => $exists->get_error_message(),
        );
    }

    $state = array(
        'type' => (string) ($identifier['type'] ?? ''),
        'normalized' => (string) ($identifier['normalized'] ?? ''),
        'masked_destination' => (string) ($identifier['masked_destination'] ?? ''),
        'country_iso2' => (string) ($identifier['country_iso2'] ?? ''),
    );

    return array_filter(array(
        'status' => 1,
        'recognized' => (bool) $exists,
        'message' => $exists ? 'Account recognized.' : '',
    ) + krepling_smart_identifier_response_fields_from_state($state), static function ($value) {
        if (is_array($value)) {
            return !empty($value);
        }

        if (is_bool($value)) {
            return true;
        }

        return $value !== '';
    });
}

function krepling_bootstrap_smart_identifier_session_from_shopper_token(array $state, array $verifiedBody, $browserName = '')
{
    $verifiedPayload = (isset($verifiedBody['data']) && is_array($verifiedBody['data']))
        ? $verifiedBody['data']
        : $verifiedBody;
    $shopperToken = trim((string) ($verifiedPayload['token'] ?? ''));

    if ($shopperToken === '') {
        return array(
            'ok' => false,
            'status' => 502,
            'message' => 'OTP verification did not return a shopper token.',
        );
    }

    $profileResponse = krepling_gateway_authenticated_request('GET', '/api/shopper/me', $shopperToken);
    $profileGateway = krepling_gateway_parse_response($profileResponse, 'Unable to load shopper profile.');
    $profileBody = is_array($profileGateway['body']) ? $profileGateway['body'] : array();
    $profilePayload = (isset($profileBody['data']) && is_array($profileBody['data']))
        ? $profileBody['data']
        : $profileBody;

    $loginEmail = sanitize_email((string) (
        $profilePayload['email'] ??
        $profilePayload['Email'] ??
        ((isset($state['type']) ? (string) $state['type'] : '') === 'email'
            ? (string) ($state['normalized'] ?? '')
            : '')
    ));

    if (!is_email($loginEmail)) {
        return array(
            'ok' => false,
            'status' => 502,
            'message' => 'Unable to determine shopper email after OTP verification.',
            'profile_body' => $profileBody,
        );
    }

    $userDetailsUpstream = krepling_service_private_upstream(
        '/account/user-details',
        array(
            'Email' => $loginEmail,
            'UserToken' => $shopperToken,
        )
    );

    if (
        !isset($userDetailsUpstream['status']) ||
        (int) $userDetailsUpstream['status'] !== 200 ||
        empty($userDetailsUpstream['user_detail']) ||
        !is_array($userDetailsUpstream['user_detail'])
    ) {
        return array(
            'ok' => false,
            'status' => isset($userDetailsUpstream['status']) ? (int) $userDetailsUpstream['status'] : 502,
            'message' => !empty($userDetailsUpstream['message'])
                ? (string) $userDetailsUpstream['message']
                : 'Unable to load shopper details after OTP verification.',
            'profile_body' => $profileBody,
            'user_details_upstream' => $userDetailsUpstream,
        );
    }

    $userCheckoutVm = array();
    if (!empty($verifiedPayload['userCheckoutVM']) && is_array($verifiedPayload['userCheckoutVM'])) {
        $userCheckoutVm = $verifiedPayload['userCheckoutVM'];
    } elseif (!empty($profilePayload) && is_array($profilePayload)) {
        $userCheckoutVm = array_filter(array(
            'userId' => isset($profilePayload['id']) ? (string) $profilePayload['id'] : (isset($profilePayload['userId']) ? (string) $profilePayload['userId'] : ''),
            'customerId' => isset($profilePayload['customerId']) ? (string) $profilePayload['customerId'] : '',
            'email' => $loginEmail,
            'emailId' => $loginEmail,
            'userName' => isset($profilePayload['email']) ? (string) $profilePayload['email'] : $loginEmail,
            'fullName' => isset($profilePayload['name']) ? (string) $profilePayload['name'] : '',
            'phone' => isset($profilePayload['phone']) ? (string) $profilePayload['phone'] : '',
            'countryCode' => isset($profilePayload['countryCode']) ? (string) $profilePayload['countryCode'] : '',
            'isPhoneVerified' => !empty($profilePayload['phoneVerified']),
            'isEmailVerified' => !empty($profilePayload['emailVerified']),
        ), static function ($value) {
            return $value !== '' && $value !== null;
        });
    }

    $sessionUpstream = array(
        'status' => 1,
        'message' => !empty($verifiedPayload['message'])
            ? (string) $verifiedPayload['message']
            : 'Login Successfully !!!!',
        'token' => $shopperToken,
        'shopperToken' => $shopperToken,
        'userCheckoutVM' => $userCheckoutVm,
        'user_detail' => $userDetailsUpstream['user_detail'],
    );

    $sessionCreated = krepling_store_authenticated_user_session_from_service(
        $sessionUpstream,
        sanitize_text_field((string) $browserName),
        (string) krepling_wc_session_get('current_deviceLocation', ''),
        $loginEmail,
        array(
            'skip_account_login_exchange' => true,
            'store_shopper_token' => true,
            'session_token_source' => 'shopper_otp_verify',
        )
    );

    return array(
        'ok' => (bool) $sessionCreated,
        'status' => $sessionCreated ? 1 : 502,
        'message' => $sessionCreated
            ? 'Login Successfully !!!!'
            : 'We verified your code but could not create your checkout session.',
        'login_email' => $loginEmail,
        'verified_payload' => $verifiedPayload,
        'profile_payload' => $profilePayload,
        'profile_body' => $profileBody,
        'user_details_upstream' => $userDetailsUpstream,
        'account_snapshot' => array(
            'email' => sanitize_email((string) (
                $profilePayload['email'] ??
                $userCheckoutVm['email'] ??
                ''
            )),
            'customer_id' => sanitize_text_field((string) (
                $profilePayload['customerId'] ??
                $verifiedPayload['customerId'] ??
                ''
            )),
            'user_id' => sanitize_text_field((string) (
                $userCheckoutVm['userId'] ??
                $profilePayload['id'] ??
                $profilePayload['userId'] ??
                ''
            )),
            'phone' => sanitize_text_field((string) (
                $profilePayload['phone'] ??
                $profilePayload['phoneNumber'] ??
                $userCheckoutVm['phone'] ??
                ''
            )),
            'country_code' => sanitize_text_field((string) (
                $profilePayload['countryCode'] ??
                $userCheckoutVm['countryCode'] ??
                ''
            )),
            'phone_verified' => !empty(
                $profilePayload['phoneVerified'] ??
                $userCheckoutVm['isPhoneVerified'] ??
                false
            ),
            'email_verified' => !empty(
                $profilePayload['emailVerified'] ??
                $userCheckoutVm['isEmailVerified'] ??
                false
            ),
        ),
        'user_vm_snapshot' => isset($userDetailsUpstream['user_detail']['UserVM']) && is_array($userDetailsUpstream['user_detail']['UserVM'])
            ? $userDetailsUpstream['user_detail']['UserVM']
            : (
                isset($userDetailsUpstream['user_detail']['userVM']) && is_array($userDetailsUpstream['user_detail']['userVM'])
                    ? $userDetailsUpstream['user_detail']['userVM']
                    : array()
            ),
        'session_upstream' => $sessionUpstream,
    );
}

function krepling_send_smart_identifier_otp(array $identifier)
{
    $pendingState = krepling_wc_session_get('krepling_pending_smart_identifier', array());
    $requestedChannel = krepling_normalize_smart_identifier_channel($identifier['requested_channel'] ?? '');
    $pendingSelectedChannel = '';
    $canReusePendingOtpRequest = false;
    $canTrustPendingChannelPayload = false;

    if (
        $requestedChannel !== '' &&
        is_array($pendingState) &&
        isset($pendingState['channel_payloads'][$requestedChannel]) &&
        is_array($pendingState['channel_payloads'][$requestedChannel])
    ) {
        $requestedChannelPayload = $pendingState['channel_payloads'][$requestedChannel];
        $pendingNormalized = isset($pendingState['normalized']) ? (string) $pendingState['normalized'] : '';
        $requestedPayloadNormalized = isset($requestedChannelPayload['normalized']) ? (string) $requestedChannelPayload['normalized'] : '';
        $identifierNormalized = isset($identifier['normalized']) ? (string) $identifier['normalized'] : '';

        $canTrustPendingChannelPayload = (
            ($pendingNormalized !== '' && $identifierNormalized !== '' && $pendingNormalized === $identifierNormalized) ||
            ($requestedPayloadNormalized !== '' && $identifierNormalized !== '' && $requestedPayloadNormalized === $identifierNormalized)
        );
    }

    if (
        !$canTrustPendingChannelPayload &&
        in_array(($identifier['type'] ?? ''), array('email', 'phone'), true)
    ) {
        $exists = krepling_smart_identifier_exists($identifier);

        if (is_wp_error($exists)) {
            return array(
                'status' => 502,
                'message' => $exists->get_error_message(),
            );
        }

        if (!$exists) {
            krepling_wc_session_forget('krepling_pending_smart_identifier');
            krepling_wc_session_forget('krepling_verified_smart_identifier');

            return krepling_smart_identifier_not_found_response($identifier);
        }
    }

    $pendingMatchesCurrentIdentifier = (
        is_array($pendingState) &&
        !empty($pendingState['type']) &&
        !empty($pendingState['normalized']) &&
        isset($identifier['type'], $identifier['normalized']) &&
        (string) $pendingState['type'] === (string) $identifier['type'] &&
        (string) $pendingState['normalized'] === (string) $identifier['normalized']
    );

    if (
        is_array($pendingState) &&
        !empty($pendingState['otp_request_id']) &&
        ($pendingMatchesCurrentIdentifier || $canTrustPendingChannelPayload)
    ) {
        $pendingSelectedChannel = krepling_normalize_smart_identifier_channel(
            $pendingState['selected_channel'] ?? ($pendingState['channel'] ?? '')
        );
        $canReusePendingOtpRequest = (
            $requestedChannel !== '' &&
            $pendingSelectedChannel !== '' &&
            $requestedChannel !== $pendingSelectedChannel
        );
    }

    if ($canReusePendingOtpRequest) {
        $identifier['otp_request_id'] = (string) $pendingState['otp_request_id'];
    }

    if (function_exists('krepling_debug_log')) {
        // TODO: Remove this temporary smart-identifier OTP generate debug logging after channel-switch resend behavior is verified.
        krepling_debug_log('smartIdentifier otp_generate_request_context', array(
            'identifier_type' => isset($identifier['type']) ? (string) $identifier['type'] : '',
            'normalized_identifier' => isset($identifier['normalized']) ? (string) $identifier['normalized'] : '',
            'requested_channel' => $requestedChannel,
            'pending_selected_channel' => $pendingSelectedChannel,
            'reusing_pending_otp_request' => $canReusePendingOtpRequest,
            'otp_request_id_present' => !empty($identifier['otp_request_id']),
            'payload' => function_exists('krepling_mask_sensitive')
                ? krepling_mask_sensitive(krepling_build_shopper_otp_request_payload($identifier, $pendingState))
                : krepling_build_shopper_otp_request_payload($identifier, $pendingState),
        ));
    }

    $response = krepling_gateway_public_request(
        'POST',
        '/api/shopper/auth/otp/request',
        krepling_build_shopper_otp_request_payload($identifier, $pendingState)
    );
    $gateway = krepling_gateway_parse_response($response, 'Unable to send the verification code.');
    $body = is_array($gateway['body']) ? $gateway['body'] : array();
    $gatewayMessage = krepling_smart_identifier_gateway_message($body, $gateway['message']);
    if (
        $gateway['ok'] &&
        (
            $gatewayMessage === '' ||
            $gatewayMessage === 'Unable to send the verification code.'
        )
    ) {
        $gatewayMessage = 'Verification code sent.';
    }

    if (function_exists('krepling_debug_log')) {
        // TODO: Remove this temporary smart-identifier OTP generate debug logging after channel-switch resend behavior is verified.
        krepling_debug_log('smartIdentifier otp_generate_response', array(
            'ok' => !empty($gateway['ok']),
            'status_code' => isset($gateway['status_code']) ? (int) $gateway['status_code'] : 0,
            'message' => (string) $gatewayMessage,
            'body' => function_exists('krepling_mask_sensitive')
                ? krepling_mask_sensitive($body)
                : $body,
        ));
    }

    if (!$gateway['ok']) {
        $errorState = array(
            'type' => (string) ($identifier['type'] ?? ''),
            'normalized' => (string) ($identifier['normalized'] ?? ''),
            'masked_destination' => (string) ($identifier['masked_destination'] ?? ''),
            'country_iso2' => (string) ($identifier['country_iso2'] ?? ''),
            'identifier_dial_code' => (string) ($identifier['identifier_dial_code'] ?? ''),
            'channel' => $requestedChannel !== '' ? $requestedChannel : $pendingSelectedChannel,
            'selected_channel' => $requestedChannel !== '' ? $requestedChannel : $pendingSelectedChannel,
            'available_channels' => isset($pendingState['available_channels']) && is_array($pendingState['available_channels'])
                ? array_values($pendingState['available_channels'])
                : array(),
            'fallback_channels' => isset($pendingState['available_channels']) && is_array($pendingState['available_channels'])
                ? array_values(array_filter(
                    $pendingState['available_channels'],
                    static function ($channel) use ($requestedChannel, $pendingSelectedChannel) {
                        $selected = $requestedChannel !== '' ? $requestedChannel : $pendingSelectedChannel;

                        return $channel !== $selected;
                    }
                ))
                : array(),
            'channel_destinations' => isset($pendingState['channel_destinations']) && is_array($pendingState['channel_destinations'])
                ? $pendingState['channel_destinations']
                : array(),
            'channel_explanation' => isset($pendingState['channel_explanation']) ? (string) $pendingState['channel_explanation'] : '',
            'channel_payloads' => isset($pendingState['channel_payloads']) && is_array($pendingState['channel_payloads'])
                ? $pendingState['channel_payloads']
                : array(),
        );
        $selectedErrorChannel = $errorState['selected_channel'] ?: $errorState['channel'];

        if (
            $selectedErrorChannel !== '' &&
            isset($errorState['channel_destinations'][$selectedErrorChannel]) &&
            $errorState['channel_destinations'][$selectedErrorChannel] !== ''
        ) {
            $errorState['masked_destination'] = (string) $errorState['channel_destinations'][$selectedErrorChannel];
        }

        return array_filter(array(
            'status' => $gateway['status_code'],
            'message' => $gatewayMessage,
            'retry_after_seconds' => isset($body['retry_after_seconds'])
                ? absint($body['retry_after_seconds'])
                : null,
        ) + krepling_smart_identifier_response_fields_from_state($errorState), static function ($value) {
            if (is_array($value)) {
                return !empty($value);
            }

            return $value !== null;
        });
    }

    if (array_key_exists('recognized', $body) && !$body['recognized']) {
        krepling_wc_session_forget('krepling_pending_smart_identifier');
        krepling_wc_session_forget('krepling_verified_smart_identifier');

        return krepling_smart_identifier_not_found_response($identifier);
    }

    $channelMeta = krepling_extract_smart_identifier_channel_meta($identifier, $body);
    $channel = $channelMeta['selected_channel'];

    $state = array(
        'type' => (string) ($identifier['type'] ?? ''),
        'normalized' => (string) ($identifier['normalized'] ?? ''),
        'masked_destination' => (string) $channelMeta['masked_destination'],
        'country_iso2' => (string) ($identifier['country_iso2'] ?? ''),
        'identifier_dial_code' => (string) ($identifier['identifier_dial_code'] ?? ''),
        'channel' => $channel,
        'selected_channel' => $channel,
        'selected_identifier' => (string) ($channelMeta['selected_identifier'] ?? ''),
        'available_channels' => $channelMeta['available_channels'],
        'fallback_channels' => $channelMeta['fallback_channels'],
        'channel_destinations' => $channelMeta['channel_destinations'],
        'channel_explanation' => $channelMeta['channel_explanation'],
        'channel_payloads' => $channelMeta['channel_payloads'],
        'otp_request_id' => isset($body['otp_request_id']) ? (string) $body['otp_request_id'] : '',
        'expires_at' => isset($body['expires_at']) ? (string) $body['expires_at'] : '',
        'sent_at' => time(),
    );

    krepling_wc_session_set('krepling_pending_smart_identifier', $state);
    krepling_wc_session_forget('krepling_verified_smart_identifier');

    return array_filter(array(
        'status' => 1,
        'message' => $gatewayMessage !== '' ? $gatewayMessage : 'Verification code sent.',
        'otp_request_id' => $state['otp_request_id'],
        'expires_at' => $state['expires_at'],
        'retry_after_seconds' => isset($body['retry_after_seconds'])
            ? absint($body['retry_after_seconds'])
            : null,
    ) + krepling_smart_identifier_response_fields_from_state($state), static function ($value) {
        if (is_array($value)) {
            return !empty($value);
        }

        return $value !== '' && $value !== null;
    });
}

function krepling_verify_smart_identifier_otp($otp, $browserName = '')
{
    $otp = trim((string) $otp);
    $state = krepling_wc_session_get('krepling_pending_smart_identifier', array());

    if (empty($state) || !is_array($state)) {
        return array(
            'status' => 4,
            'message' => 'Request a new verification code to continue.',
        );
    }

    $identifier = array(
        'type' => isset($state['type']) ? (string) $state['type'] : '',
        'normalized' => isset($state['normalized']) ? (string) $state['normalized'] : '',
    );
    $response = krepling_gateway_public_request(
        'POST',
        '/api/shopper/auth/otp/verify',
        krepling_build_shopper_otp_verify_payload($identifier, $otp)
    );
    $gateway = krepling_gateway_parse_response($response, 'Verification failed. Please try again.');
    $body = $gateway['body'];
    $message = krepling_smart_identifier_gateway_message($body, $gateway['message']);
    $lastUsedChannel = $gateway['ok']
        ? krepling_normalize_smart_identifier_channel(
            $body['last_used_channel'] ??
            (
                isset($body['data']) && is_array($body['data'])
                    ? ($body['data']['last_used_channel'] ?? '')
                    : ''
            )
        )
        : '';
    $successMessage = (
        $message !== '' &&
        $message !== 'Verification failed. Please try again.'
    ) ? $message : 'Login Successfully !!!!';
    $loginUpstream = $gateway['ok']
        ? krepling_extract_smart_identifier_login_upstream($body)
        : null;
    $shopperBootstrap = null;

    if (function_exists('krepling_debug_log')) {
        // TODO: remove temporary OTP verify raw response logging after session-token exchange is verified.
        krepling_debug_log('smartIdentifier otp_verify_response_raw', array(
            'gateway_ok' => !empty($gateway['ok']),
            'status_code' => isset($gateway['status_code']) ? (int) $gateway['status_code'] : 0,
            'message' => isset($gateway['message']) ? (string) $gateway['message'] : '',
            'last_used_channel' => $lastUsedChannel,
            'body_keys' => is_array($body) ? array_keys($body) : array(),
            'has_data_wrapper' => isset($body['data']) && is_array($body['data']),
        ));
        krepling_debug_log('smartIdentifier otp_verify_login_upstream', array(
            'has_login_upstream' => is_array($loginUpstream) && !empty($loginUpstream),
            'body_keys' => is_array($body) ? array_keys($body) : array(),
            'upstream_keys' => is_array($loginUpstream) ? array_keys($loginUpstream) : array(),
            'temporary_password_present_outer' => (
                !empty($body['temporaryPassword']) ||
                !empty($body['TemporaryPassword']) ||
                !empty($body['temproryPassword']) ||
                !empty($body['TemproryPassword'])
            ),
            'temporary_password_present_upstream' => (
                is_array($loginUpstream) &&
                function_exists('krepling_extract_authenticated_user_secret_from_service') &&
                trim((string) krepling_extract_authenticated_user_secret_from_service($loginUpstream)) !== ''
            ),
            'token_present_upstream' => (
                is_array($loginUpstream) &&
                function_exists('krepling_extract_authenticated_session_token_from_service') &&
                trim((string) krepling_extract_authenticated_session_token_from_service($loginUpstream)) !== ''
            ),
            'user_detail_present_upstream' => is_array($loginUpstream) && !empty($loginUpstream['user_detail']) && is_array($loginUpstream['user_detail']),
        ));
    }

    if ($lastUsedChannel !== '') {
        $state['channel'] = $lastUsedChannel;
        $state['selected_channel'] = $lastUsedChannel;
        $state['last_used_channel'] = $lastUsedChannel;
        $state['masked_destination'] = krepling_resolve_smart_identifier_state_masked_destination($state);
    }

    if (
        !$loginUpstream &&
        $gateway['ok'] &&
        (
            !empty($body['token']) ||
            (isset($body['data']) && is_array($body['data']) && !empty($body['data']['token']))
        )
    ) {
        $shopperBootstrap = krepling_bootstrap_smart_identifier_session_from_shopper_token(
            $state,
            $body,
            $browserName
        );

        if (function_exists('krepling_debug_log')) {
            // TODO: remove temporary shopper-OTP bootstrap debug logging after shopper OTP session bootstrap is stable.
            krepling_debug_log('smartIdentifier otp_verify_shopper_bootstrap', $shopperBootstrap);
        }

        if (!empty($shopperBootstrap['ok'])) {
            if (
                function_exists('krepling_refresh_authenticated_user_detail_state') &&
                function_exists('krepling_new_legacy_checkout_authenticated_session_context')
            ) {
                $sessionAuthContext = krepling_new_legacy_checkout_authenticated_session_context();

                if (!empty($sessionAuthContext)) {
                    krepling_refresh_authenticated_user_detail_state($sessionAuthContext);
                }
            }

            $sessionUserDetail = krepling_wc_session_user_detail();
            $sessionPaymentMethodSummary = array();
            if (
                is_object($sessionUserDetail) &&
                isset($sessionUserDetail->paymentMethodVM) &&
                is_array($sessionUserDetail->paymentMethodVM)
            ) {
                foreach ($sessionUserDetail->paymentMethodVM as $paymentMethod) {
                    if (!is_object($paymentMethod)) {
                        continue;
                    }

                    $sessionPaymentMethodSummary[] = array(
                        'card_id' => isset($paymentMethod->cardId) ? sanitize_text_field((string) $paymentMethod->cardId) : '',
                        'card_type' => isset($paymentMethod->cardType) ? sanitize_key((string) $paymentMethod->cardType) : '',
                        'masked_card_number' => isset($paymentMethod->maskedCardNumber) ? sanitize_text_field((string) $paymentMethod->maskedCardNumber) : '',
                        'card_token_present' => !empty($paymentMethod->cardToken),
                    );
                }
            }
            krepling_temporary_otp_gateway_debug_log('verify_session_summary', array(
                'login_email' => krepling_wc_session_login_email(),
                'token_present' => trim((string) krepling_wc_session_get('token_info', '')) !== '',
                'token_info_source' => trim((string) krepling_wc_session_get('token_info_source', '')),
                'temporary_password_present' => false,
                'shopper_token_present' => function_exists('krepling_wc_session_shopper_token') && krepling_wc_session_shopper_token() !== '',
                'user_detail_present' => is_object($sessionUserDetail),
                'user_id' => (
                    is_object($sessionUserDetail) &&
                    isset($sessionUserDetail->userVM) &&
                    is_object($sessionUserDetail->userVM) &&
                    !empty($sessionUserDetail->userVM->userId)
                ) ? absint($sessionUserDetail->userVM->userId) : 0,
                'payment_method_summary' => $sessionPaymentMethodSummary,
            ));

            krepling_wc_session_set('krepling_verified_smart_identifier', $state);
            if (function_exists('krepling_wc_session_commit')) {
                krepling_wc_session_commit();
            }

            try {
                krepling_sync_authenticated_channel_preference(
                    isset($state['selected_channel']) ? (string) $state['selected_channel'] : (string) ($state['channel'] ?? ''),
                    krepling_wc_session_user_detail()
                );
            } catch (Exception $exception) {
                krepling_log_debug_message(
                    '[krepling-smart-identifier] Unable to sync channel preference: ' . $exception->getMessage()
                );
            }

            return array_filter(array(
                'status' => 1,
                'message' => $successMessage,
                'authenticated' => true,
                'login_email' => krepling_wc_session_login_email(),
            ) + krepling_smart_identifier_response_fields_from_state($state), static function ($value) {
                if (is_array($value)) {
                    return !empty($value);
                }

                return $value !== '';
            });
        }
    }

    if ($loginUpstream) {
        $fallbackEmail = ('email' === ($state['type'] ?? ''))
            ? (string) ($state['normalized'] ?? '')
            : '';
        $temporaryPassword = function_exists('krepling_extract_authenticated_user_secret_from_service')
            ? trim((string) krepling_extract_authenticated_user_secret_from_service($loginUpstream))
            : '';
        $sessionCreated = krepling_store_authenticated_user_session_from_service(
            $loginUpstream,
            sanitize_text_field((string) $browserName),
            (string) krepling_wc_session_get('current_deviceLocation', ''),
            $fallbackEmail,
            array(
                'skip_account_login_exchange' => $temporaryPassword === '',
                'store_shopper_token' => true,
            )
        );

        if (!$sessionCreated) {
            return array(
                'status' => 502,
                'message' => 'We verified your code but could not create your checkout session.',
            );
        }

        if (
            function_exists('krepling_refresh_authenticated_user_detail_state') &&
            function_exists('krepling_new_legacy_checkout_authenticated_session_context')
        ) {
            $sessionAuthContext = krepling_new_legacy_checkout_authenticated_session_context();

            if (!empty($sessionAuthContext)) {
                krepling_refresh_authenticated_user_detail_state($sessionAuthContext);
            }
        }

        $sessionUserDetail = krepling_wc_session_user_detail();
        $sessionPaymentMethodSummary = array();
        if (
            is_object($sessionUserDetail) &&
            isset($sessionUserDetail->paymentMethodVM) &&
            is_array($sessionUserDetail->paymentMethodVM)
        ) {
            foreach ($sessionUserDetail->paymentMethodVM as $paymentMethod) {
                if (!is_object($paymentMethod)) {
                    continue;
                }

                $sessionPaymentMethodSummary[] = array(
                    'card_id' => isset($paymentMethod->cardId) ? sanitize_text_field((string) $paymentMethod->cardId) : '',
                    'card_type' => isset($paymentMethod->cardType) ? sanitize_key((string) $paymentMethod->cardType) : '',
                    'masked_card_number' => isset($paymentMethod->maskedCardNumber) ? sanitize_text_field((string) $paymentMethod->maskedCardNumber) : '',
                    'card_token_present' => !empty($paymentMethod->cardToken),
                );
            }
        }
        krepling_temporary_otp_gateway_debug_log('verify_session_summary', array(
            'login_email' => krepling_wc_session_login_email(),
            'token_present' => trim((string) krepling_wc_session_get('token_info', '')) !== '',
            'token_info_source' => trim((string) krepling_wc_session_get('token_info_source', '')),
            'temporary_password_present' => $temporaryPassword !== '',
            'shopper_token_present' => function_exists('krepling_wc_session_shopper_token') && krepling_wc_session_shopper_token() !== '',
            'user_detail_present' => is_object($sessionUserDetail),
            'user_id' => (
                is_object($sessionUserDetail) &&
                isset($sessionUserDetail->userVM) &&
                is_object($sessionUserDetail->userVM) &&
                !empty($sessionUserDetail->userVM->userId)
            ) ? absint($sessionUserDetail->userVM->userId) : 0,
            'payment_method_summary' => $sessionPaymentMethodSummary,
        ));

        krepling_wc_session_set('krepling_verified_smart_identifier', $state);
        if (function_exists('krepling_wc_session_commit')) {
            krepling_wc_session_commit();
        }

        try {
            krepling_sync_authenticated_channel_preference(
                isset($state['selected_channel']) ? (string) $state['selected_channel'] : (string) ($state['channel'] ?? ''),
                krepling_wc_session_user_detail()
            );
        } catch (Exception $exception) {
            krepling_log_debug_message(
                '[krepling-smart-identifier] Unable to sync channel preference: ' . $exception->getMessage()
            );
        }

        return array_filter(array(
            'status' => 1,
            'message' => $successMessage,
            'authenticated' => true,
            'login_email' => krepling_wc_session_login_email(),
        ) + krepling_smart_identifier_response_fields_from_state($state), static function ($value) {
            if (is_array($value)) {
                return !empty($value);
            }

            return $value !== '';
        });
    }

    if (
        is_array($shopperBootstrap) &&
        !$shopperBootstrap['ok'] &&
        $gateway['ok']
    ) {
        return array(
            'status' => isset($shopperBootstrap['status']) ? (int) $shopperBootstrap['status'] : 502,
            'message' => !empty($shopperBootstrap['message'])
                ? (string) $shopperBootstrap['message']
                : 'We verified your code but could not create your checkout session.',
        );
    }

    $isValid = !empty($body['valid']);

    if ($gateway['ok'] && $isValid) {
        krepling_wc_session_set('krepling_verified_smart_identifier', $state);

        return array_filter(array(
            'status' => 1,
            'message' => $message !== '' ? $message : 'Identifier verified.',
        ) + krepling_smart_identifier_response_fields_from_state($state), static function ($value) {
            if (is_array($value)) {
                return !empty($value);
            }

            return $value !== '';
        });
    }

    if (
        $gateway['ok'] &&
        (
            (array_key_exists('ok', $body) && empty($body['ok'])) ||
            (isset($body['status_code']) && (int) $body['status_code'] >= 400)
        )
    ) {
        return array(
            'status' => krepling_is_expired_otp_message($message) ? 3 : 2,
            'message' => $message !== '' ? $message : 'That verification code is incorrect.',
        );
    }

    return array(
        'status' => krepling_is_expired_otp_message($message) ? 3 : 2,
        'message' => $message !== '' ? $message : 'That verification code is incorrect.',
    );
}

function krepling_require_checkout_authentication($extra = [])
{
    $allowMissingUserId = !empty($extra['allow_missing_user_id']);
    $requireShopperToken = !empty($extra['require_shopper_token']);
    $userDetail = krepling_wc_session_user_detail();
    $token = (string) krepling_wc_session_get('token_info', '');
    $shopperToken = function_exists('krepling_wc_session_shopper_token')
        ? krepling_wc_session_shopper_token()
        : '';
    $loginEmail = krepling_wc_session_login_email();
    $sessionUserId = function_exists('krepling_wc_session_user_id')
        ? absint(krepling_wc_session_user_id())
        : 0;
    $postPaymentMarker = function_exists('krepling_wc_session_get')
        ? krepling_wc_session_get('krepling_post_payment_ephemeral_auth', [])
        : [];
    $postPaymentMarker = is_array($postPaymentMarker) ? $postPaymentMarker : [];
    $customerId = function_exists('krepling_authenticated_customer_id_from_user_detail')
        ? krepling_authenticated_customer_id_from_user_detail($userDetail, $postPaymentMarker)
        : sanitize_text_field((string) ($postPaymentMarker['customer_id'] ?? ''));
    $nativeUserId = function_exists('krepling_authenticated_native_user_id_from_user_detail')
        ? krepling_authenticated_native_user_id_from_user_detail($userDetail, $postPaymentMarker)
        : sanitize_text_field((string) ($postPaymentMarker['native_user_id'] ?? ''));

    if (
        is_object($userDetail) &&
        ($sessionUserId > 0 || $nativeUserId !== '' || $customerId !== '')
    ) {
        if (!isset($userDetail->userVM) || !is_object($userDetail->userVM)) {
            $userDetail->userVM = (object) array();
        }

        if ($sessionUserId > 0 && empty($userDetail->userVM->userId)) {
            $userDetail->userVM->userId = $sessionUserId;
        } elseif ($nativeUserId !== '' && empty($userDetail->userVM->userId)) {
            $userDetail->userVM->userId = $nativeUserId;
        }

        if ($customerId !== '' && empty($userDetail->userVM->customerId)) {
            $userDetail->userVM->customerId = $customerId;
        }
    }

    if (function_exists('krepling_debug_log')) {
        // TODO: remove temporary checkout authentication-session debug logging after saved-card session expiry is resolved.
        krepling_debug_log('checkout_authentication_state', [
            'token_present' => $token !== '',
            'token_length' => strlen($token),
            'shopper_token_present' => $shopperToken !== '',
            'shopper_token_length' => strlen($shopperToken),
            'login_email' => (string) $loginEmail,
            'user_detail_present' => is_object($userDetail),
            'user_detail_has_user_vm' => is_object($userDetail) && isset($userDetail->userVM) && is_object($userDetail->userVM),
            'session_user_id' => $sessionUserId,
            'native_user_id_present' => $nativeUserId !== '',
            'customer_id_present' => $customerId !== '',
            'allow_missing_user_id' => $allowMissingUserId,
            'require_shopper_token' => $requireShopperToken,
            'extra' => is_array($extra) ? $extra : [],
        ]);
    }

    if (
        $requireShopperToken &&
        $shopperToken === '' &&
        $token !== '' &&
        $loginEmail !== '' &&
        function_exists('krepling_try_reauthenticate_checkout_auth')
    ) {
        $reauthAttempt = krepling_try_reauthenticate_checkout_auth([
            'token' => $token,
            'login_email' => $loginEmail,
            'user_detail' => $userDetail,
            'user_id' => $sessionUserId,
        ], 'shopper_token_refresh');

        $userDetail = krepling_wc_session_user_detail();
        $token = (string) krepling_wc_session_get('token_info', $token);
        $shopperToken = function_exists('krepling_wc_session_shopper_token')
            ? krepling_wc_session_shopper_token()
            : $shopperToken;
        $loginEmail = krepling_wc_session_login_email() ?: $loginEmail;
        $sessionUserId = function_exists('krepling_wc_session_user_id')
            ? absint(krepling_wc_session_user_id())
            : $sessionUserId;
        $customerId = function_exists('krepling_authenticated_customer_id_from_user_detail')
            ? krepling_authenticated_customer_id_from_user_detail($userDetail, $postPaymentMarker)
            : sanitize_text_field((string) ($postPaymentMarker['customer_id'] ?? ''));
        $nativeUserId = function_exists('krepling_authenticated_native_user_id_from_user_detail')
            ? krepling_authenticated_native_user_id_from_user_detail($userDetail, $postPaymentMarker)
            : sanitize_text_field((string) ($postPaymentMarker['native_user_id'] ?? ''));

        if (function_exists('krepling_debug_log')) {
            // TODO: remove temporary shopper-token refresh logging after shopper-token session handling is stable.
            krepling_debug_log('checkout_authentication_shopper_token_refresh', [
                'reauth_ok' => is_array($reauthAttempt) ? !empty($reauthAttempt['ok']) : false,
                'shopper_token_present' => $shopperToken !== '',
                'shopper_token_length' => strlen($shopperToken),
                'token_length' => strlen($token),
                'session_user_id' => $sessionUserId,
                'native_user_id_present' => $nativeUserId !== '',
                'customer_id_present' => $customerId !== '',
            ]);
        }
    }

    if (
        $sessionUserId <= 0 &&
        $token !== '' &&
        $loginEmail !== '' &&
        is_object($userDetail) &&
        function_exists('krepling_refresh_authenticated_user_detail_state') &&
        function_exists('krepling_wc_session_user_id') &&
        function_exists('krepling_wc_session_user_detail')
    ) {
        if (function_exists('krepling_debug_log')) {
            // TODO: remove temporary checkout authentication-session repair logging after saved-card session expiry is resolved.
            krepling_debug_log('checkout_authentication_repair_attempt', [
                'login_email' => $loginEmail,
                'token_length' => strlen($token),
            ]);
        }

        $repairSucceeded = krepling_refresh_authenticated_user_detail_state([
            'token' => $token,
            'login_email' => $loginEmail,
            'user_detail' => $userDetail,
            'user_id' => 0,
        ]);

        $userDetail = krepling_wc_session_user_detail();
        $sessionUserId = absint(krepling_wc_session_user_id());
        $customerId = function_exists('krepling_authenticated_customer_id_from_user_detail')
            ? krepling_authenticated_customer_id_from_user_detail($userDetail, $postPaymentMarker)
            : sanitize_text_field((string) ($postPaymentMarker['customer_id'] ?? ''));
        $nativeUserId = function_exists('krepling_authenticated_native_user_id_from_user_detail')
            ? krepling_authenticated_native_user_id_from_user_detail($userDetail, $postPaymentMarker)
            : sanitize_text_field((string) ($postPaymentMarker['native_user_id'] ?? ''));

        if (
            is_object($userDetail) &&
            ($sessionUserId > 0 || $nativeUserId !== '' || $customerId !== '')
        ) {
            if (!isset($userDetail->userVM) || !is_object($userDetail->userVM)) {
                $userDetail->userVM = (object) array();
            }

            if ($sessionUserId > 0 && empty($userDetail->userVM->userId)) {
                $userDetail->userVM->userId = $sessionUserId;
            } elseif ($nativeUserId !== '' && empty($userDetail->userVM->userId)) {
                $userDetail->userVM->userId = $nativeUserId;
            }

            if ($customerId !== '' && empty($userDetail->userVM->customerId)) {
                $userDetail->userVM->customerId = $customerId;
            }
        }

        if (function_exists('krepling_debug_log')) {
            // TODO: remove temporary checkout authentication-session repair logging after saved-card session expiry is resolved.
            krepling_debug_log('checkout_authentication_repair_result', [
                'repair_succeeded' => (bool) $repairSucceeded,
                'session_user_id' => $sessionUserId,
                'native_user_id_present' => $nativeUserId !== '',
                'customer_id_present' => $customerId !== '',
                'user_detail_present' => is_object($userDetail),
                'user_detail_has_user_vm' => is_object($userDetail) && isset($userDetail->userVM) && is_object($userDetail->userVM),
            ]);
        }
    }

    if (
        (
            empty($token) ||
            empty($loginEmail) ||
            !is_object($userDetail) ||
            (!$allowMissingUserId && $sessionUserId <= 0 && $nativeUserId === '' && $customerId === '')
        ) &&
        function_exists('krepling_wc_session_get') &&
        function_exists('krepling_new_legacy_checkout_restore_signup_session_from_marker')
    ) {
        $canRestoreFromMarker = (
            !empty($postPaymentMarker['session_token']) &&
            is_email((string) ($postPaymentMarker['login_email'] ?? ''))
        );

        if ($canRestoreFromMarker) {
            if (function_exists('krepling_debug_log')) {
                // TODO: remove temporary post-payment marker restore logging after thank-you phone auth is stable.
                krepling_debug_log('checkout_authentication_marker_restore_attempt', [
                    'context' => sanitize_key((string) ($extra['context'] ?? '')),
                    'login_email' => sanitize_email((string) ($postPaymentMarker['login_email'] ?? '')),
                    'token_present' => !empty($postPaymentMarker['session_token']),
                    'order_id' => absint($postPaymentMarker['order_id'] ?? 0),
                ]);
            }

            $restoreResult = krepling_new_legacy_checkout_restore_signup_session_from_marker(
                $postPaymentMarker,
                'checkout_authentication'
            );

            if (
                !empty($postPaymentMarker['verified_identifier_state']) &&
                is_array($postPaymentMarker['verified_identifier_state']) &&
                function_exists('krepling_wc_session_set')
            ) {
                krepling_wc_session_set(
                    'krepling_verified_smart_identifier',
                    $postPaymentMarker['verified_identifier_state']
                );
                if (function_exists('krepling_wc_session_commit')) {
                    krepling_wc_session_commit();
                }
            }

            $userDetail = krepling_wc_session_user_detail();
            $token = (string) krepling_wc_session_get('token_info', $token);
            $shopperToken = function_exists('krepling_wc_session_shopper_token')
                ? krepling_wc_session_shopper_token()
                : $shopperToken;
            $loginEmail = krepling_wc_session_login_email() ?: $loginEmail;
            $sessionUserId = function_exists('krepling_wc_session_user_id')
                ? absint(krepling_wc_session_user_id())
                : $sessionUserId;
            $customerId = function_exists('krepling_authenticated_customer_id_from_user_detail')
                ? krepling_authenticated_customer_id_from_user_detail($userDetail, $postPaymentMarker)
                : sanitize_text_field((string) ($postPaymentMarker['customer_id'] ?? ''));
            $nativeUserId = function_exists('krepling_authenticated_native_user_id_from_user_detail')
                ? krepling_authenticated_native_user_id_from_user_detail($userDetail, $postPaymentMarker)
                : sanitize_text_field((string) ($postPaymentMarker['native_user_id'] ?? ''));

            if (
                is_object($userDetail) &&
                ($sessionUserId > 0 || $nativeUserId !== '' || $customerId !== '')
            ) {
                if (!isset($userDetail->userVM) || !is_object($userDetail->userVM)) {
                    $userDetail->userVM = (object) array();
                }

                if ($sessionUserId > 0 && empty($userDetail->userVM->userId)) {
                    $userDetail->userVM->userId = $sessionUserId;
                } elseif ($nativeUserId !== '' && empty($userDetail->userVM->userId)) {
                    $userDetail->userVM->userId = $nativeUserId;
                }

                if ($customerId !== '' && empty($userDetail->userVM->customerId)) {
                    $userDetail->userVM->customerId = $customerId;
                }
            }

            if (function_exists('krepling_debug_log')) {
                // TODO: remove temporary post-payment marker restore logging after thank-you phone auth is stable.
                krepling_debug_log('checkout_authentication_marker_restore_result', [
                    'context' => sanitize_key((string) ($extra['context'] ?? '')),
                    'status' => is_array($restoreResult) ? (string) ($restoreResult['status'] ?? '') : '',
                    'method' => is_array($restoreResult) ? (string) ($restoreResult['method'] ?? '') : '',
                    'token_present' => $token !== '',
                    'shopper_token_present' => $shopperToken !== '',
                    'login_email' => (string) $loginEmail,
                    'user_detail_present' => is_object($userDetail),
                    'user_detail_has_user_vm' => is_object($userDetail) && isset($userDetail->userVM) && is_object($userDetail->userVM),
                    'session_user_id' => $sessionUserId,
                    'native_user_id_present' => $nativeUserId !== '',
                    'customer_id_present' => $customerId !== '',
                ]);
            }
        }
    }

    if (
        empty($token) ||
        empty($loginEmail) ||
        !is_object($userDetail) ||
        (!$allowMissingUserId && $sessionUserId <= 0 && $nativeUserId === '' && $customerId === '')
    ) {
        if (function_exists('krepling_debug_log')) {
            // TODO: remove temporary checkout authentication-session debug logging after saved-card session expiry is resolved.
            krepling_debug_log('checkout_authentication_missing', [
                'missing_token' => empty($token),
                'missing_login_email' => empty($loginEmail),
                'missing_user_detail' => !is_object($userDetail),
                'missing_user_id' => !$allowMissingUserId && $sessionUserId <= 0 && $nativeUserId === '' && $customerId === '',
                'allow_missing_user_id' => $allowMissingUserId,
                'user_detail_type' => is_object($userDetail) ? get_class($userDetail) : gettype($userDetail),
                'extra' => is_array($extra) ? $extra : [],
            ]);
        }

        krepling_validation_error('Your session has expired. Please sign in again.', $extra, 401);
    }

    return [
        'token' => $token,
        'shopper_token' => $shopperToken,
        'login_email' => $loginEmail,
        'user_detail' => $userDetail,
        'user_id' => $sessionUserId,
        'native_user_id' => $nativeUserId,
        'customer_id' => $customerId,
    ];
}

function krepling_refresh_authenticated_user_detail_state($auth = null)
{
    if (!is_array($auth)) {
        $auth = krepling_require_checkout_authentication();
    }

    $upstream = krepling_service_private_upstream(
        '/account/user-details',
        array(
            'Email' => $auth['login_email'],
            'UserToken' => $auth['token'],
        )
    );

    if (function_exists('krepling_debug_log')) {
        $upstreamUserId = 0;
        if (
            function_exists('krepling_extract_authenticated_user_id_from_service') &&
            !empty($upstream['user_detail']) &&
            is_array($upstream['user_detail'])
        ) {
            $upstreamUserId = krepling_extract_authenticated_user_id_from_service([
                'user_detail' => $upstream['user_detail'],
            ]);
        }

        // TODO: remove temporary checkout user-details refresh logging after saved-card session expiry is resolved.
        krepling_debug_log('checkout_user_detail_refresh_response', [
            'login_email' => (string) ($auth['login_email'] ?? ''),
            'status' => isset($upstream['status']) ? (int) $upstream['status'] : 0,
            'has_user_detail' => !empty($upstream['user_detail']),
            'upstream_keys' => is_array($upstream) ? array_keys($upstream) : [],
            'upstream_user_id' => $upstreamUserId,
        ]);
    }

    if (
        !isset($upstream['status']) ||
        (int) $upstream['status'] !== 200 ||
        empty($upstream['user_detail'])
    ) {
        return false;
    }

    $normalizationSources = array();

    if (isset($auth['user_detail'])) {
        $normalizationSources[] = $auth['user_detail'];
    }

    if (function_exists('krepling_wc_session_user_detail')) {
        $currentSessionUserDetail = krepling_wc_session_user_detail();
        if (is_object($currentSessionUserDetail)) {
            $normalizationSources[] = $currentSessionUserDetail;
        }
    }

    $recentAttachedMethodsSource = krepling_recent_post_payment_attached_payment_methods_source(
        isset($auth['login_email']) ? (string) $auth['login_email'] : ''
    );
    if (!empty($recentAttachedMethodsSource)) {
        $normalizationSources[] = $recentAttachedMethodsSource;
    }
    $shopperToken = '';
    if (!empty($auth['shopper_token'])) {
        $shopperToken = trim((string) $auth['shopper_token']);
    } elseif (function_exists('krepling_wc_session_shopper_token')) {
        $shopperToken = trim((string) krepling_wc_session_shopper_token());
    }
    $shopperProfileSource = $shopperToken !== ''
        ? krepling_gateway_shopper_profile_source(
            $shopperToken,
            isset($auth['login_email']) ? (string) $auth['login_email'] : ''
        )
        : [];
    if (!empty($shopperProfileSource)) {
        $normalizationSources[] = $shopperProfileSource;
    }
    $shopperCardsSource = $shopperToken !== ''
        ? krepling_gateway_shopper_cards_source($shopperToken)
        : [];
    if (!empty($shopperCardsSource)) {
        $normalizationSources[] = $shopperCardsSource;
    }
    $shopperAddressesSource = $shopperToken !== ''
        ? krepling_gateway_shopper_addresses_source($shopperToken)
        : [];
    if (!empty($shopperAddressesSource)) {
        $normalizationSources[] = $shopperAddressesSource;
    }
    $recentAttachedAddressesSource = krepling_recent_post_payment_attached_addresses_source(
        isset($auth['login_email']) ? (string) $auth['login_email'] : ''
    );
    if (!empty($recentAttachedAddressesSource)) {
        $normalizationSources[] = $recentAttachedAddressesSource;
    }

    $normalizedUserDetail = function_exists('krepling_normalize_authenticated_user_detail_payload')
        ? krepling_normalize_authenticated_user_detail_payload($upstream['user_detail'], $normalizationSources)
        : $upstream['user_detail'];

    if (
        !empty($shopperAddressesSource['user_detail']['userVM']['checkoutAddress']) &&
        is_array($shopperAddressesSource['user_detail']['userVM']['checkoutAddress'])
    ) {
        $normalizedCheckoutAddresses = (
            isset($normalizedUserDetail['userVM']) &&
            is_array($normalizedUserDetail['userVM']) &&
            isset($normalizedUserDetail['userVM']['checkoutAddress']) &&
            is_array($normalizedUserDetail['userVM']['checkoutAddress'])
        ) ? $normalizedUserDetail['userVM']['checkoutAddress'] : [];

        if (!isset($normalizedUserDetail['userVM']) || !is_array($normalizedUserDetail['userVM'])) {
            $normalizedUserDetail['userVM'] = array();
        }

        $normalizedUserDetail['userVM']['checkoutAddress'] = krepling_apply_authoritative_checkout_addresses(
            $shopperAddressesSource['user_detail']['userVM']['checkoutAddress'],
            $normalizedCheckoutAddresses
        );
    }

    if (
        is_array($normalizedUserDetail) &&
        !empty($auth['user_id']) &&
        (
            empty($normalizedUserDetail['userVM']) ||
            !is_array($normalizedUserDetail['userVM']) ||
            empty($normalizedUserDetail['userVM']['userId'])
        )
    ) {
        if (!isset($normalizedUserDetail['userVM']) || !is_array($normalizedUserDetail['userVM'])) {
            $normalizedUserDetail['userVM'] = array();
        }

        $normalizedUserDetail['userVM']['userId'] = absint($auth['user_id']);
    }

    if (function_exists('krepling_debug_log')) {
        $normalizedUserId = 0;
        if (
            is_array($normalizedUserDetail) &&
            function_exists('krepling_new_legacy_checkout_extract_user_id_from_payload')
        ) {
            $normalizedUserId = krepling_new_legacy_checkout_extract_user_id_from_payload($normalizedUserDetail);
        }

        // TODO: remove temporary checkout user-details refresh logging after saved-card session expiry is resolved.
        krepling_debug_log('checkout_user_detail_refresh_normalized', [
            'login_email' => (string) ($auth['login_email'] ?? ''),
            'normalized_user_id' => $normalizedUserId,
            'has_payment_methods' => !empty($normalizedUserDetail['paymentMethodVM']) && is_array($normalizedUserDetail['paymentMethodVM']),
            'has_checkout_addresses' => !empty($normalizedUserDetail['userVM']['checkoutAddress']) && is_array($normalizedUserDetail['userVM']['checkoutAddress']),
        ]);
    }

    $refreshedShopperToken = krepling_extract_authenticated_shopper_token_from_service($upstream);
    if ($refreshedShopperToken === '' && is_array($normalizedUserDetail)) {
        $refreshedShopperToken = krepling_extract_authenticated_shopper_token_from_service(array(
            'user_detail' => $normalizedUserDetail,
        ));
    }

    if ($refreshedShopperToken !== '') {
        krepling_wc_session_set('shopper_token', $refreshedShopperToken);
    }

    $userDetailObject = json_decode(wp_json_encode($normalizedUserDetail));

    if (!$userDetailObject) {
        return false;
    }

    krepling_store_user_detail_state($userDetailObject);
    return true;
}

function krepling_find_checkout_address($userDetail, $addressId)
{
    if (
        !is_object($userDetail) ||
        !isset($userDetail->userVM) ||
        !is_object($userDetail->userVM) ||
        empty($userDetail->userVM->checkoutAddress) ||
        !is_array($userDetail->userVM->checkoutAddress)
    ) {
        return null;
    }

    foreach ($userDetail->userVM->checkoutAddress as $address) {
        if (isset($address->id) && absint($address->id) === absint($addressId)) {
            return $address;
        }
    }

    return null;
}

function krepling_find_payment_method($userDetail, $cardId)
{
    if (
        !is_object($userDetail) ||
        !isset($userDetail->paymentMethodVM) ||
        empty($userDetail->paymentMethodVM) ||
        !is_array($userDetail->paymentMethodVM)
    ) {
        return null;
    }

    foreach ($userDetail->paymentMethodVM as $paymentMethod) {
        if (isset($paymentMethod->cardId) && (string) $paymentMethod->cardId === (string) $cardId) {
            return $paymentMethod;
        }
    }

    return null;
}

function krepling_normalize_address_payload($streetAddress1, $streetAddress2, $city, $state, $country, $zipCode)
{
    return [
        'streetAddress1' => trim(sanitize_text_field((string) $streetAddress1)),
        'streetAddress2' => trim(sanitize_text_field((string) $streetAddress2)),
        'city' => trim(sanitize_text_field((string) $city)),
        'state' => trim(sanitize_text_field((string) $state)),
        'country' => strtoupper(trim(sanitize_text_field((string) $country))),
        'zipCode' => trim(sanitize_text_field((string) $zipCode)),
    ];
}

function krepling_copy_billing_address_from_shipping($shippingAddress)
{
    return [
        'streetAddress1' => $shippingAddress['streetAddress1'],
        'streetAddress2' => $shippingAddress['streetAddress2'],
        'city' => $shippingAddress['city'],
        'state' => $shippingAddress['state'],
        'country' => $shippingAddress['country'],
        'zipCode' => $shippingAddress['zipCode'],
    ];
}

function krepling_wc_customer_address_payload($type = 'shipping')
{
    $type = strtolower((string) $type) === 'billing' ? 'billing' : 'shipping';
    $country = $type === 'billing'
        ? WC()->customer->get_billing_country()
        : WC()->customer->get_shipping_country();
    $state = $type === 'billing'
        ? WC()->customer->get_billing_state()
        : WC()->customer->get_shipping_state();

    return krepling_normalize_address_payload(
        $type === 'billing' ? WC()->customer->get_billing_address_1() : WC()->customer->get_shipping_address_1(),
        $type === 'billing' ? WC()->customer->get_billing_address_2() : WC()->customer->get_shipping_address_2(),
        $type === 'billing' ? WC()->customer->get_billing_city() : WC()->customer->get_shipping_city(),
        getStateName($country, $state),
        $country,
        $type === 'billing' ? WC()->customer->get_billing_postcode() : WC()->customer->get_shipping_postcode()
    );
}

function krepling_require_checkout_address_by_id($userDetail, $addressId, $message, $extra = [])
{
    $addressId = absint($addressId);
    if ($addressId < 1) {
        krepling_validation_error($message, $extra);
    }

    $address = krepling_find_checkout_address($userDetail, $addressId);
    if (!$address) {
        krepling_validation_error($message, $extra, 403);
    }

    return $address;
}

function krepling_require_payment_method_by_id($userDetail, $cardId, $message, $extra = [])
{
    $cardId = trim((string) $cardId);
    if ($cardId === '') {
        krepling_validation_error($message, $extra);
    }

    $paymentMethod = krepling_find_payment_method($userDetail, $cardId);
    if (!$paymentMethod) {
        krepling_validation_error($message, $extra, 403);
    }

    return $paymentMethod;
}

function krepling_current_cart_amounts()
{
    $cartTotal = '0.00';
    $cartShipping = '0.00';
    $cartSubtotal = '0.00';
    $cartTax = '0.00';
    $cartDiscount = '0.00';

    if (function_exists('WC')) {
        $wc = WC();
        if ($wc && isset($wc->cart) && $wc->cart) {
            $cartTotal = number_format((float) $wc->cart->total, 2, '.', '');
            $cartShipping = number_format((float) $wc->cart->shipping_total, 2, '.', '');
            $cartSubtotal = number_format((float) $wc->cart->subtotal, 2, '.', '');
            $cartTax = number_format((float) $wc->cart->total_tax, 2, '.', '');
            $cartDiscount = number_format((float) $wc->cart->get_cart_discount_total(), 2, '.', '');
        }
    }

    return [
        'total' => $cartTotal,
        'shipping' => $cartShipping,
        'subtotal' => $cartSubtotal,
        'tax' => $cartTax,
        'discount' => $cartDiscount,
    ];
}

function krepling_current_charge_currency($order = null)
{
    if ($order instanceof WC_Order) {
        $orderCurrency = strtoupper(trim((string) $order->get_currency()));
        if ($orderCurrency !== '') {
            return $orderCurrency;
        }
    }

    return strtoupper((string) get_woocommerce_currency());
}

function krepling_current_charge_amounts($order = null)
{
    if ($order instanceof WC_Order) {
        return [
            'total' => number_format((float) $order->get_total(), 2, '.', ''),
            'shipping' => number_format((float) $order->get_shipping_total(), 2, '.', ''),
            'subtotal' => number_format((float) $order->get_subtotal(), 2, '.', ''),
            'tax' => number_format((float) $order->get_total_tax(), 2, '.', ''),
            'discount' => number_format((float) $order->get_discount_total(), 2, '.', ''),
        ];
    }

    return krepling_current_cart_amounts();
}

function krepling_validate_browser_name($browserName, $extra = [])
{
    $browserName = trim((string) $browserName);

    if ($browserName === '') {
        krepling_validation_error('Unable to detect your browser. Please refresh and try again.', $extra);
    }

    return sanitize_text_field($browserName);
}

function krepling_log_body_should_redact($key)
{
    $key = strtolower((string) $key);

    foreach ([
        'token',
        'password',
        'secret',
        'card',
        'cvv',
        'cvc',
        'email',
        'phone',
        'address',
        'merchant',
        'postal',
        'postcode',
        'zip',
        'otp',
        'useragent',
        'loc',
        'org',
    ] as $sensitiveFragment) {
        if (strpos($key, $sensitiveFragment) !== false) {
            return true;
        }
    }

    return false;
}

function krepling_redact_log_value($value, $key = '')
{
    if (krepling_log_body_should_redact($key)) {
        return '[REDACTED]';
    }

    if (is_array($value)) {
        $redacted = [];
        foreach ($value as $childKey => $childValue) {
            $redacted[$childKey] = krepling_redact_log_value($childValue, (string) $childKey);
        }
        return $redacted;
    }

    if (is_object($value)) {
        $redacted = [];
        foreach (get_object_vars($value) as $childKey => $childValue) {
            $redacted[$childKey] = krepling_redact_log_value($childValue, (string) $childKey);
        }
        return $redacted;
    }

    return $value;
}

function krepling_redact_log_body($body)
{
    $decoded = json_decode((string) $body, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return '[non-json response omitted]';
    }

    return wp_json_encode(krepling_redact_log_value($decoded));
}

function krepling_log_api_response($prefix, $apiUrl, $statusCode, $body)
{
    if (!krepling_debug_enabled()) {
        return;
    }

    $message = $prefix . ' ' . $apiUrl . ' HTTP ' . $statusCode;

    if (krepling_debug_api_logs_enabled()) {
        $message .= ' BODY: ' . krepling_redact_log_body($body);
    }

    krepling_log_debug_message($message);
}
