<?php
/**
 * Checkout Studio on the store checkout. Only the page render may fetch a publication.
 * Other requests use the stored copy. The existing full-page checkout owns payment and totals.
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/theme.php';

if (!function_exists('krepling_checkout_studio_is_checkout_page')) {
	/**
	 * Check whether this request targets the checkout page.
	 */
    function krepling_checkout_studio_is_checkout_page(): bool
    {
        return function_exists('is_checkout') && is_checkout()
            && !(function_exists('is_wc_endpoint_url') && (is_wc_endpoint_url('order-pay') || is_wc_endpoint_url('order-received')));
    }
}

if (!function_exists('krepling_checkout_studio_is_checkout_render')) {
    /** Whether this request renders the classic checkout PAGE (front end, not AJAX/REST/cron, not order-pay/-received). */
    function krepling_checkout_studio_is_checkout_render(): bool
    {
        if (is_admin() || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return false;
        }
        if (!function_exists('krepling_is_gateway_frontend_available') || !krepling_is_gateway_frontend_available()) {
            return false;
        }

        return krepling_checkout_studio_is_checkout_page();
    }
}

if (!function_exists('krepling_checkout_studio_live')) {
    /**
     * The publication to render on THIS checkout page {number, digest, document}, or null (memoised).
     *
     * Rejections are reported once: invalid_document / digest_mismatch (the sanitiser refused it) and block_checkout
     * (the store's checkout page is the block checkout, which Studio doesn't render). Subscription carts keep the
     * WooCommerce-form checkout they need (no receipt change).
     */
    function krepling_checkout_studio_live(): ?array
    {
        static $resolved = false;
        static $live = null;
        if ($resolved) {
            return $live;
        }
        $resolved = true;

        if (!krepling_checkout_studio_is_checkout_render()) {
            return null;
        }
        $publication = krepling_checkout_studio_publication(true);
        if ($publication === null) {
            return null;
        }

        // Checked again at render time: the stored copy is never trusted.
        $detail = krepling_checkout_studio_check_publication($publication['document'], $publication['digest']);
        if ($detail === '' && function_exists('krepling_fullpage_checkout_checkout_uses_blocks') && krepling_fullpage_checkout_checkout_uses_blocks()) {
            $detail = 'block_checkout';
        }
        if ($detail !== '') {
            krepling_checkout_studio_note_receipt('REJECTED', $publication, $detail);
            return null;
        }
        if (function_exists('krepling_fullpage_checkout_requires_standard_form') && krepling_fullpage_checkout_requires_standard_form()) {
            return null;
        }

        $live = $publication;

        return $live;
    }
}

if (!function_exists('krepling_checkout_studio_rendering')) {
    /** The document when the full-page checkout is rendering it on this request, else null. */
    function krepling_checkout_studio_rendering(): ?array
    {
        $live = krepling_checkout_studio_live();
        if ($live === null || !function_exists('krepling_fullpage_checkout_active') || !krepling_fullpage_checkout_active()
            || (function_exists('krepling_fullpage_checkout_is_standard_variant') && krepling_fullpage_checkout_is_standard_variant())) {
            return null;
        }

        return $live['document'];
    }
}

if (!function_exists('krepling_checkout_studio_stored_document')) {
    /** The stored live document when it is valid (no fetch: for requests other than the checkout render), else null. */
    function krepling_checkout_studio_stored_document(): ?array
    {
        static $document = false;
        if ($document === false) {
            $publication = krepling_checkout_studio_publication(false);
            $document = $publication !== null && $publication['valid']
                && krepling_checkout_studio_check_publication($publication['document'], $publication['digest']) === ''
                ? $publication['document'] : null;
        }

        return $document;
    }
}

if (!function_exists('krepling_checkout_studio_row')) {
    /** The first row of $type, or null. */
    function krepling_checkout_studio_row(array $document, string $type): ?array
    {
        foreach ($document['components'] as $row) {
            if ($row['type'] === $type) {
                return $row;
            }
        }

        return null;
    }
}

if (!function_exists('krepling_checkout_studio_form_rows')) {
	/**
	 * Leave space between sections for the native sign-in row.
	 *
	 * @param array $document Validated checkout document.
	 */
    function krepling_checkout_studio_form_rows(array $document): Generator
    {
        foreach (krepling_checkout_studio_rows($document['components'], 'form') as $index => $row) {
            yield $index * 10 => $row;
        }
    }
}

