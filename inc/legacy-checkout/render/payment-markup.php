<?php
defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'krepling_get_new_legacy_payment_markup' ) ) {
	/**
	 * Render checkout with an optional separate summary slot.
	 *
	 * @param callable|null $collect_summary Full-page render callback.
	 */
	function krepling_get_new_legacy_payment_markup( ?callable $collect_summary = null ): string {
		$kp_fullpage_summary = null !== $collect_summary;

		$viewModel = krepling_new_legacy_checkout_view_model();

		ob_start();
		include __DIR__ . '/../templates/payment-shell.php';
		return (string) ob_get_clean();
	}
}

/**
 * Whether the Krepling address drives the WooCommerce cart destination (Store API
 * cart/update-customer) and gates Pay on a confirmed shipping rate.
 *
 * Only on the self-contained checkout of a cart that ships, with the Krepling
 * address section shown. With the merchant's "Hide Address" setting the address
 * comes from WooCommerce's own fields, so there is nothing to sync or wait for.
 *
 * @param array        $checkout View-model checkout flags.
 * @param WC_Cart|null $cart     Current cart.
 * @return bool
 */
function krepling_checkout_syncs_destination( $checkout, $cart ) {
	$checkout = is_array( $checkout ) ? $checkout : array();
	if ( isset( $checkout['show_address_section'] ) && empty( $checkout['show_address_section'] ) ) {
		return false;
	}
	if ( ! empty( $checkout['uses_standard_checkout'] ) || ! empty( $checkout['is_pay_page'] ) ) {
		return false;
	}
	return $cart instanceof WC_Cart && krepling_checkout_requires_shipping_rate( $cart );
}

/**
 * WooCommerce reports no shipping when zero methods are configured. Physical
 * products in that cart still need a shipping method before Krepling can take payment.
 *
 * @param WC_Cart $cart Current cart.
 */
function krepling_checkout_requires_shipping_rate( WC_Cart $cart ): bool {
	if ( $cart->needs_shipping() ) {
		return true;
	}
	if ( ! function_exists( 'wc_get_shipping_method_count' ) || ! wc_shipping_enabled() || 0 !== wc_get_shipping_method_count( true ) ) {
		return false;
	}
	foreach ( $cart->get_cart_contents() as $item ) {
		if ( $item['data']->needs_shipping() ) {
			return true;
		}
	}
	return false;
}

/**
 * Match both WooCommerce addresses without changing account preferences.
 *
 * @param array $cards    Saved address cards.
 * @param array $customer Current cart addresses.
 */
function krepling_checkout_session_address_id( array $cards, array $customer ): int {
	if ( empty( $customer['shipping']['line1'] ) ) {
		return 0;
	}

	$match = 0;
	foreach ( $cards as $card ) {
		$shipping          = $card['shipping'];
		$billing           = array_filter( $card['billing'] ) ? $card['billing'] : $shipping;
		$shipping['state'] = krepling_new_legacy_checkout_state_name( $shipping['country'], $shipping['state'] );
		$billing['state']  = krepling_new_legacy_checkout_state_name( $billing['country'], $billing['state'] );
		if ( $shipping !== $customer['shipping'] || $billing !== $customer['billing'] ) {
			continue;
		}
		if ( $match ) {
			return 0;
		}
		$match = (int) $card['id'];
	}
	return $match;
}

/**
 * The checkout form sections, in document order.
 *
 * Listeners of `krepling_checkout_form_sections` (Checkout Studio) get an $emit
 * callback: emit a native key ('contact', 'delivery', 'shipping', 'payment') to place that
 * native section, or a Closure to render extra markup at that point. Each native
 * section appears once; whatever is not emitted follows in the default order.
 * The guest identifier stays paired with Contact.
 *
 * @param string[] $contact_sections Order of the contact and identifier sections.
 *
 * @return array<string|Closure> Native section keys or render callbacks.
 */
