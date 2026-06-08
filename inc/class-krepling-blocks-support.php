<?php

defined('ABSPATH') || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class WC_Krepling_Blocks_Support extends AbstractPaymentMethodType
{
    /**
     * Gateway instance.
     *
     * @var WC_Krepling_Gateway|null
     */
    private $gateway = null;

    /**
     * Payment method name/id/slug.
     *
     * @var string
     */
    protected $name = 'krepling';

    /**
     * Resolve a gateway instance for Blocks contexts.
     *
     * @return WC_Krepling_Gateway|null
     */
    private function get_gateway_instance()
    {
        if ($this->gateway instanceof WC_Krepling_Gateway) {
            return $this->gateway;
        }

        if (!function_exists('WC')) {
            return null;
        }

        $woocommerce = WC();
        if (!$woocommerce || !method_exists($woocommerce, 'payment_gateways')) {
            return null;
        }

        $paymentGateways = $woocommerce->payment_gateways();
        if (!$paymentGateways || !method_exists($paymentGateways, 'payment_gateways')) {
            return null;
        }

        $gateways = $paymentGateways->payment_gateways();
        if (
            isset($gateways[$this->name]) &&
            $gateways[$this->name] instanceof WC_Krepling_Gateway
        ) {
            $this->gateway = $gateways[$this->name];
        }

        return $this->gateway instanceof WC_Krepling_Gateway
            ? $this->gateway
            : null;
    }

    /**
     * Determine whether the regular checkout method should be available in Blocks.
     *
     * @return bool
     */
    private function is_regular_gateway_available()
    {
        $gateway = $this->get_gateway_instance();
        $frontendAvailable = function_exists('krepling_is_gateway_frontend_available')
            ? krepling_is_gateway_frontend_available()
            : false;

        if ($gateway instanceof WC_Krepling_Gateway && $gateway->is_available()) {
            return true;
        }

        return $frontendAvailable;
    }

    /**
     * Get supported feature flags for the regular checkout payment method.
     *
     * @return array
     */
    private function get_regular_gateway_supports()
    {
        $gateway = $this->get_gateway_instance();

        if (
            $gateway instanceof WC_Krepling_Gateway &&
            is_array($gateway->supports) &&
            !empty($gateway->supports)
        ) {
            $supports = array_values(
                array_filter($gateway->supports, [$gateway, 'supports'])
            );

            if (!empty($supports)) {
                return $supports;
            }
        }

        if (function_exists('krepling_get_gateway_supports')) {
            return krepling_get_gateway_supports();
        }

        return ['products'];
    }

    /**
     * Initialize block integration settings and gateway instance.
     */
    public function initialize()
    {
        $this->settings = get_option('woocommerce_krepling_settings', []);

        // TODO: remove checkout availability debug logging after the subscription Blocks rollout is stable.
        krepling_checkout_debug_log('blocks_support.initialize.start', [
            'settings_enabled' => $this->settings['enabled'] ?? 'no',
            'has_merchant_id' => !empty($this->settings['merchant_id']),
            'has_secret_id' => !empty($this->settings['secret_id']),
        ]);

        if (!function_exists('WC')) {
            krepling_checkout_debug_log('blocks_support.initialize.wc_missing');
            return;
        }

        $gateway = $this->get_gateway_instance();
        krepling_checkout_debug_log('blocks_support.initialize.result', [
            'gateway_found' => $gateway instanceof WC_Krepling_Gateway,
            'gateway_class' => $gateway ? get_class($gateway) : '',
            'gateway_enabled' => $gateway instanceof WC_Krepling_Gateway
                ? $gateway->enabled
                : '',
            'gateway_supports' => $gateway instanceof WC_Krepling_Gateway
                ? $gateway->supports
                : [],
        ]);
    }

    /**
     * Returns whether the payment method should be active.
     *
     * @return bool
     */
    public function is_active()
    {
        $regularGatewayAvailable = $this->is_regular_gateway_available();
        $applePayAvailable = krepling_is_apple_pay_frontend_available();
        $isActive = $regularGatewayAvailable || $applePayAvailable;

        // TODO: remove checkout availability debug logging after the subscription Blocks rollout is stable.
        krepling_checkout_debug_log('blocks_support.is_active', [
            'regular_gateway_available' => $regularGatewayAvailable,
            'apple_pay_available' => $applePayAvailable,
            'result' => $isActive,
        ]);

        return $isActive;
    }

    /**
     * Register the Checkout Block integration script.
     *
     * @return array
     */
    public function get_payment_method_script_handles()
    {
        krepling_register_apple_pay_frontend_assets();

        return [krepling_block_checkout_register_payment_method_script()];
    }

    /**
     * Use the same script in the editor for the payment method preview.
     *
     * @return array
     */
    public function get_payment_method_script_handles_for_admin()
    {
        return $this->get_payment_method_script_handles();
    }

    /**
     * Return data exposed to the Checkout Block integration script.
     *
     * @return array
     */
    public function get_payment_method_data()
    {
        $gatewayAvailable = $this->is_regular_gateway_available();
        $contentHtml = is_admin()
            ? ''
            : krepling_get_block_checkout_fields_markup();
        $supports = $this->get_regular_gateway_supports();

        $expressSupports = $supports;
        if (function_exists('krepling_get_block_gateway_supports')) {
            $expressSupports = krepling_get_block_gateway_supports($supports);
        }

        // TODO: remove checkout availability debug logging after the subscription Blocks rollout is stable.
        krepling_checkout_debug_log('blocks_support.payment_method_data', [
            'gateway_available' => $gatewayAvailable,
            'supports' => $supports,
            'express_supports' => $expressSupports,
            'cart_contains_subscription' => function_exists('krepling_subscriptions_cart_contains_subscription')
                ? krepling_subscriptions_cart_contains_subscription()
                : false,
            'apple_pay_available' => krepling_is_apple_pay_frontend_available(),
        ]);

        return [
            'title' => function_exists('krepling_normalize_gateway_title')
                ? krepling_normalize_gateway_title($this->get_setting('title'))
                : ($this->get_setting('title') ?: __('Krepling Pay', 'krepling-pay-for-woocommerce')),
            'description' => __(
                "Enable fast and secure transactions with Krepling's customer friendly checkout. Store payment information safely for card-not-present transactions.",
                'krepling-pay-for-woocommerce'
            ),
            'supports' => $supports,
            'express_supports' => $expressSupports,
            'is_available' => $gatewayAvailable,
            'apple_pay_available' => krepling_is_apple_pay_frontend_available(),
            'express_checkout_enabled' => krepling_is_express_checkout_enabled(),
            'only_checkout_payment_method' => krepling_is_only_payment_method_enabled(),
            'content_html' => $contentHtml,
            'config' => krepling_get_frontend_script_data(),
        ];
    }

    /**
     * Process checkout block payments through the Store API hook.
     *
     * @param object $context Payment context object supplied by WooCommerce.
     * @param object $result Payment result object supplied by WooCommerce.
     */
    public function process_payment_with_context($context, $result)
    {
        krepling_wc_block_process_payment_with_context($context, $result);
    }
}
