<?php
/**
 * Remember shopper choices across WooCommerce changes to the set of rates.
 *
 * @package Krepling
 */

defined( 'ABSPATH' ) || exit;

/** Keep IDs only, after a native cart or Store API selection. Recheck eligibility on every quote. */
function krepling_remember_shipping_rates(): void {
	if ( ! did_action( 'wc_ajax_update_shipping_method' ) && ! did_action( 'woocommerce_store_api_cart_select_shipping_rate' ) ) {
		return;
	}
	$session = WC()->session;
	$choices = array();
	foreach ( $session->get( 'chosen_shipping_methods', array() ) as $id => $rate ) {
		$package = $session->get( 'shipping_for_package_' . $id );
		if ( isset( $package['rates'][ $rate ] ) ) {
			$choices[ $id ] = $rate;
		}
	}
	$session->set( 'kp_shipping_choices', $choices );
}

add_action( 'woocommerce_after_calculate_totals', 'krepling_remember_shipping_rates' );
add_action(
	'woocommerce_cart_emptied',
	static function (): void {
		WC()->session->__unset( 'kp_shipping_choices' );
	}
);
