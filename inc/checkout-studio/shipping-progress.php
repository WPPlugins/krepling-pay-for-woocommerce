<?php
/**
 * Determine shipping eligibility and progress from the current WooCommerce quote.
 *
 * @package Krepling
 */

use Automattic\WooCommerce\Utilities\NumberUtil;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'krepling_checkout_studio_delivery_rate' ) ) {
	/**
	 * Resolve delivery, excluding pickup.
	 *
	 * @param array  $rates    Quoted package rates.
	 * @param string $selected Selected rate key.
	 */
	function krepling_checkout_studio_delivery_rate( array $rates, string $selected ): ?WC_Shipping_Rate {
		$rate = $rates[ $selected ] ?? null;
		if ( '' === $selected || ! ( $rate instanceof WC_Shipping_Rate ) || ! is_numeric( $rate->get_cost() ) ) {
			return null;
		}
		$id     = $rate->get_method_id();
		$method = WC()->shipping()->get_shipping_methods()[ $id ] ?? null;
		if ( ! $method || $method instanceof WC_Shipping_Local_Pickup || $method instanceof WC_Shipping_Legacy_Local_Pickup ) {
			return null;
		}
		if ( $method->supports( 'local-pickup' ) || in_array( $id, apply_filters( 'woocommerce_local_pickup_methods', array() ), true ) ) {
			return null;
		}
		return $rate;
	}
}

if ( ! function_exists( 'krepling_checkout_studio_delivery_quote' ) ) {
	/**
	 * Read only. A page reload restores totals and per-package quotes without recalculating shipping.
	 *
	 * @return array{cost: float, packages: array}|null
	 */
	function krepling_checkout_studio_delivery_quote(): ?array {
		$cart     = WC()->cart;
		$session  = WC()->session;
		$chosen   = (array) $session?->get( 'chosen_shipping_methods' );
		$live     = $cart->has_calculated_shipping();
		$packages = $live ? WC()->shipping()->get_packages() : $cart->get_shipping_packages();
		if ( ! $packages || count( $packages ) !== count( $chosen ) ) {
			return null;
		}
		$cost = $cart->get_shipping_total();
		if ( ! is_numeric( $cost ) ) {
			return null;
		}
		foreach ( $packages as $index => $package ) {
			$quote = $live ? $package : $session->get( 'shipping_for_package_' . $index );
			$rate  = krepling_checkout_studio_delivery_rate( $quote['rates'] ?? array(), $chosen[ $index ] ?? '' );
			if ( ! $rate || ( 0.0 === (float) $cost && 0.0 !== (float) $rate->get_cost() ) ) {
				return null;
			}
			$packages[ $index ]['rates'] = $quote['rates'];
		}
		return array(
			'cost'     => (float) $cost,
			'packages' => $packages,
		);
	}
}

if ( ! function_exists( 'krepling_checkout_studio_has_destination' ) ) {
	/** WooCommerce 9.8 added the locale-aware shipping calculator check. */
	function krepling_checkout_studio_has_destination(): bool {
		$customer = WC()->customer;
		if ( ! $customer || '' === trim( $customer->get_shipping_address_1() ) ) {
			return false;
		}
		if ( is_callable( array( $customer, 'has_full_shipping_address' ) ) ) {
			return $customer->has_full_shipping_address();
		}
		$address = $customer->get_shipping();
		foreach ( WC()->countries->get_address_fields( $address['country'], '' ) as $key => $field ) {
			if ( ! empty( $field['required'] ) && in_array( $key, array( 'country', 'state', 'postcode', 'city' ), true ) && empty( $address[ $key ] ) ) {
				return false;
			}
		}
		return true;
	}
}

if ( ! function_exists( 'krepling_checkout_studio_free_shipping_method' ) ) {
	/**
	 * Read a single core free-shipping rule from WooCommerce's zone lookup.
	 *
	 * @param array $package Current shipping package.
	 */
	function krepling_checkout_studio_free_shipping_method( array $package ): ?WC_Shipping_Free_Shipping {
		if ( ! empty( $package['ship_via'] ) && ! in_array( 'free_shipping', $package['ship_via'], true ) ) {
			return null;
		}
		$zone   = WC_Shipping_Zones::get_zone_matching_package( $package );
		$free   = array_filter(
			$zone->get_shipping_methods( true ),
			static fn( WC_Shipping_Method $method ): bool => 'free_shipping' === $method->id && $method->is_enabled()
		);
		$method = reset( $free );
		if ( 1 !== count( $free ) || ! is_object( $method ) || WC_Shipping_Free_Shipping::class !== get_class( $method ) ) {
			return null;
		}
		return $method;
	}
}

