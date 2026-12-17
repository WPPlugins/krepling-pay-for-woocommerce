<?php
if (!defined('ABSPATH')) exit;

/*
 * GET krepling-aria/v1/catalog (registered in aria.php), three ways:
 * - no ?max= / ?per_page=: today's list (krepling_aria_todays_catalog), read on every call as before;
 * - ?max=N: at most N rows (capped at KREPLING_ARIA_CATALOG_MAX), sliced from ONE cached list of
 *   KREPLING_ARIA_CATALOG_MAX rows (krepling_aria_full_catalog), so every max costs one build at most;
 * - ?per_page=N&cursor=P: one page of products, for the portal's Re-sync; never cached.
 */

require_once __DIR__ . '/aria-cache.php';
require_once __DIR__ . '/aria-catalog-rows.php';

// Today's list: the 200 newest simple products and the variations of the 100 newest variable ones.
const KREPLING_ARIA_CATALOG_SIMPLE  = 200;
const KREPLING_ARIA_CATALOG_PARENTS = 100;
// The most rows ?max= gives, the same ceiling the Shopify app gives the relay (which asks for exactly this).
const KREPLING_ARIA_CATALOG_MAX = 2000;
// Most products one ?per_page= page holds (the relay's Re-sync asks for 20 at a time).
const KREPLING_ARIA_CATALOG_PAGE_MAX = 50;
// A ?max= catalogue's rows go two to one to simple products and variations, as today's list does; rows one kind
// can't fill go to the other.
const KREPLING_ARIA_CATALOG_SIMPLE_SHARE = 2 / 3;
// Seconds the full list may take to build. The relay gives up on a store that sends nothing for 3.5 s and then has no
// catalogue at all, so a slow store hands over the newest rows it built in time instead.
const KREPLING_ARIA_CATALOG_TIME_BUDGET = 2.5;
// Seconds a built list is reused (and, while the products are unchanged, see aria-cache.php); one cut short by the
// time budget is kept for less time.
const KREPLING_ARIA_CATALOG_CACHE_TTL   = 300;
const KREPLING_ARIA_CATALOG_PARTIAL_TTL = 60;

function krepling_aria_get_catalog(WP_REST_Request $request) {
    $per_page = (int) $request->get_param('per_page');
    if ($per_page > 0) {
        return krepling_aria_get_catalog_page($request, min($per_page, KREPLING_ARIA_CATALOG_PAGE_MAX));
    }
    $max = krepling_aria_catalog_max($request);
    return rest_ensure_response($max === null ? krepling_aria_todays_catalog() : krepling_aria_catalog_slice($max));
}

/** How many rows ?max= asks for (at most KREPLING_ARIA_CATALOG_MAX), or null without it: today's list. */
function krepling_aria_catalog_max(WP_REST_Request $request) {
    $max = (int) $request->get_param('max');
    return $max < 1 ? null : min($max, KREPLING_ARIA_CATALOG_MAX);
}

/**
 * Today's list: the 200 newest simple products, then the variations of the 100 newest variable ones. (WooCommerce's
 * product query has no 'popularity' order, so WordPress orders these by date, newest first.)
 */
function krepling_aria_todays_catalog() {
    $products = wc_get_products([
        'status'  => 'publish',
        'type'    => 'simple',
        'limit'   => KREPLING_ARIA_CATALOG_SIMPLE,
        'orderby' => 'popularity',
        'order'   => 'DESC',
    ]);
    // Variable products (sizes, colours…) are listed per variation: each purchasable variation is a concrete item
    // ("Bone Broth Jar - Large") that the cart API adds by its id.
    $variable_parents = wc_get_products([
        'status'  => 'publish',
        'type'    => 'variable',
        'limit'   => KREPLING_ARIA_CATALOG_PARENTS,
        'orderby' => 'popularity',
        'order'   => 'DESC',
    ]);
    foreach ($variable_parents as $parent) {
        foreach (krepling_aria_page_items($parent) as $variation) {
            $products[] = $variation;
        }
    }
    return array_values(array_filter(array_map('krepling_aria_catalog_row', $products)));
}

/** The first $max rows of the cached full list, each kind keeping its share (krepling_aria_share_rows). */
function krepling_aria_catalog_slice($max) {
    $full = krepling_aria_full_catalog();
    [$simple, $variations] = krepling_aria_share_rows(
        new ArrayIterator($full['simple']),
        new ArrayIterator($full['variations']),
        $max
    );
    return array_merge($simple, $variations);
}

/**
 * The full list (KREPLING_ARIA_CATALOG_MAX rows at most) as {simple: rows, variations: rows}, from the cache or built
 * now within KREPLING_ARIA_CATALOG_TIME_BUDGET. Slicing it per request gives the same rows a build for that max
 * would: each kind's share of a smaller max is never more than its share of the full one.
 */
