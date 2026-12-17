<?php
if (!defined('ABSPATH')) exit;

/*
 * Kora's catalogue rows: which products Kora lists and the row each becomes. Used by the catalogue
 * (aria-catalog.php); the product count (aria-counts.php) follows the same rules, except that it counts only products
 * in stock.
 */

// Products the catalogue reads before WordPress's in-memory cache is emptied, so a large store never holds more than
// this many in memory.
const KREPLING_ARIA_CATALOG_BATCH = 50;
// The stock statuses a row may have (its `stock`). Sold-out and backorder products are listed too, so Kora can say a
// product is sold out instead of saying the store doesn't carry it (KAI-174). A status a plugin adds is not listed.
const KREPLING_ARIA_LISTED_STOCK = ['instock', 'outofstock', 'onbackorder'];

/**
 * The product's catalogue row, or null when Kora can't list it: not purchasable, a stock status outside
 * KREPLING_ARIA_LISTED_STOCK, no price above zero, hidden from the catalogue (a variation follows its parent, see
 * krepling_aria_page_items) or no name. A sold-out or backorder product keeps its row, with that status in `stock`.
 */
function krepling_aria_catalog_row($p) {
    if (!$p->is_purchasable()) return null;
    if (!in_array($p->get_stock_status(), KREPLING_ARIA_LISTED_STOCK, true)) return null;
    $price = $p->get_price();
    if (!$price || (float) $price <= 0) return null;
    if (!$p->is_type('variation') && $p->get_catalog_visibility() === 'hidden') return null;

    // Any product with a name and price is included; SKU, description and image fall back, so stores set up with just
    // a name and price still get a catalogue.
    $name = trim((string) $p->get_name());
    if ($name === '') return null;

    $sku           = (string) $p->get_sku();
    $categories_of = $p->is_type('variation') ? $p->get_parent_id() : $p->get_id();
    return [
        'id'          => $p->get_id(),
        'name'        => $p->get_name(),
        'description' => krepling_aria_catalog_description($p, $name),
        'price'       => $price,
        'price_html'  => strip_tags($p->get_price_html()),
        'sku'         => $sku !== '' ? $sku : (string) $p->get_id(),
        'weight'      => $p->get_weight(),
        'image'       => krepling_aria_catalog_image($p),
        'stock'       => $p->get_stock_status(),
        'categories'  => wp_get_post_terms($categories_of, 'product_cat', ['fields' => 'names']),
        'url'         => get_permalink($p->get_id()),
    ];
}

/** The product's description as plain text: a variation without one uses its parent's; its name is the last resort. */
function krepling_aria_catalog_description($p, $name) {
    $description = trim(wp_strip_all_tags($p->get_short_description() ?: $p->get_description()));
    if ($description === '' && $p->is_type('variation')) {
        $parent_product = wc_get_product($p->get_parent_id());
        $parent_text    = $parent_product
            ? ($parent_product->get_short_description() ?: $parent_product->get_description())
            : '';
        $description    = trim(wp_strip_all_tags($parent_text));
    }
    return $description !== '' ? $description : $name;
}

/** The product's image address, or WooCommerce's placeholder. */
function krepling_aria_catalog_image($p) {
    $thumb_id  = $p->get_image_id();
    $thumb_src = $thumb_id ? (string) wp_get_attachment_url($thumb_id) : '';
    if ($thumb_src === '' && function_exists('wc_placeholder_img_src')) {
        $thumb_src = (string) wc_placeholder_img_src();
    }
    return $thumb_src;
}

/** What a product is sold as: a simple product itself, a variable one its published variations (none when hidden). */
function krepling_aria_page_items($product) {
    if (!$product->is_type('variable')) return [$product];
    if ($product->get_catalog_visibility() === 'hidden') return [];
    return iterator_to_array(krepling_aria_published_variations($product, null), false);
}

/** A variable product's published variations, in order, until the deadline (null: no deadline). */
function krepling_aria_published_variations($parent, $deadline) {
    foreach ($parent->get_children() as $variation_id) {
        if (krepling_aria_catalog_late($deadline)) return;
        $variation = krepling_aria_read_product($variation_id);
        if ($variation && $variation->is_type('variation') && $variation->get_status() === 'publish') {
            yield $variation;
        }
    }
}

/** True once a catalogue build is past its deadline (null: no deadline). */
function krepling_aria_catalog_late($deadline) {
    return $deadline !== null && microtime(true) > $deadline;
}

/**
 * wc_get_product for the catalogue. Every product read stays in WordPress's in-memory object cache, so it's emptied
 * every KREPLING_ARIA_CATALOG_BATCH reads (where the object cache allows it) and a large store's catalogue never
 * holds more than one batch.
 */
function krepling_aria_read_product($id) {
    static $reads = 0;
    $flushable = function_exists('wp_cache_supports') && wp_cache_supports('flush_runtime');
    if (++$reads % KREPLING_ARIA_CATALOG_BATCH === 0 && $flushable) {
        wp_cache_flush_runtime();
    }
    return wc_get_product($id);
}