if ( ! function_exists( 'krepling_checkout_studio_has_free_coupon' ) ) {
	/** Use WooCommerce's own validity check for the extra condition on a native AND rule. */
	function krepling_checkout_studio_has_free_coupon(): bool {
		foreach ( WC()->cart->get_coupons() as $coupon ) {
			if ( $coupon->get_free_shipping() && $coupon->is_valid() ) {
				return true;
			}
		}
		return false;
	}
}

if ( ! function_exists( 'krepling_checkout_studio_shipping_goal' ) ) {
	/**
	 * The distance is meaningful only for a known monetary rule and a paid delivery quote.
	 *
	 * @param array $package Current shipping package and its quoted rates.
	 */
	function krepling_checkout_studio_shipping_goal( array $package ): ?WC_Shipping_Free_Shipping {
		foreach ( $package['rates'] as $key => $rate ) {
			if ( $rate instanceof WC_Shipping_Rate && 0.0 === (float) $rate->get_cost()
				&& krepling_checkout_studio_delivery_rate( $package['rates'], (string) $key ) ) {
				return null; // An optional zero-cost delivery is already available.
			}
		}
		if ( has_filter( 'woocommerce_shipping_free_shipping_is_available' ) ) {
			return null; // An extension can veto a rate even when the minimum has been met.
		}
		$method = krepling_checkout_studio_free_shipping_method( $package );
		switch ( $method->requires ?? '' ) {
			case 'min_amount':
				return $method;
			case 'either':
				// A qualifying coupon already meets the rule. A paid quote offers no reliable monetary goal.
				return krepling_checkout_studio_has_free_coupon() ? null : $method;
			case 'both':
				return krepling_checkout_studio_has_free_coupon() ? $method : null;
			default:
				return null;
		}
	}
}

if ( ! function_exists( 'krepling_checkout_studio_progress_amounts' ) ) {
	/**
	 * Express WooCommerce's threshold and rounded comparison subtotal in store minor units.
	 *
	 * @param WC_Shipping_Free_Shipping $method Native zone rule.
	 * @param int                       $digits Store currency precision.
	 * @return array{threshold: int, subtotal: int}|null
	 */
	function krepling_checkout_studio_progress_amounts( WC_Shipping_Free_Shipping $method, int $digits ): ?array {
		$minimum = $method->min_amount;
		$scale   = 10 ** $digits;
		if ( ! is_numeric( $minimum ) || $minimum <= 0 || $minimum * $scale >= intdiv( PHP_INT_MAX, 100 ) ) {
			return null;
		}
		$rounded   = NumberUtil::round( (float) $minimum, $digits );
		$threshold = (int) round( $rounded * $scale ) + ( $rounded < $minimum ? 1 : 0 );
		$cart      = WC()->cart;
		$subtotal  = $cart->get_displayed_subtotal();
		// WC_Shipping_Free_Shipping rounds the displayed amount after subtracting the configured discounts.
		if ( 'no' === $method->ignore_discounts ) {
			$subtotal -= $cart->get_discount_total();
			if ( $cart->display_prices_including_tax() ) {
				$subtotal -= $cart->get_discount_tax();
			}
		}
		$subtotal = NumberUtil::round( $subtotal, $digits );
		if ( ! is_finite( $subtotal ) || $subtotal >= $minimum ) {
			return null;
		}
		return array(
			'threshold' => $threshold,
			'subtotal'  => (int) round( max( 0.0, $subtotal ) * $scale ),
		);
	}
}

if ( ! function_exists( 'krepling_checkout_studio_free_shipping_state' ) ) {
	/**
	 * Show a confirmed free delivery or progress toward a reliable native minimum.
	 *
	 * @param array $props Validated progress messages.
	 */
	function krepling_checkout_studio_free_shipping_state( array $props ): ?array {
		$quote = krepling_checkout_studio_has_destination() ? krepling_checkout_studio_delivery_quote() : null;
		if ( ! $quote ) {
			return null;
		}
		if ( 0.0 === $quote['cost'] ) {
			return array(
				'message' => esc_html( $props['reachedMessage'] ),
				'percent' => 100,
			);
		}
		$packages = $quote['packages'];
		$method   = 1 === count( $packages ) ? krepling_checkout_studio_shipping_goal( reset( $packages ) ) : null;
		$digits   = wc_get_price_decimals();
		$amounts  = $method ? krepling_checkout_studio_progress_amounts( $method, $digits ) : null;
		if ( ! $amounts ) {
			return null;
		}
		$threshold = $amounts['threshold'];
		$subtotal  = $amounts['subtotal'];
		$amount    = wp_kses_post( wc_price( ( $threshold - $subtotal ) / ( 10 ** $digits ) ) );
		return array(
			'message' => implode( $amount, array_map( 'esc_html', explode( '{amount}', $props['message'] ) ) ),
			'percent' => intdiv( 100 * $subtotal, $threshold ),
		);
	}
}
