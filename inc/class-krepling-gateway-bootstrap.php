<?php

defined('ABSPATH') || exit;

final class Krepling_Gateway_Bootstrap
{
    /**
     * Shared bootstrap instance used for hook callbacks.
     *
     * @var self|null
     */
    private static $instance = null;

    /**
     * Fallback gateway instance for non-WooCommerce callback contexts.
     *
     * @var WC_Krepling_Gateway|null
     */
    private $callback_gateway = null;

    /**
     * Register gateway-related hooks.
     */
    public static function register_hooks()
    {
        static $registered = false;

        if ($registered) {
            return;
        }

        $registered = true;
        self::load_gateway_class();
        $bootstrap = self::instance();

        add_filter('woocommerce_payment_gateways', [$bootstrap, 'register_gateway_class']);
        add_action(
            'woocommerce_blocks_payment_method_type_registration',
            [$bootstrap, 'register_blocks_payment_method_type']
        );
        add_action(
            'woocommerce_blocks_payment_method_type_registration',
            [$bootstrap, 'limit_blocks_payment_method_types'],
            999
        );
        add_action('wp_enqueue_scripts', [$bootstrap, 'payment_scripts']);
        add_action('admin_enqueue_scripts', [$bootstrap, 'admin_style']);
        add_action('admin_enqueue_scripts', [$bootstrap, 'admin_scripts']);
        add_filter('upload_mimes', [$bootstrap, 'upload_mimes']);
        add_action('wp_head', [$bootstrap, 'add_meta_tags'], 1);
        add_action('woocommerce_update_options_payment_gateways_krepling', [$bootstrap, 'process_admin_options']);
    }

    /**
     * Load the gateway class after WooCommerce is available.
     */
    public static function load_gateway_class()
    {
        if (!class_exists('WC_Payment_Gateway') || class_exists('WC_Krepling_Gateway')) {
            return;
        }

        require_once KREPLING_PLUGIN_DIR . 'inc/class-krepling-gateway.php';
    }

    /**
     * Register the WooCommerce gateway class name.
     *
     * @param array $gateways Existing payment gateway classes.
     * @return array
     */
    public function register_gateway_class($gateways)
    {
        self::load_gateway_class();
        $gateways[] = 'WC_Krepling_Gateway';

        return $gateways;
    }

    /**
     * Register the Checkout Blocks payment method integration.
     *
     * @param object $payment_method_registry Blocks registry.
     * @return void
     */
    public function register_blocks_payment_method_type($payment_method_registry)
    {
        // TODO: remove checkout availability debug logging after the subscription Blocks rollout is stable.
        krepling_checkout_debug_log('blocks_payment_method_type_registration.start', [
            'registry_class' => is_object($payment_method_registry)
                ? get_class($payment_method_registry)
                : gettype($payment_method_registry),
            'abstract_payment_method_type_exists' => class_exists(
                '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType'
            ),
        ]);

        if (
            !class_exists('\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType') ||
            !is_object($payment_method_registry) ||
            !method_exists($payment_method_registry, 'register')
        ) {
            krepling_checkout_debug_log('blocks_payment_method_type_registration.skipped');
            return;
        }

        self::load_gateway_class();
        require_once KREPLING_PLUGIN_DIR . 'inc/class-krepling-blocks-support.php';
        $payment_method_registry->register(new WC_Krepling_Blocks_Support());

        krepling_checkout_debug_log('blocks_payment_method_type_registration.registered', [
            'method' => 'krepling',
        ]);
    }

