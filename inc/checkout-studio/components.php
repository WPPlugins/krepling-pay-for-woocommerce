<?php
/**
 * Render the validated form in document order, plus the summary and after-action slots.
 * Native controls come from the checkout template. The delivery note remains an order field.
 */

defined('ABSPATH') || exit;

if ( ! function_exists( 'krepling_checkout_studio_render_form_sections' ) ) {
	/**
	 * Render optional rows in the form column.
	 *
	 * @param callable|null $emit Native layout collector.
	 */
	function krepling_checkout_studio_render_form_sections( ?callable $emit = null ): void {
		$document = krepling_checkout_studio_rendering();
		if ( null === $document ) {
			return;
		}
		$sections = array_flip( krepling_checkout_studio_section_types() );
		foreach ( krepling_checkout_studio_form_rows( $document ) as $order => $row ) {
			if ( ! $row['visible'] ) {
				continue;
			}
			if ( $emit && isset( $sections[ $row['type'] ] ) ) {
				$emit( $sections[ $row['type'] ] );
				continue;
			}
			$render = static function () use ( $row, $order ): void {
				if ( 'delivery-instructions' === $row['type'] ) {
					krepling_checkout_studio_render_delivery_instructions( $row, $order );
				} elseif ( 'custom-text' === $row['type'] ) {
					krepling_checkout_studio_render_custom_text( $row, $order );
				}
			};
			$emit ? $emit( $render ) : $render();
		}
	}
}

if (!function_exists('krepling_checkout_studio_render_delivery_instructions')) {
    /** The delivery-instructions field (payments.js sends it as kp_customer_note; order.php saves it). */
    function krepling_checkout_studio_render_delivery_instructions(array $row, int $order): void
    {
        $id = 'kp-studio-note-' . $row['id'];
        ?>
        <section class="kp-legacy-checkout__section kp-studio-row kp-studio-delivery" style="order:<?php echo (int) $order; ?>" data-kp-studio-row="<?php echo esc_attr($row['id']); ?>">
            <div class="kp-legacy-checkout__field kp-legacy-checkout__field--wide">
                <label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($row['props']['label']); ?></label>
                <textarea
                    id="<?php echo esc_attr($id); ?>"
                    class="kp-legacy-checkout__input"
                    name="kp_customer_note"
                    rows="3"
                    maxlength="<?php echo (int) KREPLING_CHECKOUT_STUDIO_NOTE_MAX; ?>"
                    placeholder="<?php echo esc_attr($row['props']['placeholder']); ?>"
                    data-kp-customer-note
                ></textarea>
            </div>
        </section>
        <?php
    }
}

if (!function_exists('krepling_checkout_studio_render_custom_text')) {
    /** A custom-text line; tone → kp-studio-text--plain|muted|highlight. */
    function krepling_checkout_studio_render_custom_text(array $row, ?int $order = null): void
    {
        printf(
            '<p class="kp-studio-row kp-studio-text kp-studio-text--%1$s"%2$s data-kp-studio-row="%3$s">%4$s</p>',
            esc_attr($row['props']['tone']),
            $order === null ? '' : ' style="order:' . (int) $order . '"',
            esc_attr($row['id']),
            esc_html($row['props']['text'])
        );
    }
}

if (!function_exists('krepling_checkout_studio_render_after_actions')) {
    /** Action krepling_fullpage_checkout_after_actions: trust badges + custom text under the pay button. */
    function krepling_checkout_studio_render_after_actions(): void
    {
        $document = krepling_checkout_studio_rendering();
        $rows = null === $document ? [] : array_filter(
            krepling_checkout_studio_rows($document['components'], 'after-action'),
            static fn(array $row): bool => $row['visible']
        );
        if ($rows === []) {
            return;
        }
        $icons = ['secure-payment' => '🔒', 'free-returns' => '🔄', 'buyer-protection' => '🛡'];

        echo '<div class="kp-studio-after-action">';
        foreach ($rows as $row) {
            if ($row['type'] === 'custom-text') {
                krepling_checkout_studio_render_custom_text($row);
                continue;
            }
            if ($row['type'] !== 'trust-badges') {
                continue;
            }
            echo '<ul class="kp-studio-row kp-studio-badges" data-kp-studio-row="' . esc_attr($row['id']) . '">';
            foreach ($row['props']['badges'] as $badge) {
                printf(
                    '<li class="kp-studio-badge kp-studio-badge--%1$s"><span class="kp-studio-badge__icon" aria-hidden="true">%2$s</span>%3$s</li>',
                    esc_attr($badge['kind']),
                    esc_html($icons[$badge['kind']]),
                    esc_html($badge['label'])
                );
            }
            echo '</ul>';
        }
        echo '</div>';
    }
}

