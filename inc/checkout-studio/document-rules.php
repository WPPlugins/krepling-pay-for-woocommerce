<?php
/**
 * Checkout Studio document rules: the registry v1, the text rule, property values (pure functions, used by
 * the sanitiser in document.php).
 */

defined('ABSPATH') || exit;

if (!function_exists('krepling_checkout_studio_registry')) {
    /** The component registry v1: allowed slots, how many rows, hideable, and each prop's rule. */
    function krepling_checkout_studio_registry(): array
    {
        $heading = ['text', 1, 60];
        $required = ['min' => 1, 'max' => 1, 'hideable' => false];
        $optional = ['min' => 0, 'max' => 1, 'hideable' => true];
        $section = ['slots' => ['form'], 'props' => ['heading' => $heading]] + $required;
        $header = ['showLogo' => ['bool'], 'showSecuredBy' => ['bool']];
        $pay = ['label' => ['enum', ['pay', 'complete', 'place']]];
        $delivery = ['label' => $heading, 'placeholder' => ['text', 0, 160]];
        $text = ['text' => ['text', 1, 160], 'tone' => ['enum', ['plain', 'muted', 'highlight']]];
        $progress = [
            'thresholdMinor' => ['int', 1, 10000000],
            'message' => ['text', 1, 80, 'amount'],
            'reachedMessage' => ['text', 1, 80],
        ];

        return [
            'store-header'           => ['slots' => ['header'], 'props' => $header] + $required,
            'express-checkout'       => ['hideable' => true] + $section,
            'contact-information'    => $section,
            'shipping-address'       => $section,
            'shipping-methods'       => $section,
            'payment-methods'        => $section,
            'pay-button'             => ['slots' => ['action'], 'props' => $pay] + $required,
            'order-summary'          => ['slots' => ['summary']] + $section,
            'delivery-instructions'  => ['slots' => ['form'], 'props' => $delivery] + $optional,
            'custom-text'            => ['slots' => ['form', 'after-action'], 'max' => 3, 'props' => $text] + $optional,
            'trust-badges'           => ['slots' => ['after-action'], 'props' => ['badges' => ['badges']]] + $optional,
            'free-shipping-progress' => ['slots' => ['summary'], 'props' => $progress] + $optional,
        ];
    }
}

if (!function_exists('krepling_checkout_studio_is_list')) {
    /** A JSON array (decoded as a PHP list), as opposed to a JSON object. */
    function krepling_checkout_studio_is_list(mixed $value): bool
    {
        return is_array($value) && ($value === [] || array_keys($value) === range(0, count($value) - 1));
    }

    /** A JSON object (decoded as an associative array). */
    function krepling_checkout_studio_is_object(mixed $value): bool
    {
        return is_array($value) && $value !== [] && !krepling_checkout_studio_is_list($value);
    }
}

if (!function_exists('krepling_checkout_studio_strlen')) {
    /** Length in Unicode code points (Python len, JS [...s].length). */
    function krepling_checkout_studio_strlen(string $value): int
    {
        return function_exists('mb_strlen')
            ? mb_strlen($value, 'UTF-8')
            : (int) preg_match_all('/./us', $value);
    }
}

if (!function_exists('krepling_checkout_studio_text_error')) {
    /**
     * The text rule: null when $value is acceptable, otherwise the error code. Checked in the gateway's order:
     * type, bad_chars (C0/C1 controls, bidi embeddings/overrides/isolates), whitespace (leading/trailing, as
     * Python's str.strip()), too_short, too_long.
     */
    function krepling_checkout_studio_text_error(mixed $value, int $min, int $max): ?string
    {
        if (!is_string($value)) {
            return 'type';
        }
        $bad = preg_match('/[\x{0000}-\x{001f}\x{007f}-\x{009f}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', $value);
        if ($bad !== 0) {
            return 'bad_chars'; // 1 = found, false = not valid UTF-8
        }
        $space = '[\s\x{00a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}]';
        if (preg_match('/^' . $space . '|' . $space . '$/uD', $value)) {
            return 'whitespace';
        }
        $length = krepling_checkout_studio_strlen($value);
        if ($length < $min) {
            return 'too_short';
        }

        return $length > $max ? 'too_long' : null;
    }
}

if ( ! function_exists( 'krepling_checkout_studio_exact_keys' ) ) {
	/**
	 * Report missing and unknown keys. Only a non-object stops field validation.
	 *
	 * @param mixed    $value Decoded value.
	 * @param array    $keys  Required keys.
	 * @param string   $path  Parent field path.
	 * @param callable $add   Records a field path and error code.
	 */
	function krepling_checkout_studio_exact_keys( mixed $value, array $keys, string $path, callable $add ): bool {
		if ( ! krepling_checkout_studio_is_object( $value ) ) {
			$add( $path, 'type' );
			return false;
		}
		$prefix = '' === $path ? '' : $path . '.';
		$actual = array_keys( $value );
		foreach ( array_diff( $actual, $keys ) as $key ) {
			$add( $prefix . $key, 'unknown_key' );
		}
		foreach ( array_diff( $keys, $actual ) as $key ) {
			$add( $prefix . $key, 'required' );
		}
		return true;
	}
}

