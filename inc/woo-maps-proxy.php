<?php
/**
 * The store's same-origin transport for the two existing KMS Places operations.
 *
 * @package KreplingPay
 */

defined( 'ABSPATH' ) || exit;

const KREPLING_WOO_MAPS_MAX_BODY     = 8192;
const KREPLING_WOO_MAPS_MAX_RESPONSE = 65536;
const KREPLING_WOO_MAPS_TIMEOUT      = 25;
const KREPLING_WOO_MAPS_OPERATIONS   = array(
	'autocomplete'  => array( 'input', 'suggestions' ),
	'place-details' => array( 'place_id', 'place' ),
);

/**
 * Register the shopper's two local Places routes.
 */
function krepling_woo_maps_register_routes(): void {
	register_rest_route(
		'krepling/v1',
		'/maps/(?P<operation>autocomplete|place-details)',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'krepling_woo_maps_proxy',
			'permission_callback' => 'krepling_woo_maps_verify_origin',
		)
	);
}
add_action( 'rest_api_init', 'krepling_woo_maps_register_routes' );

/**
 * Suppress WordPress's generic CORS headers on Places routes.
 *
 * @param bool             $served Whether the REST response was served.
 * @param WP_HTTP_Response $response WordPress REST response.
 * @param WP_REST_Request  $request WordPress REST request.
 * @param WP_REST_Server   $server REST server.
 */
function krepling_woo_maps_private_headers( bool $served, WP_HTTP_Response $response, WP_REST_Request $request, WP_REST_Server $server ): bool {
	$routes = array( '/krepling/v1/public-service-token', '/krepling/v1/maps/autocomplete', '/krepling/v1/maps/place-details' );
	if ( in_array( strtolower( untrailingslashit( $request->get_route() ) ), $routes, true ) ) {
		$server->remove_header( 'Access-Control-Allow-Origin' );
		$server->remove_header( 'Access-Control-Allow-Credentials' );
		$server->send_header( 'Cache-Control', 'no-store' );
	}

	return $served;
}
add_filter( 'rest_pre_serve_request', 'krepling_woo_maps_private_headers', PHP_INT_MAX, 4 );

/**
 * Normalize the scheme, host and port for origin comparison.
 *
 * @param string $url Full URL or Origin value.
 */
function krepling_woo_maps_origin( string $url ): ?string {
	$parts  = wp_parse_url( $url );
	$scheme = strtolower( $parts['scheme'] ?? '' );
	if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || empty( $parts['host'] ) || isset( $parts['user'] ) ) {
		return null;
	}

	$port = $parts['port'] ?? ( 'https' === $scheme ? 443 : 80 );
	return $scheme . '://' . strtolower( $parts['host'] ) . ':' . $port;
}

/**
 * Authorize the POST only from this store's origin.
 *
 * @param WP_REST_Request $request Shopper request.
 */
function krepling_woo_maps_verify_origin( WP_REST_Request $request ): bool|WP_Error {
	$header = $request->get_header( 'origin' ) ?? $request->get_header( 'referer' ) ?? '';
	$origin = krepling_woo_maps_origin( $header );
	if ( null === $origin || krepling_woo_maps_origin( home_url() ) !== $origin ) {
		return krepling_woo_maps_error( 403 );
	}

	return true;
}

/**
 * Bind grants to the canonical store and its currently configured credentials.
 */
function krepling_woo_maps_store_scope(): ?string {
	$settings = krepling_services_get_gateway_settings();
	$merchant = trim( (string) ( $settings['merchant_id'] ?? '' ) );
	$secret   = trim( (string) ( $settings['secret_id'] ?? '' ) );
	if ( '' === $merchant || '' === $secret ) {
		return null;
	}

	$credential_key = krepling_services_public_maps_token_cache_key( $merchant, $secret );
	return hash( 'sha256', home_url( '/' ) . '|' . $credential_key );
}

/**
 * Derive the transient name without storing the bearer in the key.
 *
 * @param string $token KMS public Maps bearer.
 */
function krepling_woo_maps_token_key( string $token ): string {
	return 'krepling_maps_grant_' . hash( 'sha256', $token );
}

/**
 * Record a local grant only for the remaining KMS token lifetime.
 *
 * @param string $token KMS public Maps bearer.
 * @param string $scope Current WooCommerce identity fingerprint.
 * @param int    $expires_at KMS token expiry in epoch seconds.
 */
function krepling_woo_maps_bind_token( string $token, string $scope, int $expires_at ): bool {
	$ttl = $expires_at - time();
	if ( '' === $token || $ttl <= 0 ) {
		return false;
	}

	// Independent grants keep an in-progress selection valid during a token refresh.
	$key = krepling_woo_maps_token_key( $token );
	if ( get_transient( $key ) === $scope || set_transient( $key, $scope, $ttl ) ) {
		return true;
	}

	// A parallel request may have saved the same grant before this write.
	return get_transient( $key ) === $scope;
}

