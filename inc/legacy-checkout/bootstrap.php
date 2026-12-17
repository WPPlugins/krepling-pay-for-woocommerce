<?php
defined('ABSPATH') || exit;

require_once __DIR__ . '/feature-flags.php';
require_once __DIR__ . '/rules-engine.php';
require_once __DIR__ . '/shipping-choice.php';
require_once __DIR__ . '/hosted-checkout.php';
require_once __DIR__ . '/ai-suggestions.php';
require_once __DIR__ . '/application/payment.php';
require_once __DIR__ . '/view-models/checkout-view-model.php';
require_once __DIR__ . '/render/payment-markup.php';
require_once __DIR__ . '/thankyou-phone-prompt.php';
require_once __DIR__ . '/inline-layout.php';

if (!function_exists('krepling_new_legacy_checkout_is_block_context')) {
    function krepling_new_legacy_checkout_is_block_context()
    {
        if (!function_exists('has_block')) {
            return false;
        }

        return has_block('woocommerce/checkout') || has_block('woocommerce/cart');
    }
}

if (!function_exists('krepling_new_legacy_checkout_should_boot')) {
    function krepling_new_legacy_checkout_should_boot()
    {
        if (!krepling_new_legacy_checkout_enabled()) {
            return false;
        }

        if (is_admin() && !wp_doing_ajax()) {
            return false;
        }

        if (krepling_new_legacy_checkout_is_block_context()) {
            return false;
        }

        $isCheckout = function_exists('is_checkout') && is_checkout();
        $isCheckoutPayPage = function_exists('is_checkout_pay_page') && is_checkout_pay_page();

        if ($isCheckoutPayPage) {
            return true;
        }

        if (!$isCheckout) {
            return false;
        }

        if (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url()) {
            return false;
        }

        return true;
    }
}

if (!function_exists('krepling_new_legacy_checkout_asset_version')) {
    function krepling_new_legacy_checkout_asset_version($relativePath)
    {
        $fullPath = KREPLING_PLUGIN_DIR . ltrim((string) $relativePath, '/');

        return file_exists($fullPath)
            ? filemtime($fullPath)
            : KREPLING_PLUGIN_VERSION;
    }
}

if (!function_exists('krepling_new_legacy_checkout_shared_css_relative_path')) {
    function krepling_new_legacy_checkout_shared_css_relative_path($fileName = '')
    {
        $fileName = ltrim((string) $fileName, '/');

        return 'assets/css/legacy-checkout/shared/' . $fileName;
    }
}

if (!function_exists('krepling_new_legacy_checkout_shared_js_relative_path')) {
    function krepling_new_legacy_checkout_shared_js_relative_path($fileName = '')
    {
        $fileName = ltrim((string) $fileName, '/');

        return 'assets/js/legacy-checkout/shared/' . $fileName;
    }
}

if (!function_exists('krepling_cart_destination_l10n')) {
    /**
     * Shopper-facing text for the cart destination status (cart-destination.js, payments.js).
     *
     * @return array<string, string>
     */
    function krepling_cart_destination_l10n()
    {
        return [
            'updating'   => __('Calculating shipping options…', 'krepling-pay-for-woocommerce'),
            'incomplete' => __('Enter your delivery address to see available shipping methods.', 'krepling-pay-for-woocommerce'),
            'noRate'     => __('No shipping methods are available for this address. Please check your address or contact the store for assistance.', 'krepling-pay-for-woocommerce'),
            'invalid'    => __('Check your delivery address.', 'krepling-pay-for-woocommerce'),
            'failed'     => __('Unable to load shipping methods.', 'krepling-pay-for-woocommerce'),
            'changed'    => __('Your address or total changed. Review your order and try again.', 'krepling-pay-for-woocommerce'),
        ];
    }
}

