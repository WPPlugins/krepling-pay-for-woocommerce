<?php
if (!defined('ABSPATH')) exit;

/*
 * GET krepling-aria/v1/policies (registered in aria.php, read like the catalogue): the store's refund, privacy and
 * terms pages for Kora's get_store_policy and the portal's "What Kora knows" policy figure (KAI-173), in the Shopify
 * app's shape: {policies: [{type, body, truncated, url}]}. WooCommerce has no policy objects, so each policy is the
 * page chosen in its setting, as plain text cut like the /pages route's (aria-pages.php).
 */

require_once __DIR__ . '/aria-pages.php';

// Setting that names the page => the policy's type. The types are Shopify's handles, which the relay maps a shopper's
// topic to (policies.mjs: returns → refund_policy, privacy → privacy_policy, terms → terms_of_service).
const KREPLING_ARIA_POLICY_PAGES = [
    'woocommerce_refund_returns_page_id' => 'refund_policy',
    'wp_page_for_privacy_policy'         => 'privacy_policy',
    'woocommerce_terms_page_id'          => 'terms_of_service',
];

/**
 * The store's policies, in KREPLING_ARIA_POLICY_PAGES order. A setting with no page, or a page that is trashed, not
 * published, password-protected or without words, gives no entry; a store with none answers {policies: []}.
 *
 * @return WP_REST_Response {policies: [{type, body, truncated, url}]}
 */
function krepling_aria_get_policies(WP_REST_Request $request) {
    $policies = [];
    foreach (KREPLING_ARIA_POLICY_PAGES as $setting => $type) {
        $post = krepling_aria_policy_page((int) get_option($setting, 0));
        $text = $post ? krepling_aria_page_text($post) : '';
        if ($text === '') continue;
        [$body, $truncated] = krepling_aria_cut_page_text($text);
        $policies[] = [
            'type'      => $type,
            'body'      => $body,
            'truncated' => $truncated,
            'url'       => get_permalink($post),
        ];
    }
    return rest_ensure_response(['policies' => $policies]);
}

/** The published, public page with this id, or null (no id, no such page, trashed, a draft, private, a password). */
function krepling_aria_policy_page($id) {
    if ($id <= 0) return null;
    $post = get_post($id);
    if (!$post || $post->post_type !== 'page' || $post->post_status !== 'publish') return null;
    return (string) $post->post_password === '' ? $post : null;
}
