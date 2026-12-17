<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Demo-only bridge: lets the standalone merchant-portal prototype (demo.portal.krepling.com)
 * push branding changes (accent color, logo, store name) into this WP site's checkout drawer.
 * Gated by a shared-secret header token defined in wp-config.php — this is for the
 * shop.demo.krepling.com / demo.portal.krepling.com demo pairing only, not general-purpose.
 */



if (!function_exists('krepling_demo_bridge_check_token')) {
    function krepling_demo_bridge_check_token(WP_REST_Request $request)
    {
        if (!defined('KREPLING_DEMO_BRIDGE_TOKEN') || KREPLING_DEMO_BRIDGE_TOKEN === '') {
            return new WP_Error('krepling_demo_bridge_not_configured', 'Demo bridge token is not configured.', ['status' => 500]);
        }

        // OPTIONS preflight never carries custom headers — allow it through so CORS headers can be set
        if ($request->get_method() === 'OPTIONS') {
            return true;
        }

        $provided = (string) $request->get_header('x-krepling-demo-token');
        if ($provided === '' || !hash_equals((string) KREPLING_DEMO_BRIDGE_TOKEN, $provided)) {
            return new WP_Error('krepling_demo_bridge_forbidden', 'Invalid or missing demo bridge token.', ['status' => 403]);
        }

        return true;
    }
}

if (!function_exists('krepling_demo_bridge_save_logo_data_url')) {
    function krepling_demo_bridge_save_logo_data_url($data_url)
    {
        if (!preg_match('#^data:image/(png|jpe?g|svg\+xml|webp);base64,([a-zA-Z0-9+/=]+)$#', $data_url, $matches)) {
            return new WP_Error('krepling_demo_bridge_bad_logo', 'Logo must be a base64 data URL (png/jpeg/webp/svg).');
        }

        $ext_map = ['png' => 'png', 'jpg' => 'jpg', 'jpeg' => 'jpg', 'svg+xml' => 'svg', 'webp' => 'webp'];
        $ext = $ext_map[$matches[1]] ?? 'png';

        $binary = base64_decode($matches[2], true);
        if ($binary === false || strlen($binary) === 0) {
            return new WP_Error('krepling_demo_bridge_bad_logo', 'Logo data URL could not be decoded.');
        }

        // 512 KB cap prevents memory exhaustion from oversized uploads.
        if (strlen($binary) > 512 * 1024) {
            return new WP_Error('krepling_demo_bridge_logo_too_large', 'Logo must be under 512 KB.');
        }

        // Strip SVG content to prevent stored XSS — only raster formats are
        // written as-is; SVGs are rejected since sanitization is out of scope.
        if ($ext === 'svg') {
            return new WP_Error('krepling_demo_bridge_svg_disallowed', 'SVG logos are not accepted; use PNG, JPEG, or WebP.');
        }

        $upload_dir = wp_upload_dir();
        $target_dir = trailingslashit($upload_dir['basedir']) . 'krepling-demo';
        if (!file_exists($target_dir)) {
            wp_mkdir_p($target_dir);
        }

        $filename = 'logo-' . time() . '.' . $ext;
        $path = trailingslashit($target_dir) . $filename;

        if (file_put_contents($path, $binary) === false) {
            return new WP_Error('krepling_demo_bridge_write_failed', 'Could not write logo file.');
        }

        return trailingslashit($upload_dir['baseurl']) . 'krepling-demo/' . $filename;
    }
}



if (!function_exists('krepling_demo_bridge_keep_kora_store_key')) {
    /**
     * Keeps the store-read key the gateway sent with a Kora push (relay_store_key, see KREPLING_ARIA_STORE_KEY_HEADER
     * in aria-auth.php). A push without one (an older gateway) or with a malformed one leaves the saved key as it is.
     */
    function krepling_demo_bridge_keep_kora_store_key(array $kora, array &$settings)
    {
        $store_key = isset($kora['relay_store_key']) ? (string) $kora['relay_store_key'] : '';
        if (preg_match(KREPLING_ARIA_STORE_KEY_PATTERN, $store_key)) {
            $settings[KREPLING_ARIA_STORE_KEY_SETTING] = $store_key;
        }
    }
}

