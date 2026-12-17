<?php
if (!defined('ABSPATH')) exit;

/*
 * Who may read Kora's store endpoints (GET krepling-aria/v1/catalog, /counts, /pages, /policies, /widget; registered in
 * aria.php).
 */

// The header the relay sends this store's store-read key in: hex HMAC-SHA256(relay admin secret, "store-read:<token>"),
// worked out by the relay (lib/store-api.mjs storeReadKey) and the gateway, which pushes it here (demo-bridge.php,
// saved as KREPLING_ARIA_STORE_KEY_SETTING).
const KREPLING_ARIA_STORE_KEY_HEADER  = 'X-Kora-Store-Key';
const KREPLING_ARIA_STORE_KEY_SETTING = 'aria_store_key';
// The only shape a store-read key is accepted in (and saved in): 64 lower-case hex characters.
const KREPLING_ARIA_STORE_KEY_PATTERN = '/^[a-f0-9]{64}$/';

/**
 * Permission callback of Kora's store reads:
 * - the relay, with this store's store-read key (KREPLING_ARIA_STORE_KEY_HEADER), whether Kora is on or off. While she
 *   is being set up (or switched off) the relay reads the store for the merchant portal's "What Kora knows" and
 *   "Try as a shopper". The key comes with the gateway's settings push and is never printed in a page.
 * - the holder of the Kora token, only while Kora is on. That token is printed in every storefront page
 *   (kreplingAria.token), so it is public once Kora has been live: switching Kora off closes these reads to it.
 *
 * @return true|WP_Error
 */
function krepling_aria_store_read_permission(WP_REST_Request $request) {
    $settings = get_option('woocommerce_krepling_settings', []);
    $settings = is_array($settings) ? $settings : [];
    $storeKey = (string) ($request->get_header(KREPLING_ARIA_STORE_KEY_HEADER) ?? '');
    if (krepling_aria_secret_matches((string) ($settings[KREPLING_ARIA_STORE_KEY_SETTING] ?? ''), $storeKey)) {
        return true;
    }
    if (($settings['aria_enabled'] ?? 'no') !== 'yes') {
        return new WP_Error('krepling_aria_disabled', 'Kora is not enabled on this store.', ['status' => 403]);
    }
    $storedToken = (string) ($settings['aria_token'] ?? '');
    if ($storedToken === '') {
        return new WP_Error('krepling_aria_not_configured', 'Kora token is not configured.', ['status' => 403]);
    }
    if (!krepling_aria_secret_matches($storedToken, krepling_aria_request_token($request))) {
        return new WP_Error('krepling_aria_forbidden', 'Invalid or missing Kora token.', ['status' => 403]);
    }
    return true;
}

/**
 * The Kora token the caller sent, as Authorization: Bearer or ?token=, so both browser-embedded scripts (which receive
 * the token via wp_localize_script) and the voice relay can call without a WooCommerce session nonce.
 */
function krepling_aria_request_token(WP_REST_Request $request) {
    $authHeader = (string) ($request->get_header('Authorization') ?? '');
    if (strncmp($authHeader, 'Bearer ', 7) === 0 && strlen($authHeader) > 7) {
        return substr($authHeader, 7);
    }
    return (string) ($request->get_param('token') ?? '');
}

/** A stored secret and the one sent match; nothing matches a secret that was never saved. */
function krepling_aria_secret_matches($stored, $provided) {
    return $stored !== '' && $provided !== '' && hash_equals($stored, $provided);
}

/**
 * Permission callback of POST krepling-aria/v1/configure: the shared secret in X-Krepling-Secret when
 * KREPLING_ARIA_CONFIGURE_SECRET is set in wp-config.php, otherwise a signed-in user who manages WooCommerce.
 *
 * @param string|null $secret the shared secret; null (as WordPress calls it): KREPLING_ARIA_CONFIGURE_SECRET
 */
function krepling_aria_configure_permission(WP_REST_Request $request, $secret = null) {
    if ($secret === null) {
        $secret = defined('KREPLING_ARIA_CONFIGURE_SECRET') ? (string) KREPLING_ARIA_CONFIGURE_SECRET : '';
    }
    if ($secret === '') {
        return current_user_can('manage_woocommerce');
    }
    return krepling_aria_secret_matches($secret, (string) ($request->get_header('X-Krepling-Secret') ?? ''));
}
