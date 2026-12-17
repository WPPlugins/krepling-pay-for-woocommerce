<?php
if (!defined('ABSPATH')) exit;

// GET krepling-aria/v1/pages (registered in aria.php, read like the catalogue): the store's own pages for Kora.

// Kora's store pages: at most this many, each cut to this many characters (she reads one when a shopper asks).
const KREPLING_ARIA_PAGES_MAX     = 50;
const KREPLING_ARIA_PAGE_TEXT_MAX = 3000;
// Kora reads only pages a store menu links to. Block themes keep menus as navigation posts: at most this many are read,
// and these are the blocks in them that link to a page.
const KREPLING_ARIA_NAVIGATIONS_MAX = 20;
const KREPLING_ARIA_NAVIGATION_LINKS = ['core/navigation-link', 'core/navigation-submenu'];

/**
 * The store's pages for Kora. `pages`: its information pages (About, Contact, FAQ, delivery, sizing…) that its menus link
 * to (krepling_aria_menu_pages), as plain text, each cut to KREPLING_ARIA_PAGE_TEXT_MAX characters; pages with no words
 * are left out. Kora reads one when
 * a shopper asks about the store itself (the relay's get_store_page). `types`: the kinds of the store's own pages
 * (krepling_aria_page_types). The merchant portal's "What Kora knows" counts both (user decision, 5 Dec 2026).
 *
 * @return WP_REST_Response {pages: [{title, url, text, truncated}], types: string[]}
 */
function krepling_aria_get_pages(WP_REST_Request $request) {
    $pages = [];
    foreach (krepling_aria_menu_pages() as $post) {
        $text = krepling_aria_page_text($post);
        if ($text === '') continue;
        [$text, $cut] = krepling_aria_cut_page_text($text);
        $pages[] = [
            'title'     => html_entity_decode(get_the_title($post), ENT_QUOTES, 'UTF-8'),
            'url'       => get_permalink($post),
            'text'      => $text,
            'truncated' => $cut,
        ];
    }
    return rest_ensure_response(['pages' => $pages, 'types' => krepling_aria_page_types()]);
}

/**
 * The kinds of the store's own pages Kora knows, each the store has: the home page, the shop, product pages, category
 * pages, the cart, checkout and the account area, in that order.
 *
 * @return string[]
 */
function krepling_aria_page_types() {
    $published = static function ($page) {
        $id = function_exists('wc_get_page_id') ? (int) wc_get_page_id($page) : 0;
        return $id > 0 && get_post_status($id) === 'publish';
    };
    $categories = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => true, 'number' => 1, 'fields' => 'ids']);
    $has = [
        'home'     => true,
        'shop'     => $published('shop'),
        'product'  => (int) (wp_count_posts('product')->publish ?? 0) > 0,
        'category' => !is_wp_error($categories) && !empty($categories),
        'cart'     => $published('cart'),
        'checkout' => $published('checkout'),
        'account'  => $published('myaccount'),
    ];
    return array_keys(array_filter($has));
}

/**
 * The information pages Kora may read: only those a shopper can reach from the store's menus, so a page the merchant
 * never linked (a download link, trade terms, a staff page) stays out. Published, not password-protected, and without
 * the shop's own pages or the home page. Query filters run, so a membership plugin that hides pages from visitors'
 * queries hides them here too.
 *
 * @return WP_Post[]
 */
function krepling_aria_menu_pages() {
    $linked = krepling_aria_menu_page_ids();
    $args = [
        'post_type'        => 'page',
        'post_status'      => 'publish',
        'has_password'     => false,
        'posts_per_page'   => KREPLING_ARIA_PAGES_MAX,
        'orderby'          => ['menu_order' => 'ASC', 'title' => 'ASC'],
        'suppress_filters' => false,
    ];
    $left_out = array_merge(krepling_aria_shop_page_ids(), krepling_aria_home_page_ids());
    if ($linked === null) return get_posts($args + ['post__not_in' => $left_out]);
    // WordPress ignores post__not_in beside post__in, and reads an empty post__in as "every page".
    $ids = array_values(array_diff($linked, $left_out));
    return $ids === [] ? [] : get_posts($args + ['post__in' => $ids]);
}