if (!function_exists('krepling_demo_bridge_sync_kora')) {
    /**
     * Applies a Kora publish to the local widget settings. The gateway owns this
     * store's voice-relay record (it creates/updates it server-side) and passes
     * the relay token and URL here; the store never calls the relay itself.
     *
     * Every push keeps the store-read key it carries, Kora on or off: the relay reads the store with it for the
     * merchant portal's "What Kora knows" and "Try as a shopper" before Kora goes live. Switched off, the widget stays
     * off and the relay token is left as it is. A push without a scope gets the default (KREPLING_ARIA_DEFAULT_SCOPE).
     */
    function krepling_demo_bridge_sync_kora(array $kora, array &$settings)
    {
        $enabled = !empty($kora['enabled']);
        $settings['aria_enabled'] = $enabled ? 'yes' : 'no';
        $settings['aria_scope']   = sanitize_text_field((string) ($kora['scope'] ?? KREPLING_ARIA_DEFAULT_SCOPE));
        krepling_demo_bridge_keep_kora_store_key($kora, $settings);

        if (!$enabled) {
            return ['enabled' => false];
        }

        $voice_id = sanitize_text_field((string) ($kora['voice_id'] ?? ''));
        $greeting = sanitize_text_field((string) ($kora['greeting'] ?? ''));
        $settings['aria_greeting'] = $greeting;
        $settings['aria_voice_id'] = $voice_id;

        $relay_token = isset($kora['relay_token']) ? sanitize_text_field((string) $kora['relay_token']) : '';
        if ($relay_token === '' || !preg_match('/^[A-Za-z0-9_-]{16,128}$/', $relay_token)) {
            // Older gateway that doesn't send the relay token: keep any existing
            // token and ask for a re-publish rather than registering from here.
            return new WP_Error(
                'krepling_demo_kora_not_connected',
                "Kora isn't connected yet — publish again from the merchant portal.",
                ['status' => 409]
            );
        }

        $relay_url = isset($kora['relay_url']) ? esc_url_raw((string) $kora['relay_url'], ['wss']) : '';
        $settings['aria_token']        = $relay_token;
        if ($relay_url !== '') {
            $settings['aria_relay_url_v2'] = $relay_url;
        }
        $settings['aria_version']      = 'v2';

        return [
            'enabled'  => true,
            'voice_id' => $voice_id,
            'greeting' => $greeting,
        ];
    }
}

