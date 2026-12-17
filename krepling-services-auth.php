<?php
if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('krepling_services_get_base')) {
    function krepling_services_get_base()
    {
        if (defined('KREPLING_SERVICES_BASE') && KREPLING_SERVICES_BASE) {
            return untrailingslashit(KREPLING_SERVICES_BASE);
        }

        $env = getenv('KREPLING_SERVICES_BASE');
        if ($env) {
            return untrailingslashit($env);
        }

        return '';
    }
}

if (!function_exists('krepling_services_get_gateway_settings')) {
    function krepling_services_get_gateway_settings()
    {
        $settings = get_option('woocommerce_krepling_settings');
        return is_array($settings) ? $settings : array();
    }
}

if (!function_exists('krepling_services_token_cache_key')) {
    function krepling_services_token_cache_key($merchant_id, $secret_id = '')
    {
        // Keyed on the secret too, so a changed or revoked Secret Id stops using
        // a token issued for the old one.
        return 'krepling_service_token_' . md5((string) $merchant_id . '|' . hash('sha256', (string) $secret_id));
    }
}

if (!function_exists('krepling_services_public_maps_token_cache_key')) {
    function krepling_services_public_maps_token_cache_key($merchant_id, $secret_id = '')
    {
        return 'krepling_public_maps_token_' . md5((string) $merchant_id . '|' . hash('sha256', (string) $secret_id));
    }
}

if ( ! function_exists( 'krepling_services_has_token' ) ) {
	/**
	 * Both token exchange and transient reads require a usable bearer token.
	 *
	 * @param mixed $data Cached or fresh response.
	 */
	function krepling_services_has_token( mixed $data ): bool {
		return is_array( $data ) && ! empty( $data['token'] ) && is_string( $data['token'] );
	}
}

if ( ! function_exists( 'krepling_services_cached_token' ) ) {
	/**
	 * Only site-attributed requests require a token minted for the current home URL.
	 *
	 * @param string $key Token transient name.
	 * @param string|null $site_url Required site claim, when applicable.
	 */
	function krepling_services_cached_token( string $key, ?string $site_url ): ?string {
		$cached = get_transient( $key );
		if ( ! krepling_services_has_token( $cached ) || (int) ( $cached['expires_at'] ?? 0 ) <= time() + 60 ) {
			return null;
		}
		if ( null !== $site_url && ( $cached['site_url'] ?? null ) !== $site_url ) {
			return null;
		}
		return $cached['token'];
	}
}

