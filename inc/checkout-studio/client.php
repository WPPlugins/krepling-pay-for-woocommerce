<?php
/**
 * Cache the merchant's publication in one non-autoloaded option.
 * After 30 seconds, the checkout can spend 3 seconds refreshing with a cached token.
 * Only background work may exchange credentials. Failures retain the last good copy.
 * An explicit null publication withdraws it.
 *
 * @package Krepling
 */

defined('ABSPATH') || exit;

if (!defined('KREPLING_CHECKOUT_STUDIO_OPTION')) {
    define('KREPLING_CHECKOUT_STUDIO_OPTION', 'krepling_checkout_studio_publication');
}
if (!defined('KREPLING_CHECKOUT_STUDIO_TTL')) {
    define('KREPLING_CHECKOUT_STUDIO_TTL', 30);
}

if ( ! function_exists( 'krepling_checkout_studio_owner' ) ) {
	/** Bind cached documents to the merchant and site without storing the secret. */
	function krepling_checkout_studio_owner(): string {
		$settings = krepling_services_get_gateway_settings();
		$merchant = trim( (string) ( $settings['merchant_id'] ?? '' ) );
		$secret   = trim( (string) ( $settings['secret_id'] ?? '' ) );
		if ( '' === $merchant || '' === $secret ) {
			return '';
		}

		// The stored Site Address, not home_url(): that one is filtered per request (language and
		// currency switchers, domain mapping), which would drop the cache on every variant.
		return hash( 'sha256', krepling_services_token_cache_key( $merchant, $secret ) . '|' . (string) get_option( 'home' ) );
	}
}

if (!function_exists('krepling_checkout_studio_state')) {
    /** Never use an unowned option, including one written before the owner was recorded. */
    function krepling_checkout_studio_state(): array
    {
        $raw = get_option(KREPLING_CHECKOUT_STUDIO_OPTION, []);
        $raw = is_array($raw) ? $raw : [];
        $owner = krepling_checkout_studio_owner();
        // Removing credentials also invalidates the stored copy on reconnect.
        if ($raw && '' === $owner) {
            delete_option(KREPLING_CHECKOUT_STUDIO_OPTION);
            $raw = [];
        } elseif (($raw['owner'] ?? null) !== $owner) {
            $raw = [];
        }
        $copy = krepling_checkout_studio_publication_fields($raw);
        $raw += ['valid' => false, 'detail' => '', 'fetched_at' => 0, 'checked_at' => 0, 'receipt' => []];

        return [
            'owner'      => $owner,
            'valid'      => true === $raw['valid'],
            'detail'     => is_string($raw['detail']) ? $raw['detail'] : '',
            'fetched_at' => (int) $raw['fetched_at'],
            'checked_at' => (int) $raw['checked_at'],
            'receipt'    => $copy && is_array($raw['receipt']) ? $raw['receipt'] : [],
        ] + ($copy ?? ['number' => null, 'digest' => '', 'document' => null]);
    }
}

if ( ! function_exists( 'krepling_checkout_studio_reload_state' ) ) {
	/** Discard the options cache after HTTP so a delayed response cannot hide a newer write. */
	function krepling_checkout_studio_reload_state(): array {
		wp_cache_delete( KREPLING_CHECKOUT_STUDIO_OPTION, 'options' );

		return krepling_checkout_studio_state();
	}
}

if (!function_exists('krepling_checkout_studio_save_state')) {
    /** Merge $changes into the stored state (re-read first, so other keys aren't overwritten) and save it. */
    function krepling_checkout_studio_save_state(array $changes): array
    {
        $state = array_merge(krepling_checkout_studio_state(), $changes);
        update_option(KREPLING_CHECKOUT_STUDIO_OPTION, $state, false);

        return $state;
    }
}

if (!function_exists('krepling_checkout_studio_publication')) {
	/**
	 * Only the checkout render may refresh a stale publication.
	 *
	 * @param bool     $allowFetch Allow a stale cache to refresh.
	 * @param int|null $now        Current Unix timestamp.
	 */
    function krepling_checkout_studio_publication(bool $allowFetch = false, ?int $now = null): ?array
    {
        $now ??= time();
        $state = krepling_checkout_studio_state();

        if ($allowFetch && ($now - $state['checked_at'] >= KREPLING_CHECKOUT_STUDIO_TTL || $state['checked_at'] > $now)) {
            $state = krepling_checkout_studio_refresh($now);
        }

        return null === $state['document'] ? null : [
            'number'   => $state['number'],
            'digest'   => $state['digest'],
            'document' => $state['document'],
            'valid'    => $state['valid'],
            'detail'   => $state['detail'],
        ];
    }
}

