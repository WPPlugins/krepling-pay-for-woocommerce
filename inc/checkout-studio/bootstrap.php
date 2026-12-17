<?php
/**
 * Checkout Studio (WooCommerce side): the store pulls its merchant's live Studio publication from Krepling services
 * and renders it on its own checkout page. Studio only changes presentation; payments, totals, coupons, shipping and
 * address search work exactly as without it, and a store without a live publication is not changed at all.
 *
 *   document.php    sanitiser for `krepling.checkout-studio/1` (pure functions)
 *   client.php      fetch + 30 s cache in the krepling_checkout_studio_publication option
 *   receipt.php     APPLIED / REJECTED receipts, one background event each
 *   render.php      render gate, display mode, section order, headings and pay label
 *   theme.php       screen attributes, CSS variables and stylesheet
 *   components.php  delivery instructions, custom text, trust badges, free-shipping progress
 *   order.php       delivery note → customer note, thank-you copy on the order-received page
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/document.php';
require_once __DIR__ . '/client.php';
require_once __DIR__ . '/receipt.php';
require_once __DIR__ . '/render.php';
require_once __DIR__ . '/components.php';
require_once __DIR__ . '/order.php';

// Background events.
add_action('krepling_checkout_studio_refresh', 'krepling_checkout_studio_background_refresh');
add_action('krepling_checkout_studio_send_receipt', 'krepling_checkout_studio_send_receipt');

// The live publication takes the checkout page over as the full page, whatever the display mode.
add_filter('krepling_fullpage_checkout_forced', 'krepling_checkout_studio_forces_fullpage');
add_filter('krepling_drawer_checkout_should_boot', 'krepling_checkout_studio_disable_drawer', 20);
add_filter('krepling_drawer_show_buy_now', 'krepling_checkout_studio_disable_drawer', 20);
add_filter('body_class', 'krepling_checkout_studio_body_class', 20);

// Presentation on the full-page checkout.
add_action('wp_enqueue_scripts', 'krepling_checkout_studio_enqueue_assets', 46);
add_filter('krepling_fullpage_checkout_screen_attributes', 'krepling_checkout_studio_screen_attributes');
add_filter('krepling_fullpage_checkout_summary_heading', 'krepling_checkout_studio_summary_heading');
add_filter('krepling_checkout_section_heading', 'krepling_checkout_studio_section_heading', 10, 2);
add_filter('krepling_checkout_pay_button_label', 'krepling_checkout_studio_pay_button_label');
add_action('krepling_checkout_form_sections', 'krepling_checkout_studio_render_form_sections');
add_action('krepling_fullpage_checkout_after_actions', 'krepling_checkout_studio_render_after_actions');
add_action('krepling_fullpage_checkout_summary_after', 'krepling_checkout_studio_render_summary_after');
add_action( 'rest_api_init', 'krepling_checkout_studio_register_progress' );
add_filter('woocommerce_update_order_review_fragments', 'krepling_checkout_studio_fragments');
add_filter('woocommerce_add_to_cart_fragments', 'krepling_checkout_studio_fragments');

// The order and the order-received page.
add_action('krepling_checkout_order_prepared', 'krepling_checkout_studio_save_customer_note');
add_filter('krepling_order_received_copy', 'krepling_checkout_studio_order_received_copy', 10, 2);
