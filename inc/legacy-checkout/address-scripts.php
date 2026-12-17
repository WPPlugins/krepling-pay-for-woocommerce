<?php
/**
 * Search and WooCommerce destination dependencies for the legacy checkout.
 *
 * @package Krepling
 */

defined( 'ABSPATH' ) || exit;

return array(
	'krepling-address-menu'               => array(
		'path' => krepling_new_legacy_checkout_shared_js_relative_path( 'address-menu.js' ),
		'deps' => array(),
	),
	'krepling_search_address'             => array(
		'path' => krepling_new_legacy_checkout_shared_js_relative_path( 'searchAddress.js' ),
		'deps' => array( 'jquery', 'krepling-address-menu' ),
	),
	'krepling-shipping-rates'             => array(
		'path' => 'assets/js/legacy-checkout/shipping-rates.js',
		'deps' => array(),
	),
	'krepling-cart-destination'           => array(
		'path' => 'assets/js/legacy-checkout/cart-destination.js',
		'deps' => array( 'krepling-new-legacy-checkout-wallet', 'wc-country-select', 'krepling-shipping-rates' ),
	),
	'krepling-new-legacy-checkout-bridge' => array(
		'path' => 'assets/js/legacy-checkout/checkout-bridge.js',
		'deps' => array( 'krepling-cart-destination' ),
	),
);
