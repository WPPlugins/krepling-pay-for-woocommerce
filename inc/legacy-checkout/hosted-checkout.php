<?php
defined('ABSPATH') || exit;

/**
 * "Krepling-hosted page" checkout (display mode: hosted).
 *
 * Unlike drawer/full-page (which render in place on the merchant's own
 * domain), this mode REDIRECTS the shopper to a dedicated Krepling-owned
 * subdomain (KREPLING_HOSTED_CHECKOUT_DOMAIN — a CloudFront distribution
 * reverse-proxying this exact WordPress install) that renders the same
 * full-page checkout, carrying the shopper's cart across via their real WC
 * session cookie.
 *
 * That CloudFront distribution forwards a static custom origin header
 * (X-Kp-Hosted-Checkout: 1) on every request, so this PHP can tell "am I
 * being reached via the hosted domain" even though the Host header
 * CloudFront sends to this origin is deliberately kept as THIS site's own
 * domain (its origin request policy forwards everything except Host).
 * That's intentional: presenting an unrecognized Host to WordPress risks
 * its own canonical-redirect logic bouncing the request straight back to
 * this site's real domain. Because Host looks "normal" to WordPress, every
 * URL it would normally build from home_url()/site_url() also has to be
 * rewritten to the hosted domain for the lifetime of that one request, or
 * the checkout's own REST/AJAX calls would silently become cross-origin
 * (and cookie-less) once the page is actually sitting in a browser at the
 * hosted domain.
 */

// No built-in default: merchants must set KREPLING_HOSTED_CHECKOUT_DOMAIN in
// wp-config.php. An empty value disables hosted-checkout redirects entirely,
// preventing any accidental cross-domain session handoff on stores that have
// not explicitly opted into hosted mode.
if (!defined('KREPLING_HOSTED_CHECKOUT_DOMAIN')) {
    define('KREPLING_HOSTED_CHECKOUT_DOMAIN', '');
}

if (!function_exists('krepling_hosted_checkout_is_request')) {
    function krepling_hosted_checkout_is_request()
    {
        static $is = null;
        if ($is !== null) {
            return $is;
        }
        $header = isset($_SERVER['HTTP_X_KP_HOSTED_CHECKOUT']) ? (string) $_SERVER['HTTP_X_KP_HOSTED_CHECKOUT'] : '';
        $is = ($header === '1');

        return $is;
    }
}

if (!function_exists('krepling_hosted_checkout_rewrite_url')) {
    function krepling_hosted_checkout_rewrite_url($url)
    {
        if (!krepling_hosted_checkout_is_request() || !is_string($url) || $url === '') {
            return $url;
        }

        return (string) preg_replace('#^(https?://)[^/]+#', '${1}' . KREPLING_HOSTED_CHECKOUT_DOMAIN, $url);
    }
}
add_filter('home_url', 'krepling_hosted_checkout_rewrite_url');
add_filter('site_url', 'krepling_hosted_checkout_rewrite_url');

if (!function_exists('krepling_hosted_checkout_session_cookie_name')) {
    function krepling_hosted_checkout_session_cookie_name()
    {
        return 'wp_woocommerce_session_' . COOKIEHASH;
    }
}

/* Step 1: on the merchant's OWN domain, when "hosted" mode is on and a
 * shopper reaches the real checkout page, send them to the hosted domain
 * with their session cookie value along for the ride so their cart carries
 * over (the session is looked up server-side by cookie value alone — the
 * hostname used to reach it is irrelevant since it's the same WP install). */