if (!function_exists('krepling_demo_update_settings')) {
    function krepling_demo_update_settings(WP_REST_Request $request)
    {
        $params = $request->get_json_params();
        if (!is_array($params)) {
            return new WP_Error('krepling_demo_bad_request', 'Expected a JSON body.', ['status' => 400]);
        }

        $settings = get_option('woocommerce_krepling_settings', []);
        $settings = is_array($settings) ? $settings : [];
        $updated = [];

        if (!empty($params['button_color'])) {
            $color = sanitize_hex_color((string) $params['button_color']);
            if ($color) {
                $settings['plugin-btn-color'] = $color;
                $updated['button_color'] = $color;
            }
        }

        if (!empty($params['logo_url'])) {
            $logo_url = (string) $params['logo_url'];
            if (str_starts_with($logo_url, 'data:image/')) {
                $saved = krepling_demo_bridge_save_logo_data_url($logo_url);
                if (is_wp_error($saved)) {
                    return $saved;
                }
                update_option('woocommerce_krepling_logo', $saved);
                $updated['logo_url'] = $saved;
            } else {
                $safe_url = esc_url_raw($logo_url);
                if ($safe_url !== '') {
                    update_option('woocommerce_krepling_logo', $safe_url);
                    $updated['logo_url'] = $safe_url;
                }
            }
        }

        if (!empty($params['merchant_name'])) {
            $name = sanitize_text_field((string) $params['merchant_name']);
            update_option('blogname', $name);
            $updated['merchant_name'] = $name;
        }

        if (isset($params['kora']) && is_array($params['kora'])) {
            $kora_result = krepling_demo_bridge_sync_kora($params['kora'], $settings);
            if (is_wp_error($kora_result)) {
                return $kora_result;
            }
            $updated['kora'] = $kora_result;
        }

        if (isset($params['fields']) && is_array($params['fields'])) {
            if (array_key_exists('company_name', $params['fields'])) {
                $settings['field_company_enabled'] = !empty($params['fields']['company_name']) ? 'yes' : 'no';
                $updated['fields']['company_name'] = $settings['field_company_enabled'] === 'yes';
            }
            if (array_key_exists('address_line2', $params['fields'])) {
                $settings['field_address_line2_enabled'] = !empty($params['fields']['address_line2']) ? 'yes' : 'no';
                $updated['fields']['address_line2'] = $settings['field_address_line2_enabled'] === 'yes';
            }
            if (array_key_exists('field_order', $params['fields']) && is_array($params['fields']['field_order'])) {
                $allowedSections = ['contact', 'delivery', 'payment'];
                $order = array_values(array_intersect(array_map('sanitize_key', $params['fields']['field_order']), $allowedSections));
                foreach ($allowedSections as $section) {
                    if (!in_array($section, $order, true)) {
                        $order[] = $section;
                    }
                }
                $settings['field_order'] = implode(',', $order);
                $updated['fields']['field_order'] = $order;
            }
        }

        if (isset($params['industry']) && is_array($params['industry'])) {
            if (array_key_exists('subscription_default', $params['industry'])) {
                $settings['subscription_default_mode'] = ($params['industry']['subscription_default'] === 'subscribe') ? 'subscribe' : 'one_time';
                $updated['industry']['subscription_default'] = $settings['subscription_default_mode'];
            }
            if (array_key_exists('product_image_style', $params['industry'])) {
                $settings['product_image_style'] = ($params['industry']['product_image_style'] === 'large') ? 'large' : 'none';
                $updated['industry']['product_image_style'] = $settings['product_image_style'];
            }
        }

        if (isset($params['express']) && is_array($params['express'])) {
            $allowedMethods = ['applepay', 'googlepay', 'paypal', 'klarna'];
            $express = [];
            foreach ($params['express'] as $method) {
                if (!is_array($method) || !isset($method['id'])) {
                    continue;
                }
                $id = sanitize_key((string) $method['id']);
                if (!in_array($id, $allowedMethods, true)) {
                    continue;
                }
                $express[] = ['id' => $id, 'on' => !empty($method['on'])];
            }
            $settings['express_methods'] = wp_json_encode($express);
            $updated['express'] = $express;
        }

        if (isset($params['nudges']) && is_array($params['nudges'])) {
            $nudges = [
                'gift' => !empty($params['nudges']['gift']),
                'promo' => !empty($params['nudges']['promo']),
                'trust' => !empty($params['nudges']['trust']),
                'urgency' => !empty($params['nudges']['urgency']),
                'custom' => [],
            ];
            if (!empty($params['nudges']['custom']) && is_array($params['nudges']['custom'])) {
                foreach (array_slice($params['nudges']['custom'], 0, 6) as $text) {
                    $text = sanitize_text_field((string) $text);
                    if ($text !== '') {
                        $nudges['custom'][] = mb_substr($text, 0, 60);
                    }
                }
            }
            $settings['nudges'] = wp_json_encode($nudges);
            $updated['nudges'] = $nudges;
        }

        if (isset($params['suggestions'])) {
            $settings['suggestions_enabled'] = !empty($params['suggestions']) ? 'yes' : 'no';
            $updated['suggestions'] = $settings['suggestions_enabled'] === 'yes';
        }

        if (isset($params['rules']) && is_array($params['rules'])) {
            $allowedConditions = ['total_below', 'total_above', 'region_is', 'returning', 'first_order', 'has_item'];
            $allowedActions = ['offer_method', 'hide_express', 'require_field', 'discount', 'free_shipping', 'message', 'add_nudge', 'suggest'];
            $rules = [];
            foreach ($params['rules'] as $rule) {
                if (!is_array($rule)) {
                    continue;
                }
                $cond = sanitize_key((string) ($rule['cond'] ?? ''));
                if (!in_array($cond, $allowedConditions, true)) {
                    continue;
                }
                $actions = [];
                foreach ((array) ($rule['actions'] ?? []) as $action) {
                    if (!is_array($action)) {
                        continue;
                    }
                    $actionId = sanitize_key((string) ($action['id'] ?? ''));
                    if (!in_array($actionId, $allowedActions, true)) {
                        continue;
                    }
                    $actions[] = [
                        'id' => $actionId,
                        'param' => sanitize_text_field((string) ($action['param'] ?? '')),
                    ];
                }
                if (empty($actions)) {
                    continue;
                }
                $rules[] = [
                    'cond' => $cond,
                    'value' => sanitize_text_field((string) ($rule['value'] ?? '')),
                    'actions' => $actions,
                ];
            }
            $settings['rules'] = wp_json_encode($rules);
            $updated['rules'] = $rules;
        }

        if (isset($params['layout']) && is_array($params['layout']) && array_key_exists('display_mode', $params['layout'])) {
            $mode = sanitize_key((string) $params['layout']['display_mode']);
            if (in_array($mode, ['drawer', 'full_page', 'hosted'], true)) {
                $settings['checkout_display_mode'] = $mode;
                $updated['layout']['display_mode'] = $mode;
            }
        }

        update_option('woocommerce_krepling_settings', $settings);

        return rest_ensure_response(['success' => true, 'updated' => $updated]);
    }
}