function krepling_checkout_form_order( array $contact_sections = array( 'auth', 'contact' ) ): array {
	$remaining = array(
		'contact'  => $contact_sections,
		'delivery' => array( 'delivery' ),
		'shipping' => array( 'shipping' ),
		'payment'  => array( 'payment' ),
	);
	$order     = array();
	$emit      = static function ( $section ) use ( &$order, &$remaining ) {
		if ( $section instanceof Closure ) {
			$order[] = $section;
		} elseif ( is_string( $section ) && isset( $remaining[ $section ] ) ) {
			array_push( $order, ...$remaining[ $section ] );
			unset( $remaining[ $section ] );
		}
	};
	do_action( 'krepling_checkout_form_sections', $emit );
	foreach ( array_keys( $remaining ) as $key ) {
		$emit( $key );
	}
	return $order;
}

/**
 * Render the single guest name and its validation message.
 *
 * @param array  $contact Guest checkout defaults.
 * @param string $placeholder Localized prompt for this layout.
 */
function krepling_checkout_guest_name( array $contact, string $placeholder ): void {
	$first = (string) ( $contact['first_name'] ?? '' );
	$last  = (string) ( $contact['last_name'] ?? '' );
	$name  = trim( implode( ' ', array_filter( array( $first, $last ) ) ) );
	?>
	<div id="full_name_feild" class="kp-legacy-checkout__field kp-legacy-checkout__field--wide kp-legacy-checkout__guest-full-name-field">
		<label for="first_last"><?php esc_html_e( 'Full Name', 'krepling-pay-for-woocommerce' ); ?></label>
		<input id="first_last" type="text" class="kp-legacy-checkout__input filladdress-input"
			autocomplete="name" placeholder="<?php echo esc_attr( $placeholder ); ?>"
			value="<?php echo esc_attr( $name ); ?>" data-kp-contact-full-name>
		<p class="kp-legacy-checkout__error kp-legacy-checkout__error--below" data-kp-contact-error hidden></p>
	</div>
	<?php
}

/**
 * Render directly unless the full page owns the summary slot.
 *
 * @param callable|null $collect Full-page collector.
 * @param Closure       $render Native markup with context-specific escaping.
 */
function krepling_checkout_summary_part( ?callable $collect, Closure $render ): void {
	if ( $collect ) {
		$collect( $render );
	} else {
		$render();
	}
}

/**
 * Native shipping options are populated from the Store API after address confirmation.
 *
 * @param int $session_address_id Saved address matching the current WooCommerce session.
 */
function krepling_checkout_shipping_options( int $session_address_id ): void {
	?>
	<section class="kp-legacy-checkout__section" data-free="<?php esc_attr_e( 'Free', 'krepling-pay-for-woocommerce' ); ?>"
		data-kp-rates="<?php echo esc_attr( wp_json_encode( WC()->session->get( 'kp_shipping_choices', array() ) ) ); ?>">
		<div class="kp-legacy-checkout__section-head"><h3><?php echo esc_html( (string) apply_filters( 'krepling_checkout_section_heading', __( 'Shipping method', 'krepling-pay-for-woocommerce' ), 'shipping' ) ); ?></h3></div>
		<div role="status" data-kp-destination="<?php echo esc_url( rest_url( 'wc/store/v1/cart/update-customer' ) ); ?>"
			data-session-address="<?php echo esc_attr( (string) $session_address_id ); ?>"
			data-has-rate="<?php echo array_filter( (array) WC()->session->get( 'chosen_shipping_methods' ) ) ? '1' : '0'; ?>"
			data-cart="<?php echo esc_url( rest_url( 'wc/store/v1/cart' ) ); ?>"
			data-select-rate="<?php echo esc_url( rest_url( 'wc/store/v1/cart/select-shipping-rate' ) ); ?>"
			data-cart-nonce="<?php echo esc_attr( wp_create_nonce( 'wc_store_api' ) ); ?>"
			data-rest-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>" hidden>
			<span></span>
			<button type="button" hidden><?php esc_html_e( 'Retry shipping', 'krepling-pay-for-woocommerce' ); ?></button>
		</div>
		<div hidden></div>
	</section>
	<?php
}