if (!function_exists('krepling_hosted_checkout_maybe_redirect_out')) {
    function krepling_hosted_checkout_maybe_redirect_out()
    {
        if (is_admin() || krepling_hosted_checkout_is_request()) {
            return;
        }
        if (!function_exists('krepling_get_checkout_display_mode') || krepling_get_checkout_display_mode() !== 'hosted') {
            return;
        }
        if (!function_exists('is_checkout') || !is_checkout()) {
            return;
        }
        if (function_exists('is_wc_endpoint_url') && (is_wc_endpoint_url('order-pay') || is_wc_endpoint_url('order-received'))) {
            return;
        }
        if (function_exists('krepling_subscriptions_requires_standard_checkout_ui') && krepling_subscriptions_requires_standard_checkout_ui()) {
            return;
        }

        if (KREPLING_HOSTED_CHECKOUT_DOMAIN === '') {
            // Hosted mode is not configured — leave the shopper on the merchant's
            // own domain rather than redirecting to an unknown host.
            return;
        }

        $cookieName  = krepling_hosted_checkout_session_cookie_name();
        $cookieValue = isset($_COOKIE[$cookieName]) ? (string) $_COOKIE[$cookieName] : '';

        $target = 'https://' . KREPLING_HOSTED_CHECKOUT_DOMAIN . '/checkout/';

        if ($cookieValue !== '') {
            // Store the raw WC session cookie value in a server-side transient
            // keyed by a cryptographically random one-time token, then put only
            // the opaque token in the redirect URL. The hosted domain (same WP
            // install, reached via CloudFront) retrieves the raw value from the
            // transient, deletes it immediately, and sets the real session cookie
            // — so the cookie value is never exposed in the URL, browser history,
            // server logs, analytics referrers, or support screenshots.
            $otp    = wp_generate_password(32, false); // 32 random alphanumeric chars
            $key    = 'kp_hs_' . $otp;
            set_transient($key, $cookieValue, 60);     // 60-second TTL, single use
            $target = add_query_arg('kp_hs_token', rawurlencode($otp), $target);
        }

        // wp_safe_redirect() rejects cross-domain targets. KREPLING_HOSTED_CHECKOUT_DOMAIN
        // is a site-operator constant, not user input, so this redirect is safe.
        wp_redirect(esc_url_raw($target)); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
        exit;
    }
}
add_action('template_redirect', 'krepling_hosted_checkout_maybe_redirect_out', 5);

/* Step 2: on the HOSTED domain (custom origin header present), pick up the
 * carried-over session value on first arrival, set it as this domain's own
 * cookie, then redirect once more to drop the value out of the URL. */
if (!function_exists('krepling_hosted_checkout_maybe_adopt_session')) {
    function krepling_hosted_checkout_maybe_adopt_session()
    {
        if (!krepling_hosted_checkout_is_request()) {
            return;
        }
        if (empty($_GET['kp_hs_token'])) {
            return;
        }

        // Sanitize to alphanumeric only — the token was generated by
        // wp_generate_password(32, false) which produces [a-zA-Z0-9].
        $otp = preg_replace('/[^a-zA-Z0-9]/', '', wp_unslash((string) $_GET['kp_hs_token']));
        if ($otp === '') {
            return;
        }

        // Retrieve and immediately delete the one-time transient so the token
        // cannot be replayed. get_transient() returns false if expired or absent.
        $key       = 'kp_hs_' . $otp;
        $cookieVal = get_transient($key);
        delete_transient($key);

        if ($cookieVal === false || $cookieVal === '') {
            // Expired, already used, or forged token — proceed without a session.
            // The shopper will get a fresh empty cart on the hosted domain rather
            // than an error page, which is the safest degradation.
            $stripped = remove_query_arg('kp_hs_token');
            wp_safe_redirect(esc_url_raw($stripped));
            exit;
        }

        $cookieName = krepling_hosted_checkout_session_cookie_name();
        // Set the raw WooCommerce session cookie value that was stashed server-side.
        // WooCommerce looks up the session row by this exact value, so it must be
        // the original — never a hash or transformation of it.
        setcookie($cookieName, $cookieVal, time() + 3 * DAY_IN_SECONDS, '/', '', is_ssl(), true);

        $stripped = remove_query_arg('kp_hs_token');
        wp_safe_redirect(esc_url_raw($stripped));
        exit;
    }
}
add_action('template_redirect', 'krepling_hosted_checkout_maybe_adopt_session', 4);

/* Step 3: after paying on the hosted domain, send the shopper back to the
 * store. The home_url rewrite above would otherwise build the order-received
 * link on the hosted domain too, leaving the shopper on the checkout domain
 * after paying (KRPL-447). The store's real home comes from the raw option,
 * which the home_url filter never touches. Both domains share the same WC
 * session (Step 2), so the order-received page shows the order there. */
if (!function_exists('krepling_hosted_checkout_return_to_store')) {
    function krepling_hosted_checkout_return_to_store($url)
    {
        if (!krepling_hosted_checkout_is_request() || !is_string($url) || $url === '') {
            return $url;
        }

        $storeHome = (string) get_option('home');
        $storeOrigin = preg_match('#^https?://[^/]+#', $storeHome, $m) ? $m[0] : '';
        if ($storeOrigin === '') {
            return $url;
        }

        return (string) preg_replace('#^https?://[^/]+#', $storeOrigin, $url);
    }
}
add_filter('woocommerce_get_checkout_order_received_url', 'krepling_hosted_checkout_return_to_store', 99);
