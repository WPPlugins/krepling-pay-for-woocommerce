<?php
if (!defined('ABSPATH')) exit;

add_action('rest_api_init', 'krepling_aria_register_routes');

function krepling_aria_register_routes() {
    // Catalog endpoint — gated: Kora must be enabled and the caller must
    // supply the WC store API nonce so only page-embedded scripts can call it.
    register_rest_route('krepling-aria/v1', '/catalog', [
        'methods'             => 'GET',
        'callback'            => 'krepling_aria_get_catalog',
        'permission_callback' => 'krepling_aria_catalog_permission',
    ]);

    // Configure endpoint — called by portal.krepling.com to set relay URL + token
    register_rest_route('krepling-aria/v1', '/configure', [
        'methods'             => 'POST',
        'callback'            => 'krepling_aria_configure',
        'permission_callback' => 'krepling_aria_configure_permission',
        'args'                => [
            'relay_url' => ['required' => true, 'type' => 'string', 'sanitize_callback' => 'esc_url_raw'],
            'token'     => ['required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
        ],
    ]);
}

function krepling_aria_catalog_permission(WP_REST_Request $request) {
    $settings = get_option('woocommerce_krepling_settings', []);
    if (($settings['aria_enabled'] ?? 'no') !== 'yes') {
        return new WP_Error('krepling_aria_disabled', 'Kora is not enabled on this store.', ['status' => 403]);
    }

    $storedToken = (string) ($settings['aria_token'] ?? '');
    if ($storedToken === '') {
        return new WP_Error('krepling_aria_not_configured', 'Kora token is not configured.', ['status' => 403]);
    }

    // Accept the Kora merchant token via Authorization: Bearer or ?token= so
    // both browser-embedded scripts (which receive the token via wp_localize_script)
    // and the voice relay backend (which has the token from the WebSocket URL)
    // can call this endpoint without requiring a WooCommerce session nonce.
    $authHeader = (string) ($request->get_header('Authorization') ?? '');
    $bearerToken = '';
    if (strncmp($authHeader, 'Bearer ', 7) === 0) {
        $bearerToken = substr($authHeader, 7);
    }
    $queryToken = (string) ($request->get_param('token') ?? '');
    $provided   = $bearerToken !== '' ? $bearerToken : $queryToken;

    if ($provided === '' || !hash_equals($storedToken, $provided)) {
        return new WP_Error('krepling_aria_forbidden', 'Invalid or missing Kora token.', ['status' => 403]);
    }

    return true;
}

function krepling_aria_get_catalog(WP_REST_Request $request) {
    $products = wc_get_products([
        'status'  => 'publish',
        'type'    => 'simple',   // AI agents can only purchase simple products autonomously
        'limit'   => 200,
        'orderby' => 'popularity',
        'order'   => 'DESC',
    ]);

    // Variable products (sizes, colours…) are listed per variation: each purchasable variation
    // is a simple, concrete item ("Bone Broth Jar - Large") that the cart API adds by its id.
    // Without this, Kora couldn't sell any variable product.
    $variable_parents = wc_get_products([
        'status'  => 'publish',
        'type'    => 'variable',
        'limit'   => 100,
        'orderby' => 'popularity',
        'order'   => 'DESC',
    ]);
    foreach ($variable_parents as $parent) {
        if ($parent->get_catalog_visibility() === 'hidden') continue;
        foreach ($parent->get_children() as $variation_id) {
            $variation = wc_get_product($variation_id);
            if ($variation && $variation->is_type('variation') && $variation->get_status() === 'publish') {
                $products[] = $variation;
            }
        }
    }

    $catalog = [];
    foreach ($products as $p) {
        // Skip if not purchasable (e.g. no price set)
        if (!$p->is_purchasable()) continue;

        // Skip if out of stock
        if ($p->get_stock_status() !== 'instock') continue;

        // Skip if price is zero or empty
        $price = $p->get_price();
        if (!$price || (float) $price <= 0) continue;

        // Any published product with a name and price is included; SKU,
        // description and image fall back so stores set up with just a name and
        // price still get a catalog.
        if (!$p->is_type('variation') && $p->get_catalog_visibility() === 'hidden') continue;

        $name = trim((string) $p->get_name());
        if ($name === '') continue;

        $sku = (string) $p->get_sku();
        if ($sku === '') {
            $sku = (string) $p->get_id();
        }

        $description = trim(wp_strip_all_tags($p->get_short_description() ?: $p->get_description()));
        if ($description === '' && $p->is_type('variation')) {
            $parent_product = wc_get_product($p->get_parent_id());
            $description = $parent_product ? trim(wp_strip_all_tags($parent_product->get_short_description() ?: $parent_product->get_description())) : '';
        }
        if ($description === '') {
            $description = $name;
        }

        $thumb_id  = $p->get_image_id();
        $thumb_src = $thumb_id ? (string) wp_get_attachment_url($thumb_id) : '';
        if ($thumb_src === '' && function_exists('wc_placeholder_img_src')) {
            $thumb_src = (string) wc_placeholder_img_src();
        }

        $categories = wp_get_post_terms($p->is_type('variation') ? $p->get_parent_id() : $p->get_id(), 'product_cat', ['fields' => 'names']);

        $catalog[] = [
            'id'          => $p->get_id(),
            'name'        => $p->get_name(),
            'description' => $description,
            'price'       => $price,
            'price_html'  => strip_tags($p->get_price_html()),
            'sku'         => $sku,
            'weight'      => $p->get_weight(),
            'image'       => $thumb_src,
            'stock'       => $p->get_stock_status(),
            'categories'  => $categories,
            'url'         => get_permalink($p->get_id()),
        ];
    }

    return rest_ensure_response($catalog);
}

function krepling_aria_configure_permission(WP_REST_Request $request) {
    // Require a shared secret header set via wp-config.php
    $secret = defined('KREPLING_ARIA_CONFIGURE_SECRET') ? KREPLING_ARIA_CONFIGURE_SECRET : '';
    if (empty($secret)) {
        // If no secret defined, require admin auth
        return current_user_can('manage_woocommerce');
    }
    $provided = $request->get_header('X-Krepling-Secret');
    return hash_equals($secret, $provided ?? '');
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