if (!function_exists('krepling_new_legacy_checkout_enqueue_assets')) {
    function krepling_new_legacy_checkout_enqueue_assets()
    {
        // Load on the checkout page (where the panel renders inline) and also on
        // drawer-eligible pages, where the panel is AJAX-rendered into the
        // footer drawer and auto-booted by the checkout JS MutationObserver.
        $drawerNeedsAssets = function_exists('krepling_drawer_checkout_should_boot')
            && krepling_drawer_checkout_should_boot();

        if (!krepling_new_legacy_checkout_should_boot() && !$drawerNeedsAssets) {
            return;
        }

        krepling_frontend_fonts_enqueue_style();

        $styles = [
            'krepling-new-legacy-checkout-tokens' => [
                'path' => 'assets/css/legacy-checkout/tokens.css',
                'deps' => ['krepling-fonts'],
            ],
            'krepling-new-legacy-checkout-base' => [
                'path' => 'assets/css/legacy-checkout/base.css',
                'deps' => ['krepling-new-legacy-checkout-tokens'],
            ],
            'krepling-new-legacy-checkout-layout' => [
                'path' => 'assets/css/legacy-checkout/layout.css',
                'deps' => ['krepling-new-legacy-checkout-base'],
            ],
            'krepling-new-legacy-checkout-intltelinput' => [
                'path' => krepling_new_legacy_checkout_shared_css_relative_path('intlTelInput.css'),
                'deps' => ['krepling-new-legacy-checkout-layout'],
            ],
            'krepling-new-legacy-checkout-summary' => [
                'path' => 'assets/css/legacy-checkout/components/summary.css',
                'deps' => ['krepling-new-legacy-checkout-intltelinput'],
            ],
            'krepling-new-legacy-checkout-auth' => [
                'path' => 'assets/css/legacy-checkout/components/auth.css',
                'deps' => ['krepling-new-legacy-checkout-summary'],
            ],
            'krepling-new-legacy-checkout-account' => [
                'path' => 'assets/css/legacy-checkout/components/account.css',
                'deps' => ['krepling-new-legacy-checkout-auth'],
            ],
            'krepling-new-legacy-checkout-wallet' => [
                'path' => 'assets/css/legacy-checkout/components/wallet.css',
                'deps' => ['krepling-new-legacy-checkout-account'],
            ],
            'krepling-new-legacy-checkout-contact' => [
                'path' => 'assets/css/legacy-checkout/components/contact.css',
                'deps' => ['krepling-new-legacy-checkout-wallet'],
            ],
            'krepling-new-legacy-checkout-payment' => [
                'path' => 'assets/css/legacy-checkout/components/payment.css',
                'deps' => ['krepling-new-legacy-checkout-contact'],
            ],
            'krepling-new-legacy-checkout-address' => [
                'path' => 'assets/css/legacy-checkout/components/address.css',
                'deps' => ['krepling-new-legacy-checkout-payment'],
            ],
            'krepling-new-legacy-checkout-index' => [
                'path' => 'assets/css/legacy-checkout/index.css',
                'deps' => ['krepling-new-legacy-checkout-address'],
            ],
            'krepling-new-legacy-checkout-subscription' => [
                'path' => 'assets/css/legacy-checkout/components/subscription.css',
                'deps' => ['krepling-new-legacy-checkout-index'],
            ],
        ];

        foreach ($styles as $handle => $style) {
            wp_enqueue_style(
                $handle,
                KREPLING_PLUGIN_URL . $style['path'],
                $style['deps'],
                krepling_new_legacy_checkout_asset_version($style['path'])
            );
        }

        $scripts = [
            'krepling-new-legacy-checkout-api' => [
                'path' => 'assets/js/legacy-checkout/api.js',
                'deps' => ['jquery'],
            ],
            'krepling-new-legacy-checkout-analytics' => [
                'path' => 'assets/js/legacy-checkout/analytics.js',
                'deps' => ['krepling-new-legacy-checkout-api'],
            ],
            'krepling-new-legacy-checkout-consent-banner' => [
                'path' => 'assets/js/legacy-checkout/consent-banner.js',
                'deps' => ['krepling-new-legacy-checkout-analytics'],
            ],
            'krepling-new-legacy-checkout-state' => [
                'path' => 'assets/js/legacy-checkout/state.js',
                'deps' => ['krepling-new-legacy-checkout-consent-banner'],
            ],
            'krepling-new-legacy-checkout-name-utils' => [
                'path' => 'assets/js/legacy-checkout/name-utils.js',
                'deps' => ['krepling-new-legacy-checkout-state'],
            ],
            'krepling-new-legacy-checkout-summary' => [
                'path' => 'assets/js/legacy-checkout/summary.js',
                'deps' => ['krepling-new-legacy-checkout-state'],
            ],
            'krepling-new-legacy-checkout-ui' => [
                'path' => 'assets/js/legacy-checkout/ui.js',
                'deps' => ['krepling-new-legacy-checkout-summary'],
            ],
            'krepling-new-legacy-checkout-inputmask' => [
                'path' => krepling_new_legacy_checkout_shared_js_relative_path('inputmask.bundle.min.js'),
                'deps' => ['jquery'],
            ],
            'krepling-new-legacy-checkout-utils' => [
                'path' => krepling_new_legacy_checkout_shared_js_relative_path('utils.js'),
                'deps' => ['jquery'],
            ],
            'krepling-new-legacy-checkout-intltelinput' => [
                'path' => krepling_new_legacy_checkout_shared_js_relative_path('intlTelInput-jquery.min.js'),
                'deps' => [
                    'jquery',
                    'krepling-new-legacy-checkout-utils',
                ],
            ],
            'krepling-new-legacy-checkout-smart-identifier' => [
                'path' => 'assets/js/legacy-checkout/smart-identifier.js',
                'deps' => [
                    'krepling-new-legacy-checkout-ui',
                    'krepling-new-legacy-checkout-inputmask',
                    'krepling-new-legacy-checkout-intltelinput',
                    'krepling-new-legacy-checkout-name-utils',
                ],
            ],
            'krepling-new-legacy-checkout-auth-mode' => [
                'path' => 'assets/js/legacy-checkout/auth-mode.js',
                'deps' => ['krepling-new-legacy-checkout-smart-identifier'],
            ],
            'krepling-new-legacy-checkout-identity' => [
                'path' => 'assets/js/legacy-checkout/identity.js',
                'deps' => ['krepling-new-legacy-checkout-smart-identifier'],
            ],
            'krepling-new-legacy-checkout-login' => [
                'path' => 'assets/js/legacy-checkout/login.js',
                'deps' => ['krepling-new-legacy-checkout-identity'],
            ],
            'krepling-new-legacy-checkout-contact' => [
                'path' => 'assets/js/legacy-checkout/contact.js',
                'deps' => [
                    'krepling-new-legacy-checkout-login',
                    'krepling-new-legacy-checkout-name-utils',
                ],
            ],
            'krepling-new-legacy-checkout-signup' => [
                'path' => 'assets/js/legacy-checkout/signup.js',
                'deps' => ['krepling-new-legacy-checkout-contact'],
            ],
            'krepling-new-legacy-checkout-addresses' => [
                'path' => 'assets/js/legacy-checkout/addresses.js',
                'deps' => ['krepling-new-legacy-checkout-signup'],
            ],
            'krepling-new-legacy-checkout-settings-view' => [
                'path' => 'assets/js/legacy-checkout/settings-view.js',
                'deps' => ['krepling-new-legacy-checkout-addresses'],
            ],
            'krepling-new-legacy-checkout-wallet' => [
                'path' => 'assets/js/legacy-checkout/wallet.js',
                'deps' => ['krepling-new-legacy-checkout-settings-view'],
            ],
            'krepling-hosted-fields-protocol' => [
                'path' => 'assets/js/hosted-fields-protocol.js',
                'deps' => [],
            ],
            'krepling-new-legacy-checkout-hosted-fields' => [
                'path' => 'assets/js/legacy-checkout/hosted-fields.js',
                'deps' => ['krepling-new-legacy-checkout-bridge', 'krepling-hosted-fields-protocol'],
            ],
            'krepling-new-legacy-checkout-payments' => [
                'path' => 'assets/js/legacy-checkout/payments.js',
                'deps' => ['krepling-new-legacy-checkout-hosted-fields'],
            ],
            'krepling-new-legacy-checkout-index' => [
                'path' => 'assets/js/legacy-checkout/index.js',
                'deps' => [
                    'krepling-new-legacy-checkout-payments',
                    'krepling-new-legacy-checkout-auth-mode',
                ],
            ],
            'krepling-new-legacy-checkout-subscription' => [
                'path' => 'assets/js/legacy-checkout/krepling-subscription.js',
                'deps' => ['krepling-new-legacy-checkout-index'],
            ],
        ];

        $address_scripts = require __DIR__ . '/address-scripts.php';
        foreach ($address_scripts + $scripts as $handle => $script) {
            wp_enqueue_script(
                $handle,
                KREPLING_PLUGIN_URL . $script['path'],
                $script['deps'],
                krepling_new_legacy_checkout_asset_version($script['path']),
                true
            );
        }

        wp_localize_script('krepling-cart-destination', 'kreplingCartDestinationL10n', krepling_cart_destination_l10n());
        wp_localize_script('krepling-address-menu', 'kreplingAddressMenu', [
            'logoUrl' => KREPLING_PLUGIN_URL . 'assets/images/GoogleMaps_Logo_DarkGray.svg',
        ]);

        if (function_exists('krepling_get_frontend_script_data')) {
            $frontendConfig = krepling_get_frontend_script_data();

            wp_add_inline_script(
                'krepling_search_address',
                'window.kreplingConfig = window.kreplingConfig || ' . wp_json_encode($frontendConfig) . ';',
                'before'
            );

            wp_add_inline_script(
                'krepling-new-legacy-checkout-index',
                'window.kreplingNewLegacyConfig = ' . wp_json_encode($frontendConfig) . ';',
                'before'
            );
        }
    }

    add_action('wp_enqueue_scripts', 'krepling_new_legacy_checkout_enqueue_assets', 40);
}