if (!function_exists('krepling_demo_get_site_snapshot')) {
    /**
     * "Bring your checkout over" (Checkout builder's Migrate card) — real,
     * read-only introspection of this WooCommerce site's actual
     * configuration, so the migration analysis is based on genuine store
     * data (enabled payment gateways, whether shipping/subscriptions are
     * used, the real catalog) rather than guessing from a storefront
     * screenshot. Sent to the Kora gateway's Gemini-backed endpoint, which
     * returns real checkout-builder settings to apply.
     */
    function krepling_demo_get_site_snapshot(WP_REST_Request $request)
    {
        if (!function_exists('WC')) {
            return new WP_Error('krepling_demo_no_woocommerce', 'WooCommerce is not active.', ['status' => 500]);
        }

        $gateways = [];
        if (WC()->payment_gateways()) {
            foreach (WC()->payment_gateways()->get_available_payment_gateways() as $gateway) {
                $gateways[] = $gateway->get_title();
            }
        }

        $hasShippingZones = false;
        if (class_exists('WC_Shipping_Zones')) {
            $hasShippingZones = !empty(WC_Shipping_Zones::get_zones());
        }

        $hasSubscriptionProducts = false;
        if (function_exists('wc_get_products')) {
            $hasSubscriptionProducts = !empty(wc_get_products(['type' => 'subscription', 'limit' => 1]));
        }

        $products = [];
        $anyVirtual = false;
        $anyPhysical = false;
        if (function_exists('wc_get_products')) {
            foreach (wc_get_products(['status' => 'publish', 'limit' => 20]) as $product) {
                $description = $product->get_short_description();
                if ($description === '') {
                    $description = $product->get_description();
                }
                $products[] = [
                    'name' => $product->get_name(),
                    'price' => $product->get_price(),
                    'description' => wp_strip_all_tags((string) $description),
                ];
                if ($product->is_virtual() || $product->is_downloadable()) {
                    $anyVirtual = true;
                } else {
                    $anyPhysical = true;
                }
            }
        }

        return rest_ensure_response([
            'store_name' => get_bloginfo('name'),
            'currency' => function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : 'USD',
            'enabled_payment_gateways' => $gateways,
            'has_shipping_zones' => $hasShippingZones,
            'subscriptions_plugin_active' => class_exists('WC_Subscriptions'),
            'has_subscription_products' => $hasSubscriptionProducts,
            'sells_virtual_or_downloadable' => $anyVirtual,
            'sells_physical' => $anyPhysical,
            'products' => $products,
        ]);
    }
}


if (!function_exists('krepling_demo_get_settings')) {
    function krepling_demo_get_settings(WP_REST_Request $request)
    {
        $wc = get_option('woocommerce_krepling_settings', []);
        $wc = is_array($wc) ? $wc : [];

        $checkout = [
            'primaryColor'  => $wc['plugin-btn-color'] ?? null,
            'displayMode'   => $wc['checkout_display_mode'] ?? null,
            'suggestionsOn' => ($wc['suggestions_enabled'] ?? '') === 'yes',
            'express'       => isset($wc['express_methods']) ? json_decode($wc['express_methods'], true) : null,
            'nudges'        => isset($wc['nudges']) ? json_decode($wc['nudges'], true) : null,
        ];

        $kora = [
            'enabled'  => ($wc['aria_enabled'] ?? 'no') === 'yes',
            'scope'    => $wc['aria_scope'] ?? null,
            'greeting' => $wc['aria_greeting'] ?? null,
            'voiceId'  => $wc['aria_voice_id'] ?? null,
        ];

        return rest_ensure_response(['checkout' => $checkout, 'kora' => $kora]);
    }
}
if (!function_exists('krepling_register_demo_bridge_rest_routes')) {
    function krepling_register_demo_bridge_rest_routes()
    {
        register_rest_route('krepling-demo/v1', '/settings', [
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => 'krepling_demo_update_settings',
                'permission_callback' => 'krepling_demo_bridge_check_token',
            ],
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => 'krepling_demo_get_settings',
                'permission_callback' => '__return_true',
            ],
        ]); /* GET+POST /settings */
        register_rest_route('krepling-demo/v1', '/site-snapshot', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => 'krepling_demo_get_site_snapshot',
            'permission_callback' => 'krepling_demo_bridge_check_token',
        ]);
    }
}
add_action('rest_api_init', 'krepling_register_demo_bridge_rest_routes');

if (!function_exists('krepling_demo_bridge_cors_headers')) {
    function krepling_demo_bridge_cors_headers($served, $result, $request)
    {
        if (strpos($request->get_route(), '/krepling-demo/v1/') !== 0) {
            return $served;
        }

        $allowed_origins = ['https://demo.portal.krepling.com', 'https://portal.staging.krepling.com', 'https://docs.labs.krepling.com'];
        $origin = get_http_origin();
        if ($origin && in_array($origin, $allowed_origins, true)) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
            header('Access-Control-Allow-Headers: Content-Type, X-Krepling-Demo-Token');
        }

        return $served;
    }
}
add_filter('rest_pre_serve_request', 'krepling_demo_bridge_cors_headers', 15, 3);

if (!function_exists('krepling_demo_bridge_allowed_cors_headers')) {
    function krepling_demo_bridge_allowed_cors_headers($headers)
    {
        $headers[] = 'X-Krepling-Demo-Token';
        return $headers;
    }
}
add_filter('rest_allowed_cors_headers', 'krepling_demo_bridge_allowed_cors_headers');
