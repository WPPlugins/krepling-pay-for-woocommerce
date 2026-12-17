<?php
/**
 * Native line items and totals for the inline, drawer and full-page checkout.
 *
 * @package Krepling
 */

defined( 'ABSPATH' ) || exit;

$summary_discount = (float) ( $order_summary['discount'] ?? 0 );
$summary_shipping = $sync_destination ? '—' : ( $order_summary['shipping'] ?? '0.00' );
$summary_free     = is_numeric( $summary_shipping ) && 0.0 === (float) $summary_shipping;
$summary_tax      = (float) ( $order_summary['tax'] ?? 0 );
?>
			<section class="kp-legacy-checkout__section kp-legacy-checkout__section--summary" aria-label="<?php esc_attr_e( 'Order summary', 'krepling-pay-for-woocommerce' ); ?>" data-kp-summary-expanded="<?php echo $kp_fullpage_summary ? 'true' : 'false'; ?>">
				<div
					class="kp-legacy-checkout__section-head"
					data-kp-summary-toggle
					role="button"
					tabindex="0"
					aria-controls="kp-order-summary-panel"
					aria-expanded="<?php echo $kp_fullpage_summary ? 'true' : 'false'; ?>"
				>
					<div class="kp-legacy-checkout__summary-head-main">
						<span class="kp-legacy-checkout__summary-bag" aria-hidden="true">
							<svg width="21" height="24" viewBox="0 0 21 24" fill="none" xmlns="http://www.w3.org/2000/svg">
								<path d="M20.3632 22.546L19.6333 0.660004C19.6276 0.482966 19.5532 0.315105 19.4259 0.191925C19.2986 0.0687454 19.1284 -9.20898e-05 18.9513 9.24636e-08H1.4133C1.23617 -9.20898e-05 1.06585 0.0687454 0.938565 0.191925C0.81128 0.315105 0.737004 0.482966 0.73129 0.660004L0.000210958 22.582C-0.00205554 22.673 0.013963 22.7636 0.047208 22.8484C0.0804531 22.9331 0.130271 23.0104 0.193814 23.0756C0.257358 23.1408 0.333326 23.1927 0.417203 23.2281C0.50108 23.2636 0.591161 23.2819 0.682218 23.282H19.6822C19.8631 23.282 20.0366 23.2101 20.1645 23.0822C20.2924 22.9543 20.3642 22.7809 20.3642 22.6C20.3652 22.585 20.3642 22.566 20.3632 22.546ZM1.3873 21.923L2.07321 1.36401H18.2933L18.9782 21.923H1.3873Z" fill="currentColor"/>
								<path d="M14.5671 4.38478C14.4775 4.38465 14.3888 4.40217 14.3059 4.43638C14.223 4.4706 14.1477 4.52084 14.0842 4.58418C14.0208 4.64752 13.9705 4.72274 13.9362 4.80555C13.9018 4.88836 13.8842 4.97711 13.8842 5.06675C13.8842 6.04805 13.4943 6.98917 12.8004 7.68306C12.1065 8.37694 11.1655 8.76677 10.1842 8.76677C9.2029 8.76677 8.26176 8.37694 7.56787 7.68306C6.87399 6.98917 6.48413 6.04805 6.48413 5.06675C6.47737 4.89026 6.40252 4.72326 6.27527 4.60078C6.14801 4.4783 5.97825 4.40989 5.80164 4.40989C5.62502 4.40989 5.45526 4.4783 5.328 4.60078C5.20075 4.72326 5.1259 4.89026 5.11914 5.06675C5.11914 6.41061 5.65302 7.69942 6.60327 8.64967C7.55352 9.59992 8.84231 10.1338 10.1862 10.1338C11.53 10.1338 12.8188 9.59992 13.769 8.64967C14.7193 7.69942 15.2532 6.41061 15.2532 5.06675C15.2532 4.97685 15.2355 4.88786 15.2009 4.80485C15.1664 4.72185 15.1158 4.64649 15.052 4.58311C14.9882 4.51973 14.9126 4.46957 14.8293 4.43553C14.7461 4.40149 14.657 4.38425 14.5671 4.38478Z" fill="currentColor"/>
							</svg>
						</span>
						<p class="kp-legacy-checkout__total">
							<span><?php esc_html_e( 'Total:', 'krepling-pay-for-woocommerce' ); ?></span>
							<strong>
								<span data-kp-summary-total-currency><?php echo esc_html( (string) ( $order_summary['currency_symbol'] ?? '$' ) ); ?></span>
								<span data-kp-summary-total-value><?php echo esc_html( (string) ( $order_summary['total'] ?? '0.00' ) ); ?></span>
							</strong>
						</p>
					</div>
					<div class="kp-legacy-checkout__summary-meta">
						<p class="kp-legacy-checkout__total">
							<span class="screen-reader-text"><?php esc_html_e( 'Toggle order summary', 'krepling-pay-for-woocommerce' ); ?></span>
						</p>
					</div>
				</div>

				<p class="kp-legacy-checkout__status" data-kp-summary-status hidden></p>
				<p class="kp-legacy-checkout__error" data-kp-summary-error hidden></p>

				<div id="kp-order-summary-panel" class="kp-legacy-checkout__summary-panel" data-kp-summary-panel>
					<h3 id="kp-order-summary-title" class="kp-legacy-checkout__summary-panel-title"><?php esc_html_e( 'Order Summary', 'krepling-pay-for-woocommerce' ); ?></h3>
					<?php if ( ! empty( $order_summary['items'] ) && is_array( $order_summary['items'] ) ) : ?>
						<ul class="kp-legacy-checkout__summary-list">
							<?php foreach ( $order_summary['items'] as $index => $item ) : ?>
								<li class="kp-legacy-checkout__summary-item">
									<div class="kp-legacy-checkout__summary-thumb">
										<?php echo wp_kses_post( (string) ( $item['image_html'] ?? '' ) ); ?>
									</div>
									<div class="kp-legacy-checkout__summary-copy">
										<span class="kp-legacy-checkout__summary-name"><?php echo esc_html( $item['name'] ?? '' ); ?></span>
										<span class="kp-legacy-checkout__summary-unit-price">
											<?php esc_html_e( 'Price:', 'krepling-pay-for-woocommerce' ); ?>
											<strong>
												<span data-kp-summary-item-currency="<?php echo esc_attr( (string) $index ); ?>"><?php echo esc_html( (string) ( $order_summary['currency_symbol'] ?? '$' ) ); ?></span>
												<span data-kp-summary-item-unit="<?php echo esc_attr( (string) $index ); ?>"><?php echo esc_html( (string) ( $item['unit_price'] ?? '0.00' ) ); ?></span>
											</strong>
										</span>
									</div>
									<div class="kp-legacy-checkout__summary-qty-wrap">
										<span class="kp-legacy-checkout__summary-qty-pill"><?php echo esc_html( (string) ( $item['quantity'] ?? 0 ) ); ?></span>
									</div>
									<strong class="kp-legacy-checkout__summary-line-total">
										<span data-kp-summary-item-currency="<?php echo esc_attr( (string) $index ); ?>"><?php echo esc_html( (string) ( $order_summary['currency_symbol'] ?? '$' ) ); ?></span>
										<span data-kp-summary-item-total="<?php echo esc_attr( (string) $index ); ?>"><?php echo esc_html( (string) ( $item['line_total'] ?? '0.00' ) ); ?></span>
									</strong>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php else : ?>
						<p class="kp-legacy-checkout__muted"><?php esc_html_e( 'Your cart summary will appear here.', 'krepling-pay-for-woocommerce' ); ?></p>
					<?php endif; ?>

					<dl class="kp-legacy-checkout__summary-totals" data-kp-summary-totals>
						<div class="kp-legacy-checkout__summary-total-row">
							<dt><?php esc_html_e( 'Subtotal', 'krepling-pay-for-woocommerce' ); ?></dt>
							<dd>
								<span data-kp-summary-row-currency="subtotal"><?php echo esc_html( (string) ( $order_summary['currency_symbol'] ?? '$' ) ); ?></span>
								<span data-kp-summary-row-value="subtotal"><?php echo esc_html( (string) ( $order_summary['subtotal'] ?? '0.00' ) ); ?></span>
							</dd>
						</div>
						<div class="kp-legacy-checkout__summary-total-row"<?php echo $summary_discount > 0 ? '' : ' hidden'; ?>>
							<dt><?php esc_html_e( 'Discount', 'krepling-pay-for-woocommerce' ); ?></dt>
							<dd>
								<span data-kp-summary-row-currency="discount"><?php echo esc_html( (string) ( $order_summary['currency_symbol'] ?? '$' ) ); ?></span>
								<span data-kp-summary-row-value="discount"><?php echo esc_html( (string) ( $order_summary['discount'] ?? '0.00' ) ); ?></span>
							</dd>
						</div>
						<div class="kp-legacy-checkout__summary-total-row"<?php echo $show_summary_shipping ? '' : ' hidden'; ?>>
							<dt><?php echo esc_html( (string) apply_filters( 'krepling_checkout_section_heading', __( 'Shipping', 'krepling-pay-for-woocommerce' ), 'shipping' ) ); ?></dt>
							<dd>
								<span data-kp-summary-row-currency="shipping"<?php echo $summary_free || $sync_destination ? ' hidden' : ''; ?>><?php echo esc_html( (string) ( $order_summary['currency_symbol'] ?? '$' ) ); ?></span>
								<span data-kp-summary-row-value="shipping"<?php echo $summary_free ? ' hidden' : ''; ?>><?php echo esc_html( (string) $summary_shipping ); ?></span>
								<span class="kp-legacy-checkout__summary-free" data-kp-summary-row-free="shipping"<?php echo $summary_free ? '' : ' hidden'; ?>><?php esc_html_e( 'Free', 'krepling-pay-for-woocommerce' ); ?></span>
							</dd>
						</div>
						<div class="kp-legacy-checkout__summary-total-row"<?php echo $summary_tax > 0 ? '' : ' hidden'; ?>>
							<dt><?php esc_html_e( 'Tax', 'krepling-pay-for-woocommerce' ); ?></dt>
							<dd>
								<span data-kp-summary-row-currency="tax"><?php echo esc_html( (string) ( $order_summary['currency_symbol'] ?? '$' ) ); ?></span>
								<span data-kp-summary-row-value="tax"><?php echo esc_html( (string) ( $order_summary['tax'] ?? '0.00' ) ); ?></span>
							</dd>
						</div>
						<div class="kp-legacy-checkout__summary-total-row kp-legacy-checkout__summary-total-row--grand">
							<dt><?php esc_html_e( 'Total', 'krepling-pay-for-woocommerce' ); ?></dt>
							<dd>
								<span data-kp-summary-row-currency="total"><?php echo esc_html( (string) ( $order_summary['currency_symbol'] ?? '$' ) ); ?></span>
								<span data-kp-summary-row-value="total"><?php echo esc_html( (string) ( $order_summary['total'] ?? '0.00' ) ); ?></span>
							</dd>
						</div>
					</dl>
					<?php if ( $kp_nudge_gift && ! $uses_standard_checkout ) : ?>
						<label class="kp-legacy-checkout__gift-row">
							<input type="checkbox" name="kp_order_is_gift" value="1" data-kp-gift-checkbox>
							<?php esc_html_e( 'This order is a gift', 'krepling-pay-for-woocommerce' ); ?>
						</label>
					<?php endif; ?>
				</div>
			</section>
