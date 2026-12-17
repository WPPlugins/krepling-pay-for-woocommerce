<?php
if (!defined('ABSPATH')) exit;

/*
 * Where Kora appears (the aria_scope setting). The portal's Kora screen saves 'store' (Every page), 'shopping'
 * (Cart & checkout) or 'checkout' (Checkout only); 'cart' is the older name for 'shopping'. An empty or unknown value
 * is the checkout only.
 */

// Where Kora appears when the store has no choice saved: every page, the portal's default (KreplingPay-merchant-admin
// koraDraft.ts KORA_DEFAULTS), which its Publish sends. A store set up before this version keeps the checkout only
// (krepling_aria_keep_scope_on_upgrade).
const KREPLING_ARIA_DEFAULT_SCOPE = 'store';
// The scope written once for stores set up before this version, and the option that says it has been done.
const KREPLING_ARIA_LEGACY_SCOPE         = 'checkout';
const KREPLING_ARIA_SCOPE_UPGRADE_OPTION = 'krepling_aria_scope_kept';

add_action('init', 'krepling_aria_keep_scope_on_upgrade');

/** The saved scope, or the default when none is saved. */
function krepling_aria_scope_setting($settings) {
    return $settings['aria_scope'] ?? KREPLING_ARIA_DEFAULT_SCOPE;
}

/**
 * Before this version a store with no "Where Kora appears" saved had Kora on the checkout only; now no choice means
 * every page. So, once, a store that already has Krepling settings and no choice saved gets 'checkout' written, and
 * keeps Kora where she was until the merchant picks another place. A store set up after this runs gets the new default.
 */
function krepling_aria_keep_scope_on_upgrade() {
    if (get_option(KREPLING_ARIA_SCOPE_UPGRADE_OPTION)) return;
    $settings = get_option('woocommerce_krepling_settings');
    if (is_array($settings) && !array_key_exists('aria_scope', $settings)) {
        $settings['aria_scope'] = KREPLING_ARIA_LEGACY_SCOPE;
        update_option('woocommerce_krepling_settings', $settings);
    }
    update_option(KREPLING_ARIA_SCOPE_UPGRADE_OPTION, 'yes');
}

/** Drops the upgrade marker (on uninstall). */
function krepling_aria_scope_forget_upgrade() {
    delete_option(KREPLING_ARIA_SCOPE_UPGRADE_OPTION);
}

/** Is this page one the merchant put Kora on? Anything but the known choices is the checkout only. */
function krepling_aria_scope_includes_page($scope_setting) {
    return match ($scope_setting) {
        'store'              => true,
        'shopping', 'cart'   => (function_exists('is_cart') && is_cart()) || (function_exists('is_checkout') && is_checkout()),
        default              => function_exists('is_checkout') && is_checkout(),
    };
}

/** The scope setting as the relay knows it (kreplingAria.scope). */
function krepling_aria_scope($scope_setting) {
    return match ($scope_setting) {
        'store'            => 'store',
        'shopping', 'cart' => 'shopping',
        default            => 'checkout',
    };
}