/**
 * The pages the store's menus link to, or null when a menu lists every page. Classic themes: the menus placed in the
 * theme's menu locations. Block themes: the published navigation menus; a Page List block in one lists every page (or
 * every page under the one it names), as the shopper sees it.
 *
 * @return int[]|null
 */
function krepling_aria_menu_page_ids() {
    $ids = [];
    foreach (array_unique(array_filter(get_nav_menu_locations())) as $menu_id) {
        foreach (wp_get_nav_menu_items($menu_id) ?: [] as $item) {
            if ($item->type === 'post_type' && $item->object === 'page') $ids[] = (int) $item->object_id;
        }
    }
    $navigations = get_posts([
        'post_type'   => 'wp_navigation',
        'post_status' => 'publish',
        'numberposts' => KREPLING_ARIA_NAVIGATIONS_MAX,
    ]);
    foreach ($navigations as $navigation) {
        $linked = krepling_aria_navigation_page_ids(parse_blocks((string) $navigation->post_content));
        if ($linked === null) return null;
        $ids = array_merge($ids, $linked);
    }
    return array_values(array_unique($ids));
}

/** The pages a block navigation's links (submenus included) point to, or null when it holds a Page List of every page. */
function krepling_aria_navigation_page_ids(array $blocks) {
    $ids = [];
    foreach ($blocks as $block) {
        $attrs = $block['attrs'] ?? [];
        $name  = $block['blockName'] ?? '';
        if ($name === 'core/page-list') {
            $parent = (int) ($attrs['parentPageID'] ?? 0);
            if ($parent === 0) return null;
            $ids = array_merge($ids, array_map('intval', wp_list_pluck(get_pages(['child_of' => $parent]), 'ID')));
        } elseif (in_array($name, KREPLING_ARIA_NAVIGATION_LINKS, true) && ($attrs['type'] ?? '') === 'page') {
            $ids[] = (int) ($attrs['id'] ?? 0);
        }
        $inner = krepling_aria_navigation_page_ids($block['innerBlocks'] ?? []);
        if ($inner === null) return null;
        $ids = array_merge($ids, $inner);
    }
    return array_values(array_filter($ids));
}

/** A static home page (and the blog page beside it): counted as the home page, not as an information page. */
function krepling_aria_home_page_ids() {
    if (get_option('show_on_front') !== 'page') return [];
    return array_values(array_filter([(int) get_option('page_on_front'), (int) get_option('page_for_posts')]));
}

/** WooCommerce's own pages (shop, cart, checkout, account): the store's machinery, not information about the store. */
function krepling_aria_shop_page_ids() {
    if (!function_exists('wc_get_page_id')) return [];
    $ids = array_map(static fn($page) => (int) wc_get_page_id($page), ['shop', 'cart', 'checkout', 'myaccount']);
    return array_values(array_filter($ids, static fn($id) => $id > 0));
}

/**
 * A page's text cut to KREPLING_ARIA_PAGE_TEXT_MAX characters (/pages and /policies).
 *
 * @return array [the text, true when it was cut]
 */
function krepling_aria_cut_page_text($text) {
    $cut = mb_strlen($text) > KREPLING_ARIA_PAGE_TEXT_MAX;
    return [$cut ? mb_substr($text, 0, KREPLING_ARIA_PAGE_TEXT_MAX) : $text, $cut];
}

/**
 * The page's words as Kora reads them: no shortcodes, tags or block markup, entities decoded, one line per paragraph.
 * Shortcodes of plugins that aren't active are left as text by strip_shortcodes ("[contact-form-7 id=…]"), so any
 * left over are taken out too.
 */
function krepling_aria_page_text($post) {
    $text = strip_shortcodes((string) $post->post_content);
    $text = wp_strip_all_tags(preg_replace('/\[\/?[a-z][a-z0-9_-]*(?:\s[^\]]*)?\]/i', '', $text));
    $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
    $text = preg_replace('/[ \t\x{00A0}]+/u', ' ', $text);
    return trim(preg_replace('/\s*\n\s*/u', "\n", $text));
}
