<?php
defined('ABSPATH') || exit;

if (!function_exists('krepling_block_checkout_asset_version')) {
    function krepling_block_checkout_asset_version($relativePath)
    {
        $fullPath = KREPLING_PLUGIN_DIR . ltrim((string) $relativePath, '/');

        return file_exists($fullPath)
            ? filemtime($fullPath)
            : KREPLING_PLUGIN_VERSION;
    }
}

if (!function_exists('krepling_block_checkout_css_relative_path')) {
    function krepling_block_checkout_css_relative_path($fileName = '')
    {
        $fileName = ltrim((string) $fileName, '/');

        return 'assets/css/block-checkout/' . $fileName;
    }
}

if (!function_exists('krepling_frontend_fonts_relative_path')) {
    function krepling_frontend_fonts_relative_path()
    {
        return 'assets/css/krepling-fonts.css';
    }
}

if (!function_exists('krepling_frontend_fonts_enqueue_style')) {
    function krepling_frontend_fonts_enqueue_style(array $deps = [])
    {
        $relativePath = krepling_frontend_fonts_relative_path();

        wp_enqueue_style(
            'krepling-fonts',
            KREPLING_PLUGIN_URL . $relativePath,
            $deps,
            krepling_block_checkout_asset_version($relativePath)
        );
    }
}

if (!function_exists('krepling_block_checkout_style_relative_path')) {
    function krepling_block_checkout_style_relative_path()
    {
        return krepling_block_checkout_css_relative_path('index.css');
    }
}

if (!function_exists('krepling_block_checkout_js_relative_path')) {
    function krepling_block_checkout_js_relative_path($fileName = '')
    {
        $fileName = ltrim((string) $fileName, '/');

        return 'assets/js/block-checkout/' . $fileName;
    }
}

if (!function_exists('krepling_block_checkout_script_relative_path')) {
    function krepling_block_checkout_script_relative_path()
    {
        return krepling_block_checkout_js_relative_path('index.js');
    }
}

if (!function_exists('krepling_block_checkout_register_script')) {
    function krepling_block_checkout_register_script($handle, $fileName, array $deps = [])
    {
        $relativePath = krepling_block_checkout_js_relative_path($fileName);

        wp_register_script(
            $handle,
            KREPLING_PLUGIN_URL . $relativePath,
            $deps,
            krepling_block_checkout_asset_version($relativePath),
            true
        );

        return $handle;
    }
}

if (!function_exists('krepling_hosted_fields_register_protocol_script')) {
    /**
     * The shared hosted-fields protocol check (assets/js/hosted-fields-protocol.js): every
     * card-entry script depends on it so only protocol 2 (token-only) fields are used.
     */
    function krepling_hosted_fields_register_protocol_script()
    {
        $relativePath = 'assets/js/hosted-fields-protocol.js';

        if (!wp_script_is('krepling-hosted-fields-protocol', 'registered')) {
            wp_register_script(
                'krepling-hosted-fields-protocol',
                KREPLING_PLUGIN_URL . $relativePath,
                [],
                krepling_block_checkout_asset_version($relativePath),
                true
            );
        }

        return 'krepling-hosted-fields-protocol';
    }
}

if (!function_exists('krepling_block_checkout_enqueue_script')) {
    function krepling_block_checkout_enqueue_script($handle, $fileName, array $deps = [])
    {
        $handle = krepling_block_checkout_register_script($handle, $fileName, $deps);

        wp_enqueue_script($handle);

        return $handle;
    }
}

if (!function_exists('krepling_block_checkout_enqueue_style')) {
    function krepling_block_checkout_enqueue_style(array $deps = [])
    {
        $relativePath = krepling_block_checkout_style_relative_path();
        $deps = array_values(array_unique(array_merge(['krepling-fonts'], $deps)));

        krepling_frontend_fonts_enqueue_style();

        wp_enqueue_style(
            'krepling-blocks-style',
            KREPLING_PLUGIN_URL . $relativePath,
            $deps,
            krepling_block_checkout_asset_version($relativePath)
        );
    }
}

if (!function_exists('krepling_block_checkout_register_payment_method_script')) {
    function krepling_block_checkout_register_payment_method_script()
    {
        krepling_block_checkout_register_script(
            'krepling-block-checkout-dom',
            'dom.js',
            ['wc-settings']
        );

        krepling_hosted_fields_register_protocol_script();

        krepling_block_checkout_register_script(
            'krepling-block-checkout-hosted-fields',
            'hosted-fields.js',
            ['krepling-block-checkout-dom', 'krepling-hosted-fields-protocol']
        );

        krepling_block_checkout_register_script(
            'krepling-block-checkout-validation',
            'validation.js',
            [
                'krepling-block-checkout-dom',
                'krepling-block-checkout-hosted-fields',
            ]
        );

        krepling_block_checkout_register_script(
            'krepling-block-checkout-component',
            'component.js',
            [
                'wp-element',
                'krepling-block-checkout-dom',
                'krepling-block-checkout-hosted-fields',
                'krepling-block-checkout-validation',
            ]
        );

        krepling_block_checkout_register_script(
            'krepling-block-checkout-apple-pay',
            'apple-pay.js',
            [
                'wp-element',
                'krepling-apple-pay',
                'krepling-block-checkout-dom',
            ]
        );

        wp_register_script(
            'wc-krepling-blocks',
            KREPLING_PLUGIN_URL . krepling_block_checkout_script_relative_path(),
            [
                'wc-blocks-registry',
                'wp-element',
                'krepling-block-checkout-dom',
                'krepling-block-checkout-hosted-fields',
                'krepling-block-checkout-validation',
                'krepling-block-checkout-component',
                'krepling-block-checkout-apple-pay',
            ],
            krepling_block_checkout_asset_version(
                krepling_block_checkout_script_relative_path()
            ),
            true
        );

        return 'wc-krepling-blocks';
    }
}

if (!function_exists('krepling_block_checkout_enqueue_subscription_change_payment_script')) {
    function krepling_block_checkout_enqueue_subscription_change_payment_script()
    {
        krepling_hosted_fields_register_protocol_script();

        return krepling_block_checkout_enqueue_script(
            'krepling-block-checkout-subscription-change-payment',
            'subscription-change-payment.js',
            ['jquery', 'krepling-hosted-fields-protocol']
        );
    }
}
