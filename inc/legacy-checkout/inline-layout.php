<?php
/**
 * "Inline (classic layout)" checkout display (`checkout_display_mode` = 'legacy').
 *
 * The Krepling panel is styled as a fixed slide-in sheet by default (legacy
 * index.css): the drawer and full-page modes restyle it inside their own
 * containers. In the classic layout it sits in WooCommerce's payment box on the
 * checkout page, and as a fixed sheet it covered the right side of the page
 * (a bottom sheet on phones) with no way back to the other payment methods, so
 * it looked like the slide-in drawer (KRPL-775). This body class lets
 * index.css keep it in the page flow, inside the payment box.
 */
defined('ABSPATH') || exit;

if (!defined('KREPLING_INLINE_LAYOUT_BODY_CLASS')) {
    define('KREPLING_INLINE_LAYOUT_BODY_CLASS', 'kp-checkout-inline');
}

if (!function_exists('krepling_inline_layout_body_class')) {
    /**
     * Adds `kp-checkout-inline` to <body> when the checkout display is the
     * classic inline layout.
     *
     * @param string[] $classes
     * @return string[]
     */
    function krepling_inline_layout_body_class($classes)
    {
        $classes = is_array($classes) ? $classes : [];

        if (!function_exists('krepling_get_checkout_display_mode') || krepling_get_checkout_display_mode() !== 'legacy') {
            return $classes;
        }

        if (!in_array(KREPLING_INLINE_LAYOUT_BODY_CLASS, $classes, true)) {
            $classes[] = KREPLING_INLINE_LAYOUT_BODY_CLASS;
        }

        return $classes;
    }
}

add_filter('body_class', 'krepling_inline_layout_body_class');