/**
 * Validate the local grant before relaying a Places operation.
 *
 * @param WP_REST_Request $request Authorized store-origin request.
 */
function krepling_woo_maps_proxy( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$scope = krepling_woo_maps_store_scope();
	if ( null === $scope ) {
		return krepling_woo_maps_error( 403 );
	}
	$authorization = $request->get_header( 'authorization' ) ?? '';
	if ( ! preg_match( '/\ABearer ([A-Za-z0-9._-]{1,4096})\z/i', $authorization, $match ) ) {
		return krepling_woo_maps_error( 401 );
	}
	$token = $match[1];
	if ( get_transient( krepling_woo_maps_token_key( $token ) ) !== $scope ) {
		return krepling_woo_maps_error( 401 );
	}
	$operation = strtolower( $request->get_url_params()['operation'] ?? '' );
	if ( ! isset( KREPLING_WOO_MAPS_OPERATIONS[ $operation ] ) ) {
		return krepling_woo_maps_error( 404 );
	}
	$payload = krepling_woo_maps_payload( $request, KREPLING_WOO_MAPS_OPERATIONS[ $operation ][0] );
	if ( is_wp_error( $payload ) ) {
		return $payload;
	}

	return krepling_woo_maps_forward( $operation, $token, $payload );
}

/**
 * Select the request fields understood by the target operation.
 *
 * @param WP_REST_Request $request Shopper request.
 * @param string          $required Required KMS request field.
 */
function krepling_woo_maps_payload( WP_REST_Request $request, string $required ): array|WP_Error {
	if ( ! $request->is_json_content_type() ) {
		return krepling_woo_maps_error( 415 );
	}
	if ( strlen( $request->get_body() ) > KREPLING_WOO_MAPS_MAX_BODY ) {
		return krepling_woo_maps_error( 413 );
	}
	$data = $request->get_json_params();
	if ( ! is_string( $data[ $required ] ?? null ) || '' === trim( $data[ $required ] ) ) {
		return krepling_woo_maps_error( 400 );
	}

	$payload  = array( $required => $data[ $required ] );
	$optional = 'input' === $required ? array( 'session_token', 'country_code' ) : array( 'session_token' );
	foreach ( $optional as $key ) {
		if ( isset( $data[ $key ] ) ) {
			if ( ! is_string( $data[ $key ] ) ) {
				return krepling_woo_maps_error( 400 );
			}
			$payload[ $key ] = $data[ $key ];
		}
	}
	return $payload;
}

/**
 * Forward the bearer and payload to the configured KMS server.
 *
 * @param string $operation Registered Maps operation.
 * @param string $token KMS public Maps bearer.
 * @param array  $payload Validated operation fields.
 */
function krepling_woo_maps_forward( string $operation, string $token, array $payload ): WP_REST_Response|WP_Error {
	$base = krepling_services_get_base();
	if ( '' === $base ) {
		return krepling_woo_maps_error( 503 );
	}
	$response = wp_remote_post(
		$base . '/maps/' . $operation,
		array(
			'timeout'             => KREPLING_WOO_MAPS_TIMEOUT,
			'redirection'         => 0,
			'limit_response_size' => KREPLING_WOO_MAPS_MAX_RESPONSE,
			'headers'             => array(
				'Accept'        => 'application/json',
				'Content-Type'  => 'application/json',
				'Authorization' => 'Bearer ' . $token,
			),
			'body'                => wp_json_encode( $payload ),
		)
	);
	if ( is_wp_error( $response ) ) {
		return krepling_woo_maps_error( 502 );
	}
	$status = (int) wp_remote_retrieve_response_code( $response );
	if ( 200 !== $status ) {
		$pass_through = array( 400, 401, 403, 404, 422, 429, 503 );
		return krepling_woo_maps_error( in_array( $status, $pass_through, true ) ? $status : 502 );
	}
	$field = KREPLING_WOO_MAPS_OPERATIONS[ $operation ][1];
	$data  = json_decode( wp_remote_retrieve_body( $response ) );
	$value = $data->{$field} ?? null;
	if ( 'suggestions' === $field ? ! is_array( $value ) : ! is_object( $value ) ) {
		return krepling_woo_maps_error( 502 );
	}

	return new WP_REST_Response( array( $field => $value ) );
}

/**
 * Return a safe shopper-facing error with the appropriate HTTP status.
 *
 * @param int $status Response status.
 */
function krepling_woo_maps_error( int $status ): WP_Error {
	return new WP_Error( 'krepling_address_search', __( 'Address search is unavailable.', 'krepling-pay-for-woocommerce' ), array( 'status' => $status ) );
}
