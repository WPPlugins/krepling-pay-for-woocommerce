<?php
if (!defined('ABSPATH')) exit;

/*
 * Which page the shopper is on (kreplingAria pageType / pageProduct), so the relay can record where questions Kora
 * couldn't answer were asked. Config only: the widget sends it once its JavaScript reads these two fields.
 */

// The relay contract caps page_product at 120 characters.
const KREPLING_ARIA_PAGE_PRODUCT_MAX = 120;

/** pageType / pageProduct for kreplingAria; the product name only on product pages. */
function krepling_aria_page_context() {
    $type = krepling_aria_page_type();
    return [
        'pageType'    => $type,
        'pageProduct' => $type === 'product' ? krepling_aria_page_product_name() : '',
    ];
}

/**
 * The kind of page: product, collection, search, cart, checkout, home or page. Order matters: the order-received page
 * is also checkout, and a product search is also the shop archive.
 */
function krepling_aria_page_type() {
    if (krepling_aria_page_is('is_product')) return 'product';
    if (krepling_aria_page_is('is_wc_endpoint_url', 'order-received')) return 'page';
    if (krepling_aria_page_is('is_checkout')) return 'checkout';
    if (krepling_aria_page_is('is_cart')) return 'cart';
    if (krepling_aria_page_is('is_search')) return 'search';
    if (krepling_aria_page_is('is_shop') || krepling_aria_page_is('is_product_taxonomy')) return 'collection';
    if (krepling_aria_page_is('is_front_page')) return 'home';
    return 'page';
}

/** True when the WooCommerce/WordPress conditional exists (WooCommerce may be inactive) and holds. */
function krepling_aria_page_is($conditional, ...$args) {
    return function_exists($conditional) && (bool) $conditional(...$args);
}

/** The viewed product's name as plain text, capped at KREPLING_ARIA_PAGE_PRODUCT_MAX characters. */
function krepling_aria_page_product_name() {
    $post_id = get_queried_object_id();
    $product = function_exists('wc_get_product') ? wc_get_product($post_id) : null;
    $name    = $product ? $product->get_name() : get_the_title($post_id);
    $name    = html_entity_decode(wp_strip_all_tags((string) $name, true), ENT_QUOTES, 'UTF-8');
    return mb_substr(trim($name), 0, KREPLING_ARIA_PAGE_PRODUCT_MAX);
}