function krepling_aria_full_catalog() {
    $cached = krepling_aria_cache_get(KREPLING_ARIA_CACHE_CATALOG);
    if (is_array($cached) && isset($cached['simple'], $cached['variations'])) {
        return $cached;
    }
    $deadline = microtime(true) + KREPLING_ARIA_CATALOG_TIME_BUDGET;
    [$simple, $variations] = krepling_aria_share_rows(
        krepling_aria_simple_rows($deadline),
        krepling_aria_variation_rows($deadline),
        KREPLING_ARIA_CATALOG_MAX
    );
    $full = ['simple' => $simple, 'variations' => $variations];
    $ttl  = krepling_aria_catalog_late($deadline) ? KREPLING_ARIA_CATALOG_PARTIAL_TTL : KREPLING_ARIA_CATALOG_CACHE_TTL;
    krepling_aria_cache_set(KREPLING_ARIA_CACHE_CATALOG, $full, $ttl);
    return $full;
}

/**
 * Up to $max rows split between the two kinds: simple products' share (KREPLING_ARIA_CATALOG_SIMPLE_SHARE), then
 * variations, then simple products again for the rows variations couldn't fill.
 *
 * @return array [simple rows, variation rows]
 */
function krepling_aria_share_rows(Iterator $simple, Iterator $variations, $max) {
    $simple_rows    = krepling_aria_take($simple, (int) ceil($max * KREPLING_ARIA_CATALOG_SIMPLE_SHARE));
    $variation_rows = krepling_aria_take($variations, $max - count($simple_rows));
    $spare          = $max - count($simple_rows) - count($variation_rows);
    return [array_merge($simple_rows, krepling_aria_take($simple, $spare)), $variation_rows];
}

/** Up to $count more rows from a row iterator (a generator that is read as it goes, or a cached list). */
function krepling_aria_take(Iterator $rows, $count) {
    $taken = [];
    while ($count > 0 && $rows->valid()) {
        $taken[] = $rows->current();
        $rows->next();
        $count--;
    }
    return $taken;
}

/** Each listed simple product's row (krepling_aria_catalog_row), newest first, until the deadline. */
function krepling_aria_simple_rows($deadline) {
    foreach (krepling_aria_newest_products('simple', $deadline) as $product) {
        $row = krepling_aria_catalog_row($product);
        if ($row !== null) yield $row;
    }
}

/** Each listed variation's row, newest variable product first, until the deadline (checked per variation). */
function krepling_aria_variation_rows($deadline) {
    foreach (krepling_aria_newest_products('variable', $deadline) as $parent) {
        if ($parent->get_catalog_visibility() === 'hidden') continue;
        foreach (krepling_aria_published_variations($parent, $deadline) as $variation) {
            $row = krepling_aria_catalog_row($variation);
            if ($row !== null) yield $row;
        }
    }
}

/**
 * Published products of one type, newest first (the id orders those made at the same moment), until the deadline.
 * Only ids are queried; each product is read when it's needed (krepling_aria_read_product).
 */
function krepling_aria_newest_products($type, $deadline) {
    $ids = wc_get_products([
        'status'  => 'publish',
        'type'    => $type,
        'limit'   => -1,
        'orderby' => ['date' => 'DESC', 'ID' => 'DESC'],
        'return'  => 'ids',
    ]);
    foreach ($ids as $id) {
        if (krepling_aria_catalog_late($deadline)) return;
        $product = krepling_aria_read_product($id);
        if ($product) yield $product;
    }
}

/**
 * One page of the catalogue, for the portal's Re-sync, which reads it a page at a time to show its progress
 * ("Reading products · 40 of 86"): `per_page` products (simple and variable, newest first) from page `cursor` (1 when
 * absent), each as its rows. `total` counts the products the pages walk through (published simple and variable ones,
 * listed or not), for that progress only; the store's product figure is /counts.
 *
 * @return WP_REST_Response {products: rows, read: products this page covered, total: products in all, next: the
 *                          next page's cursor, or null on the last}
 */
function krepling_aria_get_catalog_page(WP_REST_Request $request, $per_page) {
    $page   = max(1, (int) $request->get_param('cursor'));
    $result = wc_get_products([
        'status'   => 'publish',
        'type'     => ['simple', 'variable'],
        'limit'    => $per_page,
        'page'     => $page,
        'paginate' => true,
        // The id keeps products made at the same moment in one order across pages, so none is read twice or missed.
        'orderby'  => ['date' => 'DESC', 'ID' => 'DESC'],
    ]);
    $rows = [];
    foreach ($result->products as $product) {
        foreach (krepling_aria_page_items($product) as $item) {
            $row = krepling_aria_catalog_row($item);
            if ($row !== null) $rows[] = $row;
        }
    }
    return rest_ensure_response([
        'products' => $rows,
        'read'     => count($result->products),
        'total'    => (int) $result->total,
        'next'     => $page < (int) $result->max_num_pages ? (string) ($page + 1) : null,
    ]);
}
