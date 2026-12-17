<?php
defined('ABSPATH') || exit;

require_once __DIR__ . '/inc/woo-maps-proxy.php';

function krepling_register_public_rest_routes()
{
    register_rest_route('krepling/v1', '/public-service-token', array(
        'methods'  => 'POST',
        'callback' => 'krepling_public_service_token_endpoint',
        'permission_callback' => 'krepling_woo_maps_verify_origin',
    ));

    register_rest_route('krepling/v1', '/hosted-fields-auth', array(
        'methods'  => 'POST',
        'callback' => 'krepling_hosted_fields_auth_endpoint',
        'permission_callback' => 'krepling_verify_public_service_token_request',
    ));
}
add_action('rest_api_init', 'krepling_register_public_rest_routes');

function krepling_verify_public_service_token_request(WP_REST_Request $request)
{
    if (strtoupper((string) $request->get_method()) !== 'POST') {
        return new WP_Error(
            'krepling_method_not_allowed',
            'Method not allowed.',
            array('status' => 405)
        );
    }

    $origin  = '';
    $referer = '';

    if (isset($_SERVER['HTTP_ORIGIN']) && !is_array($_SERVER['HTTP_ORIGIN'])) {
        $origin = trim(esc_url_raw(wp_unslash((string) $_SERVER['HTTP_ORIGIN'])));
    }

    if (isset($_SERVER['HTTP_REFERER']) && !is_array($_SERVER['HTTP_REFERER'])) {
        $referer = trim(esc_url_raw(wp_unslash((string) $_SERVER['HTTP_REFERER'])));
    }

    $home_url   = home_url();
    $home_host  = wp_parse_url($home_url, PHP_URL_HOST);
    $origin_host = $origin ? wp_parse_url($origin, PHP_URL_HOST) : '';
    $referer_host = $referer ? wp_parse_url($referer, PHP_URL_HOST) : '';

    $origin_ok  = !empty($origin_host) && !empty($home_host) && strtolower($origin_host) === strtolower($home_host);
    $referer_ok = !empty($referer_host) && !empty($home_host) && strtolower($referer_host) === strtolower($home_host);

    if (!$origin_ok && !$referer_ok) {
        return new WP_Error(
            'krepling_forbidden_origin',
            'Forbidden origin.',
            array('status' => 403)
        );
    }

    return true;
}

/**
 * Issue the existing Maps bearer with its same-origin destination.
 *
 * @param WP_REST_Request $request WordPress REST callback request.
 */
function krepling_public_service_token_endpoint( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$scope = krepling_woo_maps_store_scope();
	if ( null === $scope ) {
		return krepling_woo_maps_error( 403 );
	}

	$bundle = krepling_services_get_public_maps_token( false );
	if ( is_wp_error( $bundle ) ) {
		$error_data = (array) $bundle->get_error_data();
		$status     = (int) ( $error_data['status_code'] ?? 0 );
		return krepling_woo_maps_error( in_array( $status, array( 401, 403 ), true ) ? 403 : 502 );
	}

	$token      = (string) $bundle['token'];
	$expires_at = (int) $bundle['expires_at'];
	if ( krepling_woo_maps_store_scope() !== $scope ) {
		return krepling_woo_maps_error( 403 );
	}
	if ( ! krepling_woo_maps_bind_token( $token, $scope, $expires_at ) ) {
		return krepling_woo_maps_error( 503 );
	}

	return new WP_REST_Response(
		array(
			'token'      => $token,
			'expires_at' => $expires_at,
			'maps_base'  => add_query_arg( 'rest_route', '/krepling/v1/maps', home_url( '/' ) ),
		),
		200
	);
}

function krepling_hosted_fields_auth_endpoint(WP_REST_Request $request)
{
    // Krepling services issues a short-lived card-tokenize token for this
    // merchant; the store authenticates with its own Merchant Id / Secret Id and
    // never holds the gateway's signing key.
    $response = krepling_services_json_request('POST', '/auth/hosted-fields-token', array(), true);

    if (is_wp_error($response)) {
        return new WP_REST_Response(array(
            'status'  => 502,
            'message' => $response->get_error_message(),
        ), 502);
    }

    $status = (int) wp_remote_retrieve_response_code($response);
    $body   = json_decode((string) wp_remote_retrieve_body($response), true);
    $authorization = is_array($body) && isset($body['authorization']) ? (string) $body['authorization'] : '';

    if ($status !== 200 || $authorization === '') {
        return new WP_REST_Response(array(
            'status'  => 502,
            'message' => 'Unable to start secure card entry.',
        ), 502);
    }

    return new WP_REST_Response(array(
        'authorization' => $authorization,
    ), 200);
}
