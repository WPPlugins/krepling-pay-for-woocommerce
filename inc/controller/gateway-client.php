<?php
defined('ABSPATH') || exit;

function krepling_gateway_public_request($method, $path, array $payload = array())
{
    $base = krepling_gateway_api_base_url();

    if ($base === '') {
        return new WP_Error('krepling_missing_gateway_base', 'Krepling gateway base URL is not configured.');
    }

    $url = $base . '/' . ltrim($path, '/');
    $requestMethod = strtoupper((string) $method);
    $shouldLogOtpTraffic = krepling_is_temporary_otp_gateway_debug_path($path);

    if ($shouldLogOtpTraffic) {
        krepling_log_temporary_otp_gateway_request($requestMethod, $url, $payload);
    }

    $response = wp_remote_request(
        $url,
        array(
            'method'  => $requestMethod,
            'timeout' => 25,
            'headers' => array(
                'Accept'       => 'application/json',
                'Content-Type' => 'application/json',
            ),
            'body' => wp_json_encode($payload),
        )
    );

    if ($shouldLogOtpTraffic) {
        krepling_log_temporary_otp_gateway_response($requestMethod, $url, $response);
    }

    return krepling_normalize_transport_error($response, 'gateway ' . $requestMethod . ' /' . ltrim((string) $path, '/'));
}

function krepling_gateway_authenticated_request($method, $path, $bearerToken, array $payload = array())
{
    $base = krepling_gateway_api_base_url();
    $bearerToken = trim((string) $bearerToken);

    if ($base === '') {
        return new WP_Error('krepling_missing_gateway_base', 'Krepling gateway base URL is not configured.');
    }

    if ($bearerToken === '') {
        return new WP_Error('krepling_missing_gateway_token', 'Gateway shopper token is missing.');
    }

    $url = $base . '/' . ltrim($path, '/');
    $requestMethod = strtoupper((string) $method);
    $shouldLogOtpTraffic = krepling_is_temporary_otp_gateway_debug_path($path);

    if ($shouldLogOtpTraffic) {
        krepling_log_temporary_otp_gateway_request($requestMethod, $url, $payload);
    }

    $requestArgs = array(
        'method'  => $requestMethod,
        'timeout' => 25,
        'headers' => array(
            'Accept'       => 'application/json',
            'Content-Type' => 'application/json',
            'Authorization' => 'Bearer ' . $bearerToken,
        ),
    );

    if ($requestMethod !== 'GET') {
        $requestArgs['body'] = wp_json_encode($payload);
    }

    $response = wp_remote_request($url, $requestArgs);

    if ($shouldLogOtpTraffic) {
        krepling_log_temporary_otp_gateway_response($requestMethod, $url, $response);
    }

    return krepling_normalize_transport_error($response, 'gateway ' . $requestMethod . ' /' . ltrim((string) $path, '/'));
}

function krepling_gateway_parse_response($response, $defaultMessage = 'Gateway request failed.')
{
    if (is_wp_error($response)) {
        return array(
            'ok' => false,
            'status_code' => 502,
            'message' => $response->get_error_message(),
            'body' => array(),
        );
    }

    $statusCode = wp_remote_retrieve_response_code($response);
    $body = json_decode(wp_remote_retrieve_body($response), true);

    if (!is_array($body)) {
        $body = array();
    }

    return array(
        'ok' => $statusCode >= 200 && $statusCode < 300,
        'status_code' => $statusCode ?: 500,
        'message' => !empty($body['message']) ? (string) $body['message'] : (string) $defaultMessage,
        'body' => $body,
    );
}