if (!function_exists('krepling_checkout_studio_refresh')) {
	/**
	 * Only the background job may exchange credentials and use the longer timeout.
	 *
	 * @param int  $now        Current Unix timestamp.
	 * @param bool $background Permit credential exchange in background work.
	 */
    function krepling_checkout_studio_refresh(int $now, bool $background = false): array
    {
        $state = krepling_checkout_studio_state();
        if ('' === $state['owner']) {
            return $state;
        }
        // Record the attempt first: a failing or slow service is asked at most once per 30 s.
        $state = krepling_checkout_studio_save_state(['checked_at' => $now]);

        if (!function_exists('krepling_services_json_request')) {
            return $state;
        }
        $query = $state['number'] !== null ? ['have' => $state['number']] : [];
        $response = krepling_services_json_request(
            'GET',
            '/checkout/studio/publication',
            $query,
            true,
            ['timeout' => $background ? 10 : 3, 'cached_token_only' => !$background]
        );

        // Another checkout or cron job may have updated the non-autoloaded option during HTTP.
        $current = krepling_checkout_studio_reload_state();
        if (array_diff_key($current, ['receipt' => true]) !== array_diff_key($state, ['receipt' => true])) {
            return $current;
        }
        if (is_wp_error($response)) {
            if (!$background && $response->get_error_code() === 'krepling_service_token_not_cached') {
                krepling_checkout_studio_schedule_refresh();
            }
            return $current;
        }

        return krepling_checkout_studio_apply_answer($current, krepling_checkout_studio_parse_answer($response, $state['number']));
    }
}

if ( ! function_exists( 'krepling_checkout_studio_apply_answer' ) ) {
	/**
	 * Apply a validated response without discarding a good publication on failure.
	 *
	 * @param array             $state  Current publication cache.
	 * @param array|string|null $answer Validated response or failure.
	 */
	function krepling_checkout_studio_apply_answer( array $state, array|string|null $answer ): array {
		$now = $state['checked_at'];
		if ( null === $answer ) {
			return $state; // any failure keeps the last good copy
		}
		if ( 'unchanged' === $answer ) {
			return krepling_checkout_studio_save_state( array( 'fetched_at' => $now ) );
		}
		if ( 'none' === $answer ) {
			return krepling_checkout_studio_save_state(
				array(
					'number'     => null,
					'digest'     => '',
					'document'   => null,
					'valid'      => false,
					'detail'     => '',
					'fetched_at' => $now,
					'receipt'    => array(),
				)
			);
		}

		$detail = krepling_checkout_studio_check_publication( $answer['document'], $answer['digest'] );

		return krepling_checkout_studio_save_state(
			array(
				'receipt'    => $answer['number'] === $state['number'] && $answer['digest'] === $state['digest'] ? $state['receipt'] : array(),
				'number'     => $answer['number'],
				'digest'     => $answer['digest'],
				'document'   => $answer['document'],
				'valid'      => '' === $detail,
				'detail'     => $detail,
				'fetched_at' => $now,
			)
		);
	}
}

if (!function_exists('krepling_checkout_studio_parse_answer')) {
	/**
	 * Return 'unchanged', 'none', a full publication or null for an unusable response.
	 *
	 * @param array    $response   Services response.
	 * @param int|null $haveNumber Previously cached publication number.
	 */
    function krepling_checkout_studio_parse_answer(array $response, ?int $haveNumber): array|string|null
    {
        $status = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        // Only the keys this client acts on are checked, so the service can add fields (metadata,
        // a newer protocol's extras) without every store treating the reply as a failure. A reply
        // that reports an error is never used, whatever else it carries.
        if (200 !== $status || !is_array($body) || array_key_exists('error', $body)) {
            return null;
        }
        if (($body['unchanged'] ?? null) === true) {
            return $haveNumber !== null ? 'unchanged' : null;
        }
        if (!array_key_exists('publication', $body)) {
            return null;
        }
        if ($body['publication'] === null) {
            return 'none';
        }
        return krepling_checkout_studio_publication_fields($body['publication']);
    }
}

if (!function_exists('krepling_checkout_studio_schedule_refresh')) {
    /** One background refresh (used when the render path has no cached services token). */
    function krepling_checkout_studio_schedule_refresh(): void
    {
        if (function_exists('wp_next_scheduled') && !wp_next_scheduled('krepling_checkout_studio_refresh')) {
            wp_schedule_single_event(time(), 'krepling_checkout_studio_refresh');
        }
    }
}

if (!function_exists('krepling_checkout_studio_background_refresh')) {
    /** The background refresh event handler. */
    function krepling_checkout_studio_background_refresh(): void
    {
        krepling_checkout_studio_refresh(time(), true);
    }
}