    /**
     * Limit registered Blocks methods when Krepling is the only checkout gateway.
     *
     * @param object $payment_method_registry Blocks registry.
     * @return void
     */
    public function limit_blocks_payment_method_types($payment_method_registry)
    {
        if (
            !krepling_is_only_payment_method_enabled() ||
            !is_object($payment_method_registry) ||
            !method_exists($payment_method_registry, 'get_all_registered') ||
            !method_exists($payment_method_registry, 'unregister')
        ) {
            return;
        }

        $registeredNames = array_keys((array) $payment_method_registry->get_all_registered());
        // TODO: remove checkout availability debug logging after the subscription Blocks rollout is stable.
        krepling_checkout_debug_log('blocks_payment_method_type_registration.limit_before', [
            'registered_methods' => $registeredNames,
        ]);

        foreach ($registeredNames as $registered_name) {
            if ('krepling' === $registered_name) {
                continue;
            }

            $payment_method_registry->unregister($registered_name);
        }

        krepling_checkout_debug_log('blocks_payment_method_type_registration.limit_after', [
            'registered_methods' => array_keys((array) $payment_method_registry->get_all_registered()),
        ]);
    }

    /**
     * Proxy frontend asset loading to the gateway implementation.
     */
    public function payment_scripts()
    {
        $gateway = $this->get_gateway_instance();

        if ($gateway instanceof WC_Krepling_Gateway) {
            $gateway->payment_scripts();
        }
    }

    /**
     * Proxy admin style loading to the gateway implementation.
     */
    public function admin_style()
    {
        $gateway = $this->get_gateway_instance();

        if ($gateway instanceof WC_Krepling_Gateway) {
            $gateway->krepling_admin_style();
        }
    }

    /**
     * Proxy admin script loading to the gateway implementation.
     */
    public function admin_scripts()
    {
        $gateway = $this->get_gateway_instance();

        if ($gateway instanceof WC_Krepling_Gateway) {
            $gateway->krepling_admin_scripts();
        }
    }

    /**
     * Proxy mime filtering to the gateway implementation.
     *
     * @param array $mimes Allowed mime types.
     * @return array
     */
    public function upload_mimes($mimes)
    {
        $gateway = $this->get_gateway_instance();

        if ($gateway instanceof WC_Krepling_Gateway) {
            return $gateway->wp_mime_types($mimes);
        }

        return $mimes;
    }

    /**
     * Proxy the checkout meta tag output to the gateway implementation.
     */
    public function add_meta_tags()
    {
        $gateway = $this->get_gateway_instance();

        if ($gateway instanceof WC_Krepling_Gateway) {
            $gateway->add_meta_tags();
        }
    }

    /**
     * Proxy gateway admin option saving to the gateway implementation.
     */
    public function process_admin_options()
    {
        $gateway = $this->get_gateway_instance();

        if ($gateway instanceof WC_Krepling_Gateway) {
            return $gateway->process_admin_options();
        }

        return false;
    }

    /**
     * Resolve a gateway instance for callbacks. Prefer the registered WooCommerce
     * gateway instance, and fall back to a dedicated side-effect-free instance.
     *
     * @return WC_Krepling_Gateway|null
     */
    private function get_gateway_instance()
    {
        self::load_gateway_class();

        if (!class_exists('WC_Krepling_Gateway')) {
            return null;
        }

        if (function_exists('WC')) {
            $woocommerce = WC();
            if ($woocommerce && method_exists($woocommerce, 'payment_gateways')) {
                $paymentGateways = $woocommerce->payment_gateways();
                if ($paymentGateways && method_exists($paymentGateways, 'payment_gateways')) {
                    $gateways = $paymentGateways->payment_gateways();
                    if (isset($gateways['krepling']) && $gateways['krepling'] instanceof WC_Krepling_Gateway) {
                        return $gateways['krepling'];
                    }
                }
            }
        }

        if (!$this->callback_gateway instanceof WC_Krepling_Gateway) {
            $this->callback_gateway = new WC_Krepling_Gateway();
        }

        return $this->callback_gateway;
    }

    /**
     * Resolve the singleton bootstrap object.
     *
     * @return self
     */
    private static function instance()
    {
        if (!self::$instance instanceof self) {
            self::$instance = new self();
        }

        return self::$instance;
    }
}
