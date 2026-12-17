<?php
if (!defined('ABSPATH')) exit;

/*
 * Kora's REST namespace, krepling-aria/v1: its routes, each with an explicit permission callback
 * (krepling_aria_routes), the no-store header on every answer, and POST /configure.
 */

require_once __DIR__ . '/aria-auth.php';
require_once __DIR__ . '/aria-catalog.php';
require_once __DIR__ . '/aria-counts.php';
require_once __DIR__ . '/aria-pages.php';
require_once __DIR__ . '/aria-policies.php';
require_once __DIR__ . '/aria-preview.php';

const KREPLING_ARIA_NAMESPACE = 'krepling-aria/v1';

add_action('rest_api_init', 'krepling_aria_register_routes');
add_filter('rest_post_dispatch', 'krepling_aria_no_store', 10, 3);

/**
 * Every route of the namespace: path => register_rest_route arguments. The store reads (catalogue, counts, pages,
 * policies, widget) take the relay's store-read key, or the Kora token while Kora is on (krepling_aria_store_read_permission).
 */
function krepling_aria_routes() {
    $store_read = static fn($callback) => [
        'methods'             => 'GET',
        'callback'            => $callback,
        'permission_callback' => 'krepling_aria_store_read_permission',
    ];
    return [
        // The products Kora sells (aria-catalog.php).
        '/catalog'   => $store_read('krepling_aria_get_catalog'),
        // How many products Kora can offer, for the portal's "What Kora knows" (aria-counts.php).
        '/counts'    => $store_read('krepling_aria_get_counts'),
        // The information pages the store's menus link to (aria-pages.php).
        '/pages'     => $store_read('krepling_aria_get_pages'),
        // The store's refund, privacy and terms pages, in the Shopify app's shape (aria-policies.php).
        '/policies'  => $store_read('krepling_aria_get_policies'),
        // The widget's files for the portal's "Try as a shopper"; 404 until the preview ships (aria-preview.php).
        '/widget'    => $store_read('krepling_aria_get_widget'),
        // Called by portal.krepling.com to set the relay URL and token.
        '/configure' => [
            'methods'             => 'POST',
            'callback'            => 'krepling_aria_configure',
            'permission_callback' => 'krepling_aria_configure_permission',
            'args'                => [
                'relay_url' => ['required' => true, 'type' => 'string', 'sanitize_callback' => 'esc_url_raw'],
                'token'     => ['required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
            ],
        ],
    ];
}

function krepling_aria_register_routes() {
    foreach (krepling_aria_routes() as $route => $args) {
        register_rest_route(KREPLING_ARIA_NAMESPACE, $route, $args);
    }
}

/**
 * Cache-Control: no-store on every answer of the namespace, refusals included. Its answers depend on the caller's key
 * or token and on whether Kora is on, so a page cache or CDN that keeps wp-json GETs must never replay one: a store
 * that switched Kora off would otherwise go on serving its catalogue to anyone.
 *
 * @param WP_HTTP_Response $response
 */
function krepling_aria_no_store($response, $server, $request) {
    $prefix = '/' . KREPLING_ARIA_NAMESPACE . '/';
    if ($response instanceof WP_HTTP_Response && strpos((string) $request->get_route(), $prefix) === 0) {
        $response->header('Cache-Control', 'no-store');
    }
    return $response;
}

function krepling_aria_configure(WP_REST_Request $request) {
    $settings = get_option('woocommerce_krepling_settings', []);
    $settings['aria_relay_url'] = $request->get_param('relay_url');
    $settings['aria_token']     = $request->get_param('token');
    $settings['aria_enabled']   = 'yes';
    update_option('woocommerce_krepling_settings', $settings);

    return rest_ensure_response([
        'success'   => true,
        'relay_url' => $settings['aria_relay_url'],
        'message'   => 'Aria configured successfully.',
    ]);
}
