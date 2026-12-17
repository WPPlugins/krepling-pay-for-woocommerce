<?php
/**
 * Map validated theme and section settings to the full-page checkout stylesheet.
 *
 * @package Krepling
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'krepling_checkout_studio_screen_attributes' ) ) {
	/**
	 * Filter krepling_fullpage_checkout_screen_attributes: `.kp-studio` + modifier classes and the theme/order custom
	 * properties on the full-page screen. Every value comes from the validated document (hex colours, integers).
	 * Also where the APPLIED receipt is queued: the template is rendering the publication.
	 *
	 * @param mixed $attributes Checkout screen attributes. Non-arrays pass through unchanged.
	 */
	function krepling_checkout_studio_screen_attributes( mixed $attributes ): mixed {
		$document = krepling_checkout_studio_rendering();
		if ( null === $document || ! is_array( $attributes ) ) {
			return $attributes;
		}
		krepling_checkout_studio_note_receipt( 'APPLIED', krepling_checkout_studio_live() );

		$theme    = $document['theme'];
		$header   = krepling_checkout_studio_row( $document, 'store-header' );
		$express  = krepling_checkout_studio_row( $document, 'express-checkout' );
		$position = array();
		foreach ( krepling_checkout_studio_form_rows( $document ) as $order => $row ) {
			$position[ $row['type'] ] = $order;
		}

		$classes = array( 'kp-studio', 'kp-studio--font-' . $theme['headingFont'] );
		if ( ! $header['props']['showLogo'] ) {
			$classes[] = 'kp-studio--no-logo';
		}
		if ( ! $header['props']['showSecuredBy'] ) {
			$classes[] = 'kp-studio--no-secured';
		}
		if ( ! $express['visible'] ) {
			$classes[] = 'kp-studio--no-express';
		}
		if ( $position['shipping-address'] < $position['contact-information'] ) {
			$classes[] = 'kp-studio--address-first';
		}

		$style               = krepling_checkout_studio_theme_style( $theme, $position );
		$attributes['class'] = trim( ( $attributes['class'] ?? '' ) . ' ' . implode( ' ', $classes ) );
		$attributes['style'] = trim( ( $attributes['style'] ?? '' ) . ' ' . $style );

		return $attributes;
	}

	/**
	 * Build CSS variables for validated theme settings and checkout field order.
	 *
	 * @param array $theme    Validated theme settings.
	 * @param array $position Form positions keyed by component type.
	 */
	function krepling_checkout_studio_theme_style( array $theme, array $position ): string {
		$vars  = array(
			'--kps-accent'        => $theme['accent'],
			'--kps-page'          => $theme['pageBackground'],
			'--kps-surface'       => $theme['surfaceBackground'],
			'--kps-input-bg'      => $theme['inputBackground'],
			'--kps-input-border'  => $theme['inputBorder'],
			'--kps-input-radius'  => (int) $theme['inputRadius'] . 'px',
			'--kps-button-radius' => (int) $theme['buttonRadius'] . 'px',
			'--kps-order-contact' => (int) $position['contact-information'],
			'--kps-order-auth'    => (int) $position['contact-information'] + 1,
			'--kps-order-address' => (int) $position['shipping-address'],
			'--kp-order-shipping' => (int) $position['shipping-methods'],
			'--kps-order-payment' => (int) $position['payment-methods'],
		);
		$style = '';
		foreach ( $vars as $name => $value ) {
			$style .= $name . ':' . $value . ';';
		}

		return $style;
	}
}

if ( ! function_exists( 'krepling_checkout_studio_enqueue_assets' ) ) {
	/** The Studio stylesheets, only when Studio renders (after the drawer + full-page layers it restyles). */
	function krepling_checkout_studio_enqueue_assets(): void {
		if ( krepling_checkout_studio_rendering() === null ) {
			return;
		}
		$dependency = 'krepling-fullpage-checkout';
		foreach ( array( 'checkout-studio', 'checkout-studio-form' ) as $name ) {
			$path   = "assets/css/$name.css";
			$handle = "krepling-$name";
			wp_enqueue_style(
				$handle,
				KREPLING_PLUGIN_URL . $path,
				array( $dependency ),
				file_exists( KREPLING_PLUGIN_DIR . $path ) ? (string) filemtime( KREPLING_PLUGIN_DIR . $path ) : KREPLING_PLUGIN_VERSION
			);
			$dependency = $handle;
		}
	}
}
