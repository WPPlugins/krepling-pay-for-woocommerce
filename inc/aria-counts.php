<?php
if (!defined('ABSPATH')) exit;

/*
 * GET krepling-aria/v1/counts (registered in aria.php) → {"products": <int>}: the portal's "What Kora knows" figure.
 *
 * Definition: the products Kora can offer, by the same rules as her catalogue rows (krepling_aria_catalog_row) except
 * stock, counted per product (a variable product is one product however many variations it has). Her catalogue also
 * lists sold-out and backorder products, so she can say they're sold out (KAI-174); this figure counts only those a
 * shopper can buy now:
 * - published;
 * - a simple or variable product (the kinds Kora sells; grouped and external products are not);
 * - not hidden from the catalogue (catalogue visibility "hidden"; a product shown in search results only is still
 *   listed by Kora's catalogue, so it counts);
 * - in stock (WooCommerce marks a variable product in stock when any of its variations is);
 * - purchasable: a price above zero (WooCommerce keeps a variable product's variation prices on it).
 * Counted in one query, so it is exact for a store of any size (the catalogue itself stops at 2,000 rows), and cached
 * while the products are unchanged (aria-cache.php).
 */

require_once __DIR__ . '/aria-cache.php';

// The product types Kora sells (grouped and external products are not).
const KREPLING_ARIA_SOLD_TYPES = ['simple', 'variable'];
// WooCommerce's catalogue-visibility terms: a product with both is "hidden".
const KREPLING_ARIA_HIDDEN_TERMS = ['exclude-from-catalog', 'exclude-from-search'];
// Seconds a count is reused while the products are unchanged.
const KREPLING_ARIA_COUNTS_CACHE_TTL = 300;

function krepling_aria_get_counts(WP_REST_Request $request) {
    $products = krepling_aria_cache_get(KREPLING_ARIA_CACHE_COUNTS);
    if (!is_int($products)) {
        $products = krepling_aria_count_sellable_products();
        krepling_aria_cache_set(KREPLING_ARIA_CACHE_COUNTS, $products, KREPLING_ARIA_COUNTS_CACHE_TTL);
    }
    return rest_ensure_response(['products' => $products]);
}

/** How many products Kora can offer (see the definition at the top of this file). */
function krepling_aria_count_sellable_products() {
    $query = new WP_Query(krepling_aria_sellable_products_query());
    return (int) $query->found_posts;
}

/** The WP_Query arguments that find the products Kora can offer; only the total is read. */
function krepling_aria_sellable_products_query() {
    $not_hidden = ['relation' => 'OR'];
    foreach (KREPLING_ARIA_HIDDEN_TERMS as $term) {
        $not_hidden[] = ['taxonomy' => 'product_visibility', 'field' => 'name', 'terms' => [$term], 'operator' => 'NOT IN'];
    }
    return [
        'post_type'              => 'product',
        'post_status'            => 'publish',
        'fields'                 => 'ids',
        'posts_per_page'         => 1,
        'no_found_rows'          => false,
        'update_post_meta_cache' => false,
        'update_post_term_cache' => false,
        'tax_query'              => [
            'relation' => 'AND',
            ['taxonomy' => 'product_type', 'field' => 'slug', 'terms' => KREPLING_ARIA_SOLD_TYPES],
            $not_hidden,
        ],
        'meta_query'             => [
            'relation' => 'AND',
            ['key' => '_stock_status', 'value' => 'instock'],
            ['key' => '_price', 'value' => 0, 'compare' => '>', 'type' => 'DECIMAL(19,4)'],
        ],
    ];
}