if (!function_exists('krepling_checkout_studio_forces_fullpage')) {
    /**
     * Filter krepling_fullpage_checkout_forced: a live publication renders the checkout as the full page.
     *
     * @param bool $forced Whether something else already forces the full page.
     * @return bool
     */
    function krepling_checkout_studio_forces_fullpage($forced)
    {
        return (bool) $forced || krepling_checkout_studio_live() !== null;
    }
}

if (!function_exists('krepling_checkout_studio_replaces_display_mode')) {
    /**
     * Whether a live publication replaces the configured display mode here. On the checkout page: the render decision.
     * Elsewhere (the drawer launcher on product/cart pages): the stored copy, so shoppers reach the Studio checkout.
     */
    function krepling_checkout_studio_replaces_display_mode(): bool
    {
        if (krepling_checkout_studio_is_checkout_render()) {
            return krepling_checkout_studio_live() !== null;
        }
        if (function_exists('krepling_fullpage_checkout_checkout_uses_blocks') && krepling_fullpage_checkout_checkout_uses_blocks()) {
            return false;
        }

        return !is_admin() && krepling_checkout_studio_stored_document() !== null;
    }

    /**
     * Filters krepling_drawer_checkout_should_boot / krepling_drawer_show_buy_now.
     *
     * @param bool $enabled Whether the drawer (or its Buy now button) would show.
     * @return bool
     */
    function krepling_checkout_studio_disable_drawer($enabled)
    {
        return (bool) $enabled && !krepling_checkout_studio_replaces_display_mode();
    }

    /**
     * Filter body_class: the inline (legacy) layout's body class must not restyle the Studio full page.
     *
     * @param string[] $classes Body classes. Non-arrays pass through unchanged.
     * @return string[]
     */
    function krepling_checkout_studio_body_class($classes)
    {
        if (!is_array($classes) || krepling_checkout_studio_rendering() === null) {
            return $classes;
        }

        return array_values(array_diff($classes, ['kp-checkout-inline']));
    }
}

if ( ! function_exists( 'krepling_checkout_studio_section_heading' ) ) {
	/** Native section names and their published components. */
	function krepling_checkout_studio_section_types(): array {
		return array(
			'express'  => 'express-checkout',
			'contact'  => 'contact-information',
			'delivery' => 'shipping-address',
			'shipping' => 'shipping-methods',
			'payment'  => 'payment-methods',
		);
	}

	/**
	 * Filter krepling_checkout_section_heading: the native heading from the published document.
	 *
	 * @param string $heading Default heading.
	 * @param string $section Native section name.
	 * @return string
	 */
	function krepling_checkout_studio_section_heading( $heading, $section = '' ) {
		$heading  = (string) $heading;
		$section  = (string) $section;
		$document = krepling_checkout_studio_rendering();
		$types    = krepling_checkout_studio_section_types();
		if ( null === $document || ! isset( $types[ $section ] ) ) {
			return $heading;
		}
		$row  = krepling_checkout_studio_row( $document, $types[ $section ] );
		$text = $row['props']['heading'] ?? $heading;
		// The default document keeps the untitled wallet and the localized Shipping label.
		$defaults = array(
			'express'  => 'Express checkout',
			'shipping' => 'Shipping method',
		);

		return ( $defaults[ $section ] ?? null ) === $text ? $heading : $text;
	}

    /**
     * Filter krepling_fullpage_checkout_summary_heading: the order-summary heading.
     *
     * @param string $heading Default heading.
     * @return string
     */
    function krepling_checkout_studio_summary_heading($heading)
    {
        $document = krepling_checkout_studio_rendering();
        $row = $document !== null ? krepling_checkout_studio_row($document, 'order-summary') : null;

        return (string) ($row['props']['heading'] ?? $heading);
    }

    /**
     * Filter krepling_checkout_pay_button_label: `pay` keeps today's "Pay {total}" (the default document changes
     * nothing); `complete` / `place` → "Complete order" / "Place order".
     *
     * @param string $label Default label.
     * @return string
     */
    function krepling_checkout_studio_pay_button_label($label)
    {
        $label = (string) $label;
        $document = krepling_checkout_studio_rendering();
        $row = $document !== null ? krepling_checkout_studio_row($document, 'pay-button') : null;
        if ($row === null) {
            return $label;
        }
        if ($row['props']['label'] === 'complete') {
            return __('Complete order', 'krepling-pay-for-woocommerce');
        }

        return $row['props']['label'] === 'place' ? __('Place order', 'krepling-pay-for-woocommerce') : $label;
    }
}