if (!function_exists('krepling_services_get_token')) {
    /**
     * Cached-only reads never exchange credentials. Site-attributed calls require a matching site claim.
     *
     * @param bool $force_refresh Skip the cached token.
     * @param bool $cached_only Never exchange credentials.
     * @param string|null $site_url Required site claim, when applicable.
     * @return string|WP_Error Bearer token.
     */
    function krepling_services_get_token($force_refresh = false, $cached_only = false, $site_url = null)
    {
        $force_refresh = (bool) $force_refresh;
        $cached_only = (bool) $cached_only;
        $site_url = null === $site_url ? null : (string) $site_url;
        $settings = krepling_services_get_gateway_settings();

        $merchant_id = isset($settings['merchant_id']) ? trim((string) $settings['merchant_id']) : '';
        $secret_id   = isset($settings['secret_id']) ? trim((string) $settings['secret_id']) : '';

        if ($merchant_id === '' || $secret_id === '') {
            return new WP_Error('krepling_missing_credentials', 'Merchant ID or Secret ID is missing.');
        }

        $cache_key = krepling_services_token_cache_key($merchant_id, $secret_id);

        if (!$force_refresh) {
            $token = krepling_services_cached_token($cache_key, $site_url);
            if (null !== $token) {
                return $token;
            }
        }

        if ($cached_only) {
            return new WP_Error('krepling_service_token_not_cached', 'No cached Krepling services token.');
        }

        $base = krepling_services_get_base();
        if ($base === '') {
            return new WP_Error('krepling_missing_service_base', 'Krepling services base URL is not configured.');
        }

        $payload = array(
            'merchant_id'    => $merchant_id,
            'secret_key'     => $secret_id,
            'site_url'       => home_url('/'),
            'plugin_version' => defined('KREPLING_PLUGIN_VERSION') ? KREPLING_PLUGIN_VERSION : 'unknown',
        );

        $response = wp_remote_post(
            $base . '/auth/merchant-token',
            array(
                'timeout' => 20,
                'headers' => array(
                    'Accept'       => 'application/json',
                    'Content-Type' => 'application/json',
                ),
                'body' => wp_json_encode($payload),
            )
        );
        $response = krepling_normalize_transport_error($response, 'services POST /auth/merchant-token');

        if (is_wp_error($response)) {
            return $response;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body        = wp_remote_retrieve_body($response);
        $decoded     = json_decode($body, true);

        if ($status_code >= 400) {
            return new WP_Error(
                'krepling_service_token_failed',
                'Failed to get service token.',
                array(
                    'status_code' => $status_code,
                    'body'        => $decoded ?: $body,
                )
            );
        }

        if (!krepling_services_has_token($decoded)) {
            return new WP_Error(
                'krepling_invalid_service_token_response',
                'Invalid token response from krepling-services.',
                array(
                    'status_code' => $status_code,
                    'body'        => $decoded ?: $body,
                )
            );
        }

        $expires_at = !empty($decoded['expires_at'])
            ? (int) $decoded['expires_at']
            : (time() + 900);

        $ttl = max(60, $expires_at - time());

        set_transient($cache_key, array(
            'token'      => $decoded['token'],
            'site_url'   => $payload['site_url'],
            'expires_at' => $expires_at,
        ), $ttl);

        return $decoded['token'];
    }
}

if (!function_exists('krepling_services_get_public_maps_token')) {
    function krepling_services_get_public_maps_token($force_refresh = false)
    {
        $settings = krepling_services_get_gateway_settings();
        $merchant_id = isset($settings['merchant_id']) ? trim((string) $settings['merchant_id']) : '';

        if ($merchant_id === '') {
            return new WP_Error('krepling_missing_merchant_id', 'Merchant ID is missing.');
        }

        $cache_key = krepling_services_public_maps_token_cache_key($merchant_id, isset($settings['secret_id']) ? trim((string) $settings['secret_id']) : '');

        if (!$force_refresh) {
            $cached = get_transient($cache_key);
            if (is_array($cached) && !empty($cached['token']) && !empty($cached['expires_at'])) {
                if ((int) $cached['expires_at'] > (time() + 30)) {
                    return $cached;
                }
            }
        }

        $response = krepling_services_json_request('POST', '/auth/public-maps-token', array(), true);

        if (is_wp_error($response)) {
            return $response;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body        = wp_remote_retrieve_body($response);
        $decoded     = json_decode($body, true);

        if ($status_code >= 400) {
            return new WP_Error(
                'krepling_public_maps_token_failed',
                'Failed to get public maps token.',
                array(
                    'status_code' => $status_code,
                    'body'        => $decoded ?: $body,
                )
            );
        }

        if (!is_array($decoded) || empty($decoded['token'])) {
            return new WP_Error(
                'krepling_invalid_public_maps_token_response',
                'Invalid public maps token response from krepling-services.',
                array(
                    'status_code' => $status_code,
                    'body'        => $decoded ?: $body,
                )
            );
        }

        $expires_at = !empty($decoded['expires_at'])
            ? (int) $decoded['expires_at']
            : (time() + 300);

        $ttl = max(30, $expires_at - time());

        $bundle = array(
            'token'      => (string) $decoded['token'],
            'expires_at' => $expires_at,
        );

        set_transient($cache_key, $bundle, $ttl);

        return $bundle;
    }
}

if (!function_exists('krepling_services_json_request')) {
    /**
     * Request a Services resource, optionally using an authenticated store session.
     *
     * @param string $method HTTP method.
     * @param string $path Services resource path.
     * @param array $payload Request fields.
     * @param bool $private Require a store token.
     * @param array $options timeout (default 25s), cached_token_only (no exchange or 401 retry),
     *                       site_url (site claim required for attribution).
     * @return array|WP_Error Decoded response or error.
     */
    function krepling_services_json_request($method, $path, array $payload = array(), $private = false, array $options = array())
    {
        $cached_token_only = !empty($options['cached_token_only']);
        $site_url = isset($options['site_url']) ? (string) $options['site_url'] : null;
        $base = krepling_services_get_base();

        if ($base === '') {
            return new WP_Error('krepling_missing_service_base', 'Krepling services base URL is not configured.');
        }

        $headers = array(
            'Accept'       => 'application/json',
            'Content-Type' => 'application/json',
        );

        if ($private) {
            $token = krepling_services_get_token(false, $cached_token_only, $site_url);
            if (is_wp_error($token)) {
                return $token;
            }
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        $requestMethod = strtoupper((string) $method);
        $args = array(
            'method'  => $requestMethod,
            'timeout' => isset($options['timeout']) ? max(1, (int) $options['timeout']) : 25,
            'headers' => $headers,
        );

        $url = $base . '/' . ltrim($path, '/');

        if ($requestMethod === 'GET') {
            if (!empty($payload)) {
                $querySeparator = strpos($url, '?') === false ? '?' : '&';
                $url .= $querySeparator . http_build_query($payload, '', '&');
            }
        } else {
            $args['body'] = wp_json_encode($payload);
        }

        $shouldLogExchangeRequest = function_exists('krepling_debug_log') && strpos((string) $path, '/exchange/latest') === 0;

        if ($shouldLogExchangeRequest) {
            $authorizationHeader = isset($headers['Authorization']) ? (string) $headers['Authorization'] : '';
            $authorizationScheme = '';
            $authorizationToken = '';

            if ($authorizationHeader !== '' && preg_match('/^(\S+)\s+(.+)$/', $authorizationHeader, $matches)) {
                $authorizationScheme = (string) $matches[1];
                $authorizationToken = (string) $matches[2];
            }

            krepling_debug_log('services.exchange_request', array(
                'method' => $requestMethod,
                'url' => $url,
                'private' => (bool) $private,
                'has_body' => isset($args['body']) && $args['body'] !== '',
                'payload' => $payload,
                'headers' => array(
                    'Accept' => $headers['Accept'] ?? '',
                    'Content-Type' => $headers['Content-Type'] ?? '',
                    'Authorization' => $authorizationHeader !== '' ? '***present***' : '',
                ),
                'authorization_present' => $authorizationHeader !== '',
                'authorization_scheme' => $authorizationScheme,
                'authorization_token_length' => strlen($authorizationToken),
            ));
        }

        $response = wp_remote_request($url, $args);

        if ($shouldLogExchangeRequest) {
            if (is_wp_error($response)) {
                krepling_debug_log('services.exchange_response', array(
                    'wp_error' => true,
                    'code' => $response->get_error_code(),
                    'message' => $response->get_error_message(),
                    'data' => $response->get_error_data(),
                ));
            } else {
                krepling_debug_log('services.exchange_response', array(
                    'wp_error' => false,
                    'status_code' => wp_remote_retrieve_response_code($response),
                    'body' => wp_remote_retrieve_body($response),
                ));
            }
        }

        if ($private && !$cached_token_only && !is_wp_error($response)) {
            $status_code = wp_remote_retrieve_response_code($response);
            if ($status_code === 401) {
                $token = krepling_services_get_token(true);
                if (!is_wp_error($token)) {
                    $headers['Authorization'] = 'Bearer ' . $token;
                    $args['headers'] = $headers;
                    $response = wp_remote_request($url, $args);

                    if ($shouldLogExchangeRequest) {
                        if (is_wp_error($response)) {
                            krepling_debug_log('services.exchange_response_retry', array(
                                'wp_error' => true,
                                'code' => $response->get_error_code(),
                                'message' => $response->get_error_message(),
                                'data' => $response->get_error_data(),
                            ));
                        } else {
                            krepling_debug_log('services.exchange_response_retry', array(
                                'wp_error' => false,
                                'status_code' => wp_remote_retrieve_response_code($response),
                                'body' => wp_remote_retrieve_body($response),
                            ));
                        }
                    }
                }
            }
        }

        return krepling_normalize_transport_error($response, 'services ' . $requestMethod . ' /' . ltrim((string) $path, '/'));
    }
}

if (!function_exists('krepling_services_clear_cached_tokens')) {
    /**
     * Drop every cached Krepling services token (service + public maps).
     */
    function krepling_services_clear_cached_tokens()
    {
        global $wpdb;

        $wpdb->query(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_krepling\\_service\\_token\\_%'"
            . " OR option_name LIKE '\\_transient\\_timeout\\_krepling\\_service\\_token\\_%'"
            . " OR option_name LIKE '\\_transient\\_krepling\\_public\\_maps\\_token\\_%'"
            . " OR option_name LIKE '\\_transient\\_timeout\\_krepling\\_public\\_maps\\_token\\_%'"
        );
    }
}
