<?php
if (!defined('ABSPATH')) exit;

/*
 * Kora's store-read caches (the catalogue, the product count). Each is ONE transient under a fixed key: what a caller
 * asks for (?max=…) never names a cache entry, so no caller can make the store build and keep more than one of each.
 * A cached value carries WooCommerce's product cache version and counts as gone once it changes (a product saved, a
 * stock level changed), so the next read builds it afresh and overwrites the same entry.
 */

const KREPLING_ARIA_CACHE_CATALOG = 'krepling_aria_catalog';
const KREPLING_ARIA_CACHE_COUNTS  = 'krepling_aria_counts';
const KREPLING_ARIA_CACHE_KEYS    = [KREPLING_ARIA_CACHE_CATALOG, KREPLING_ARIA_CACHE_COUNTS];

/** WooCommerce's product cache version ('' without WooCommerce), which changes whenever a product does. */
function krepling_aria_products_version() {
    return class_exists('WC_Cache_Helper') ? (string) WC_Cache_Helper::get_transient_version('product') : '';
}

/**
 * The value cached under $key while the products are unchanged, or null.
 *
 * @param string $key one of KREPLING_ARIA_CACHE_KEYS
 */
function krepling_aria_cache_get($key) {
    $entry = get_transient($key);
    if (!is_array($entry) || !array_key_exists('value', $entry)) return null;
    return ($entry['version'] ?? null) === krepling_aria_products_version() ? $entry['value'] : null;
}

/**
 * Caches $value under $key for $ttl seconds, for the products as they are now.
 *
 * @param string $key one of KREPLING_ARIA_CACHE_KEYS
 */
function krepling_aria_cache_set($key, $value, $ttl) {
    set_transient($key, ['version' => krepling_aria_products_version(), 'value' => $value], $ttl);
}

/** Drops every Kora store-read cache (on uninstall). */
function krepling_aria_cache_forget_all() {
    foreach (KREPLING_ARIA_CACHE_KEYS as $key) {
        delete_transient($key);
    }
}
