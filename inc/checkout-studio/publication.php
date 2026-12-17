<?php
/**
 * The publication envelope and its canonical document bytes. No WordPress or network dependencies.
 *
 * @package Krepling
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'krepling_checkout_studio_document_size' ) ) {
	/**
	 * Bytes of the compact UTF-8 JSON (the 40,000-byte limit).
	 *
	 * @param array $document Checkout document.
	 */
	function krepling_checkout_studio_document_size( array $document ): int {
		$json = json_encode( $document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS );

		return is_string( $json ) ? strlen( $json ) : PHP_INT_MAX;
	}
}

if ( ! function_exists( 'krepling_checkout_studio_digest' ) ) {
	/**
	 * SHA-256 hex of the canonical JSON: keys sorted recursively, no spaces, non-ASCII escaped as \uXXXX, the same
	 * bytes as Python's json.dumps(d, sort_keys=True, separators=(",", ":"), ensure_ascii=True).
	 *
	 * @param array $document Validated checkout document.
	 */
	function krepling_checkout_studio_digest( array $document ): string {
		$sort = static function ( mixed $value ) use ( &$sort ): mixed {
			if ( ! is_array( $value ) ) {
				return $value;
			}
			if ( ! krepling_checkout_studio_is_list( $value ) ) {
				ksort( $value, SORT_STRING );
			}
			return array_map( $sort, $value );
		};
		$json = json_encode( $sort( $document ), JSON_UNESCAPED_SLASHES );

		return is_string( $json ) ? hash( 'sha256', $json ) : '';
	}
}

if ( ! function_exists( 'krepling_checkout_studio_publication_fields' ) ) {
	/**
	 * Both a cached copy and a full reply need the same publication envelope.
	 *
	 * @param mixed $publication Candidate publication envelope.
	 */
	function krepling_checkout_studio_publication_fields( mixed $publication ): ?array {
		if (
			! is_array( $publication )
			|| ! is_int( $publication['number'] ?? null ) || $publication['number'] < 1
			|| ! is_string( $publication['digest'] ?? null ) || ! preg_match( '/^[0-9a-f]{64}$/D', $publication['digest'] )
			|| ! is_array( $publication['document'] ?? null )
		) {
			return null;
		}

		return array(
			'number'   => $publication['number'],
			'digest'   => $publication['digest'],
			'document' => $publication['document'],
		);
	}
}

if ( ! function_exists( 'krepling_checkout_studio_check_publication' ) ) {
	/**
	 * '' when the document passes the sanitiser and matches its digest, otherwise the receipt's rejection code.
	 *
	 * @param mixed  $document Checkout document.
	 * @param string $digest   Expected canonical SHA-256.
	 */
	function krepling_checkout_studio_check_publication( mixed $document, string $digest ): string {
		if ( krepling_checkout_studio_validate_document( $document ) !== array() ) {
			return 'invalid_document';
		}

		return hash_equals( $digest, krepling_checkout_studio_digest( $document ) ) ? '' : 'digest_mismatch';
	}
}