require_once __DIR__ . '/shipping-progress.php';

if ( ! function_exists( 'krepling_checkout_studio_free_shipping_markup' ) ) {
	/**
	 * Keep a fragment target even without a current message.
	 *
	 * @param array|null $document Live publication.
	 */
	function krepling_checkout_studio_free_shipping_markup( ?array $document ): string {
		$row = null !== $document ? krepling_checkout_studio_row( $document, 'free-shipping-progress' ) : null;
		if ( ! $row || ! $row['visible'] || ! WC()->cart?->needs_shipping() ) {
			return '';
		}
		$state = krepling_checkout_studio_free_shipping_state( $row['props'] );

		return sprintf(
			'<div class="kp-studio-row kp-studio-freeship%1$s" data-kp-studio-free-shipping data-kp-studio-row="%2$s" data-kp-cart-progress="krepling-progress"%5$s>'
			. '<p class="kp-studio-freeship__message">%3$s</p>'
			. '<div class="kp-studio-freeship__bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="%4$d"><span style="width:%4$d%%"></span></div>'
			. '</div>',
			100 === ( $state['percent'] ?? 0 ) ? ' is-reached' : '',
			esc_attr( $row['id'] ),
			$state['message'] ?? '',
			$state['percent'] ?? 0,
			null === $state ? ' hidden' : ''
		);
	}
}

if ( ! function_exists( 'krepling_checkout_studio_render_summary_after' ) ) {
	/** Keep progress values that the default WordPress post filter would remove. */
	function krepling_checkout_studio_render_summary_after(): void {
		$markup = krepling_checkout_studio_free_shipping_markup( krepling_checkout_studio_rendering() );
		if ( '' === $markup ) {
			return;
		}
		$allowed         = wp_kses_allowed_html( 'post' );
		$allowed['div']  = $allowed['div'] ?? array();
		$allowed['div'] += array(
			'aria-valuemin' => true,
			'aria-valuemax' => true,
			'aria-valuenow' => true,
		);
		echo wp_kses( $markup, $allowed );
	}
}

if ( ! function_exists( 'krepling_checkout_studio_fragments' ) ) {
	/**
	 * Replace stale progress on cart and order review updates without fetching a publication.
	 *
	 * @param mixed $fragments WooCommerce fragments.
	 */
	function krepling_checkout_studio_fragments( mixed $fragments ): mixed {
		if ( ! is_array( $fragments ) ) {
			return $fragments;
		}
		$document = krepling_checkout_studio_stored_document();
		if ( null !== $document && krepling_checkout_studio_row( $document, 'free-shipping-progress' ) ) {
			$markup = krepling_checkout_studio_free_shipping_markup( $document );
			$fragments['div[data-kp-studio-free-shipping]'] = '' !== $markup ? $markup : '<div data-kp-studio-free-shipping hidden></div>';
		}

		return $fragments;
	}
}

if ( ! function_exists( 'krepling_checkout_studio_register_progress' ) ) {
	/** Attach presentation data to the existing Woo cart response, without sending HTML to the JS renderer. */
	function krepling_checkout_studio_register_progress(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		$document = krepling_checkout_studio_stored_document();
		$row      = $document ? krepling_checkout_studio_row( $document, 'free-shipping-progress' ) : null;
		if ( ! $row || ! $row['visible'] ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'      => Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
				'namespace'     => 'krepling-progress',
				'data_callback' => static function () use ( $row ): array {
					$state = WC()->cart->needs_shipping() ? krepling_checkout_studio_free_shipping_state( $row['props'] ) : null;
					if ( ! $state ) {
						return array();
					}
					$state['message'] = html_entity_decode( wp_strip_all_tags( $state['message'] ), ENT_QUOTES, 'UTF-8' );
					return $state;
				},
			)
		);
	}
}
