<?php
if (!defined('ABSPATH')) exit;

/*
 * GET krepling-aria/v1/widget (registered in aria.php, read like the catalogue). The merchant portal's "Try as a
 * shopper" runs this store's own v2 widget, in preview mode, on a page the Kora relay serves (the relay's
 * GET /preview); the relay asks here which files make the widget and what the store's part of its config is. The
 * answer holds only what a storefront page already shows (the widget's file addresses, the store's address, where
 * Kora appears, the My account address).
 *
 * Until the preview's own files (KREPLING_ARIA_PREVIEW_FILES) ship with the widget, it answers 404, which the relay
 * reads as "this plugin has no preview yet".
 */

// The preview's own part (assets/js/aria-v2/preview.js, printed after the other parts and before the boot) and style.
// Storefront pages never load them.
const KREPLING_ARIA_PREVIEW_PART  = 'preview';
const KREPLING_ARIA_PREVIEW_STYLE = 'kora-panel-preview.css';
const KREPLING_ARIA_PREVIEW_FILES = [
    'assets/js/aria-v2/' . KREPLING_ARIA_PREVIEW_PART . '.js',
    'assets/css/' . KREPLING_ARIA_PREVIEW_STYLE,
];

/** The route's callback: the widget as this plugin ships it. */
function krepling_aria_get_widget(WP_REST_Request $request) {
    return krepling_aria_widget_response(KREPLING_PLUGIN_DIR);
}

/**
 * {widget, version, styles, scripts, config}: the v2 widget's styles and scripts as absolute URLs in the order they
 * load (the preview's part before the boot) and the store's part of its config (the relay adds the token, its own
 * address and the preview ticket); or a 404 error while the plugin in $plugin_dir lacks the preview's files.
 *
 * @return WP_REST_Response|WP_Error
 */
function krepling_aria_widget_response($plugin_dir) {
    if (!krepling_aria_preview_ready($plugin_dir)) {
        return new WP_Error('krepling_aria_no_preview', 'This store\'s Kora has no preview yet.', ['status' => 404]);
    }
    $settings = get_option('woocommerce_krepling_settings', []);
    $styles   = array_merge(array_values(KREPLING_ARIA_V2_STYLES), [KREPLING_ARIA_PREVIEW_STYLE]);
    $parts    = array_merge(KREPLING_ARIA_V2_PARTS, [KREPLING_ARIA_PREVIEW_PART]);
    return rest_ensure_response([
        'widget'  => 'v2',
        'version' => KREPLING_PLUGIN_VERSION,
        'styles'  => array_map(fn($file) => krepling_aria_asset_url('css/' . $file), $styles),
        'scripts' => array_merge(
            array_map(fn($part) => krepling_aria_asset_url('js/aria-v2/' . $part . '.js'), $parts),
            [krepling_aria_asset_url('js/aria-v2.js')]
        ),
        'config'  => krepling_aria_store_config(is_array($settings) ? $settings : []),
    ]);
}

/** True when the plugin in $plugin_dir has every one of the preview's own files. */
function krepling_aria_preview_ready($plugin_dir) {
    foreach (KREPLING_ARIA_PREVIEW_FILES as $file) {
        if (!is_file(rtrim($plugin_dir, '/') . '/' . $file)) return false;
    }
    return true;
}

/** One of the plugin's assets, with the plugin version as WordPress adds it to enqueued files. */
function krepling_aria_asset_url($path) {
    return add_query_arg('ver', KREPLING_PLUGIN_VERSION, KREPLING_PLUGIN_URL . 'assets/' . $path);
}