if ( ! function_exists( 'krepling_checkout_studio_text_property_error' ) ) {
	/**
	 * Check text limits and the number of amount placeholders.
	 *
	 * @param array $rule  Property constraints.
	 * @param mixed $value Decoded value.
	 */
	function krepling_checkout_studio_text_property_error( array $rule, mixed $value ): ?string {
		$error = krepling_checkout_studio_text_error( $value, $rule[1], $rule[2] );
		if ( null === $error && isset( $rule[3] ) && substr_count( $value, '{amount}' ) > 1 ) {
			return 'pattern';
		}

		return $error;
	}
}

if ( ! function_exists( 'krepling_checkout_studio_integer_error' ) ) {
	/**
	 * Require a JSON integer inside the inclusive bounds.
	 *
	 * @param mixed $value Decoded value.
	 * @param int   $min   Inclusive minimum.
	 * @param int   $max   Inclusive maximum.
	 */
	function krepling_checkout_studio_integer_error( mixed $value, int $min, int $max ): ?string {
		if ( ! is_int( $value ) ) {
			return 'type';
		}

		return $value < $min || $value > $max ? 'range' : null;
	}
}

if ( ! function_exists( 'krepling_checkout_studio_property_error' ) ) {
	/**
	 * Return a single validation error code for a scalar property.
	 *
	 * @param array $rule  Property constraints.
	 * @param mixed $value Decoded value.
	 */
	function krepling_checkout_studio_property_error( array $rule, mixed $value ): ?string {
		return match ( $rule[0] ) {
			'int' => krepling_checkout_studio_integer_error( $value, $rule[1], $rule[2] ),
			'text' => krepling_checkout_studio_text_property_error( $rule, $value ),
			'bool' => ( is_bool( $value ) ? null : 'type' ),
			'enum' => ( in_array( $value, $rule[1], true ) ? null : 'enum' ),
			'color' => ( is_string( $value ) && preg_match( '/^#[0-9a-f]{6}$/D', $value ) ? null : 'pattern' ),
		};
	}
}

if ( ! function_exists( 'krepling_checkout_studio_validate_badges' ) ) {
	/**
	 * Validate each badge and reject duplicates.
	 *
	 * @param mixed    $value Decoded value.
	 * @param string   $path  Path in the document.
	 * @param callable $add   Record a validation error.
	 */
	function krepling_checkout_studio_validate_badges( mixed $value, string $path, callable $add ): void {
		if ( ! krepling_checkout_studio_is_list( $value ) ) {
			$add( $path, 'type' );
			return;
		}
		if ( count( $value ) < 1 || count( $value ) > 3 ) {
			$add( $path, 'count' );
		}
		$kinds   = array();
		$allowed = array( 'secure-payment', 'free-returns', 'buyer-protection' );
		foreach ( $value as $i => $badge ) {
			$item = $path . '[' . $i . ']';
			if ( ! krepling_checkout_studio_exact_keys( $badge, array( 'kind', 'label' ), $item, $add ) ) {
				continue;
			}
			$badge += array(
				'kind'  => null,
				'label' => null,
			);
			$kind   = $badge['kind'];
			if ( ! in_array( $kind, $allowed, true ) ) {
				$add( $item . '.kind', 'enum' );
			}
			$kinds[] = is_scalar( $kind ) ? (string) $kind : '';
			$code    = krepling_checkout_studio_text_error( $badge['label'], 1, 40 );
			if ( null !== $code ) {
				$add( $item . '.label', $code );
			}
		}
		if ( count( $kinds ) !== count( array_unique( $kinds ) ) ) {
			$add( $path, 'duplicate_id' );
		}
	}
}

if ( ! function_exists( 'krepling_checkout_studio_validate_props' ) ) {
	/**
	 * Reject unknown properties and validate the registered values.
	 *
	 * @param array    $rules Registered properties.
	 * @param mixed    $value Decoded value.
	 * @param string   $path  Path in the document.
	 * @param callable $add   Record a validation error.
	 */
	function krepling_checkout_studio_validate_props( array $rules, mixed $value, string $path, callable $add ): void {
		if ( ! krepling_checkout_studio_exact_keys( $value, array_keys( $rules ), $path, $add ) ) {
			return;
		}
		foreach ( $rules as $key => $rule ) {
			if ( ! array_key_exists( $key, $value ) ) {
				continue;
			}
			$field = $path . '.' . $key;
			if ( 'badges' === $rule[0] ) {
				krepling_checkout_studio_validate_badges( $value[ $key ], $field, $add );
				continue;
			}
			$error = krepling_checkout_studio_property_error( $rule, $value[ $key ] );
			if ( null !== $error ) {
				$add( $field, $error );
			}
		}
	}
}
