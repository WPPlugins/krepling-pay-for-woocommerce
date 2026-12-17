<?php

defined('ABSPATH') || exit;

class WC_Krepling_Gateway extends WC_Payment_Gateway
{
    /**
     * Merchant identifier configured for the gateway.
     *
     * @var string
     */
    public $merchant_key = '';

    /**
     * Secret identifier configured for the gateway.
     *
     * @var string
     */
    public $secret_key = '';

    /**
     * Constructor for initializing the payment gateway.
     */
    public function __construct()
    {
        $this->id = 'krepling';
        $this->icon = '';
        $this->has_fields = true;
        $this->method_title = __('Krepling Pay', 'krepling-pay-for-woocommerce');
        $this->method_description = __(
            "Enable fast and secure transactions with Krepling's customer friendly checkout. Store payment information safely for card-not-present transactions.",
            'krepling-pay-for-woocommerce'
        );
        $this->supports = function_exists('krepling_get_gateway_supports')
            ? krepling_get_gateway_supports()
            : ['products', 'refunds', 'add_payment_method'];
        $this->init_form_fields();
        $this->init_settings();
        $this->enabled = $this->get_option('enabled');
        $this->title = krepling_normalize_gateway_title($this->get_option('title'));
        $this->merchant_key = $this->get_option('merchant_id');
        $this->secret_key = $this->get_option('secret_id');
    }

    public function init_form_fields()
    {
        $this->form_fields = array(
            'enabled' => array(
                'title'   => __('Enable/Disable', 'krepling-pay-for-woocommerce'),
                'label'   => __('Enable Krepling Pay', 'krepling-pay-for-woocommerce'),
                'type'    => 'checkbox',
                'default' => 'no',
            ),
            'title' => array(
                'title'       => __('Title', 'krepling-pay-for-woocommerce'),
                'type'        => 'text',
                'description' => __('This controls the title which the user sees during checkout.', 'krepling-pay-for-woocommerce'),
                'default'     => __('Krepling Pay', 'krepling-pay-for-woocommerce'),
                'desc_tip'    => true,
            ),
            'merchant_id' => array(
                'title'       => __('Merchant Id *', 'krepling-pay-for-woocommerce'),
                'type'        => 'text',
                'description' => __('Required. Copy it from your Krepling merchant portal (Connect).', 'krepling-pay-for-woocommerce'),
            ),
            'secret_id' => array(
                'title'       => __('Secret Id *', 'krepling-pay-for-woocommerce'),
                // Never sent back to the browser once saved; see generate_krepling_secret_html().
                'type'        => 'krepling_secret',
                'description' => __('Required. The secret shown once when you create an API key in your Krepling merchant portal. It stays hidden after saving; leave this blank to keep the saved one.', 'krepling-pay-for-woocommerce'),
            ),
            'hide_Address' => array(
                'title'   => __('Hide Address', 'krepling-pay-for-woocommerce'),
                'type'    => 'checkbox',
                'default' => 'no',
            ),
            'only_checkout_payment_method' => array(
                'title'       => __('Checkout Payment Options', 'krepling-pay-for-woocommerce'),
                'label'       => __('Make Krepling the only payment method at checkout', 'krepling-pay-for-woocommerce'),
                'type'        => 'checkbox',
                'default'     => 'no',
                'description' => __('When enabled, customers will only see Krepling as the payment option during checkout while Krepling is available.', 'krepling-pay-for-woocommerce'),
                'desc_tip'    => true,
            ),
            'express_checkout_enabled' => array(
                'title'       => __('Apple Pay Express Button', 'krepling-pay-for-woocommerce'),
                'label'       => __('Enable Apple Pay express checkout button', 'krepling-pay-for-woocommerce'),
                'type'        => 'checkbox',
                'default'     => 'yes',
                'description' => __('Show the Apple Pay button on the shop, product, cart, and supported block-based express checkout areas.', 'krepling-pay-for-woocommerce'),
                'desc_tip'    => true,
            ),
            'checkout_display_mode' => array(
                'title'       => __('Checkout display', 'krepling-pay-for-woocommerce'),
                'type'        => 'select',
                'description' => __('How the Krepling Pay checkout appears to shoppers. Carts with a subscription always use the full-page checkout (the drawer can\'t take subscription payments). The Krepling-hosted page needs a hosted checkout domain from Krepling; until it is set up, shoppers get the full-page checkout.', 'krepling-pay-for-woocommerce'),
                'default'     => 'full_page',
                'desc_tip'    => true,
                'options'     => array(
                    'full_page' => __('Full-page checkout (default)', 'krepling-pay-for-woocommerce'),
                    'drawer'    => __('Slide-in drawer', 'krepling-pay-for-woocommerce'),
                    'hosted'    => __('Krepling-hosted page', 'krepling-pay-for-woocommerce'),
                    'legacy'    => __('Inline (classic layout)', 'krepling-pay-for-woocommerce'),
                ),
            ),
            'order_received_page' => array(
                'title'       => __('Order confirmation page', 'krepling-pay-for-woocommerce'),
                'label'       => __('Use the Krepling Pay styled order confirmation page', 'krepling-pay-for-woocommerce'),
                'type'        => 'checkbox',
                'default'     => 'no',
                'description' => __('When enabled, orders paid with Krepling Pay show a Krepling-branded "Payment complete" page instead of the default WooCommerce order-received page. Other orders and pages are unaffected.', 'krepling-pay-for-woocommerce'),
                'desc_tip'    => true,
            ),
            'analytics_consent_banner' => array(
                'title'       => __('Analytics Consent Banner', 'krepling-pay-for-woocommerce'),
                'label'       => __('Show a built-in consent banner for Krepling checkout analytics', 'krepling-pay-for-woocommerce'),
                'type'        => 'checkbox',
                'default'     => 'no',
                'description' => __('Only enable if this store does NOT already have a cookie consent banner. EU/UK visitors get an opt-in prompt; California visitors get an opt-out notice; other regions are unaffected.', 'krepling-pay-for-woocommerce'),
                'desc_tip'    => true,
            ),
            'plugin-btn-color' => array(
                'title'       => __('Button Color', 'krepling-pay-for-woocommerce'),
                'type'        => 'text',
                'default'     => '#7700e2',
                'description' => __('Default button color - #7700e2', 'krepling-pay-for-woocommerce'),
                'desc_tip'    => true,
            ),
            'plugin-bg-color' => array(
                'title'       => __('Background Color', 'krepling-pay-for-woocommerce'),
                'type'        => 'text',
                'default'     => '#ffffff',
                'description' => __('Default background color - #ffffff', 'krepling-pay-for-woocommerce'),
                'desc_tip'    => true,
            ),
            'plugin-text-color' => array(
                'title'       => __('Text Color', 'krepling-pay-for-woocommerce'),
                'type'        => 'text',
                'default'     => '#000000',
                'description' => __('Default text color - #000000', 'krepling-pay-for-woocommerce'),
                'desc_tip'    => true,
            ),
            'plugin-input-color' => array(
                'title'       => __('Input Field Color', 'krepling-pay-for-woocommerce'),
                'type'        => 'text',
                'default'     => '#efefef',
                'description' => __('Default input field color - #efefef', 'krepling-pay-for-woocommerce'),
                'desc_tip'    => true,
            ),
            'plugin_logo' => array(
                'title'       => __('Plugin Logo', 'krepling-pay-for-woocommerce'),
                'type'        => 'file',
                'description' => __('[Allow extensions only - jpg, jpeg, png, svg, webp]', 'krepling-pay-for-woocommerce'),
                'desc_tip'    => true,
            ),
        );
    }

    /**
     * Whether this save leaves Krepling Pay switched on. The keys are only needed then: a store that has Krepling
     * Pay off (Kora only, or another gateway) must still be able to save these settings (KRPL-878).
     */
    private function saving_as_enabled()
    {
        $posted = $this->get_post_data();
        return !empty($posted[$this->get_field_key('enabled')]);
    }

    public function validate_merchant_id_field($key, $value)
    {
        $value = trim((string) $value);
        if ($value === '' && $this->saving_as_enabled()) {
            WC_Admin_Settings::add_error(__('The merchant id is required.', 'krepling-pay-for-woocommerce'));
        }

        return $value;
    }

    public function validate_secret_id_field($key, $value)
    {
        $value = trim((string) $value);
        if ($value !== '') {
            return $value;
        }

        // The field is rendered empty (the saved secret is never echoed), so blank means "keep it".
        $saved = trim((string) $this->get_option('secret_id'));
        if ($saved === '' && $this->saving_as_enabled()) {
            WC_Admin_Settings::add_error(__('The Secret Id is required.', 'krepling-pay-for-woocommerce'));
        }

        return $saved;
    }

    /**
     * Password-style input for the Secret Id that never puts the saved value in the page.
     */
    public function generate_krepling_secret_html($key, $data)
    {
        $field_key = $this->get_field_key($key);
        $saved     = trim((string) $this->get_option($key));
        $hint      = $saved !== ''
            /* translators: %s: last four characters of the saved secret */
            ? sprintf(__('Saved (ends in ••%s). Enter a new one to replace it.', 'krepling-pay-for-woocommerce'), substr($saved, -4))
            : __('Paste your Secret Id', 'krepling-pay-for-woocommerce');

        ob_start();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc">
                <label for="<?php echo esc_attr($field_key); ?>"><?php echo wp_kses_post($data['title']); ?></label>
            </th>
            <td class="forminp">
                <fieldset>
                    <legend class="screen-reader-text"><span><?php echo wp_kses_post($data['title']); ?></span></legend>
                    <input class="input-text regular-input" type="password" autocomplete="new-password"
                        name="<?php echo esc_attr($field_key); ?>" id="<?php echo esc_attr($field_key); ?>"
                        value="" placeholder="<?php echo esc_attr($hint); ?>" />
                    <?php echo $this->get_description_html($data); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                </fieldset>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    public function krepling_admin_style()
    {
        wp_enqueue_style(
            'krepling_admin_style',
            KREPLING_PLUGIN_URL . 'assets/css/krepling-admin-style.css',
            [],
            file_exists(KREPLING_PLUGIN_DIR . 'assets/css/krepling-admin-style.css')
                ? filemtime(KREPLING_PLUGIN_DIR . 'assets/css/krepling-admin-style.css')
                : KREPLING_PLUGIN_VERSION
        );
    }

    public function krepling_admin_scripts()
    {
        wp_enqueue_style('wp-color-picker');
        wp_enqueue_script('wp-color-picker');

        wp_enqueue_script(
            'krepling-admin-color-picker-init',
            KREPLING_PLUGIN_URL . 'assets/js/admin-color-picker-init.js',
            ['wp-color-picker'],
            file_exists(KREPLING_PLUGIN_DIR . 'assets/js/admin-color-picker-init.js')
                ? filemtime(KREPLING_PLUGIN_DIR . 'assets/js/admin-color-picker-init.js')
                : KREPLING_PLUGIN_VERSION,
            true
        );
    }

    public function payment_fields()
    {
        if (
            !empty($this->merchant_key) && !empty($this->secret_key) &&
            function_exists('krepling_account_is_add_payment_method_request') &&
            krepling_account_is_add_payment_method_request()
        ) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Safe HTML generated by internal template helper.
            echo krepling_account_add_payment_method_markup();
            return;
        }

        if (!empty($this->merchant_key) && !empty($this->secret_key)) {
            $markup = krepling_get_payment_markup();

            // On the checkout page (drawer display mode) the SAME footer drawer is
            // used directly (auto-opened); suppress this inline panel so there is a
            // single Krepling checkout surface (no duplicate booted panel).
            if (function_exists('krepling_drawer_checkout_filter_inline_markup')) {
                $markup = krepling_drawer_checkout_filter_inline_markup($markup);
            }

            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Safe HTML generated by internal template helper.
            echo $markup;
        } else {
            echo wp_kses_post(
                sprintf(
                    '<i class="card_details_error">%s</i>',
                    esc_html__(
                        'Kindly check all the required payment configuration details in admin before using this method.',
                        'krepling-pay-for-woocommerce'
                    )
                )
            );
        }
    }

    public function payment_scripts()
    {
        if ('no' === $this->enabled) {
            return;
        }

        if (
            function_exists('krepling_new_legacy_checkout_should_boot') &&
            krepling_new_legacy_checkout_should_boot()
        ) {
            return;
        }

        if (is_checkout()) {
            krepling_block_checkout_enqueue_style();
            wp_add_inline_style('krepling-blocks-style', krepling_get_dynamic_css_vars());

            $icon_relative_path = krepling_block_checkout_css_relative_path('krepling-icons.css');
            wp_enqueue_style(
                'krepling-icons',
                KREPLING_PLUGIN_URL . $icon_relative_path,
                ['krepling-blocks-style'],
                krepling_block_checkout_asset_version($icon_relative_path)
            );
        }
    }

    public function validate_fields()
    {
        // My account → Add payment method: no cart or order; add_payment_method() checks the card token.
        if (function_exists('krepling_account_is_add_payment_method_request') && krepling_account_is_add_payment_method_request()) {
            return true;
        }

        $changePaymentTargetOrder = function_exists('krepling_subscriptions_get_change_payment_target_order')
            ? krepling_subscriptions_get_change_payment_target_order()
            : null;
        $payOrder = function_exists('krepling_subscriptions_get_current_pay_order')
            ? krepling_subscriptions_get_current_pay_order()
            : null;
        if (!($payOrder instanceof WC_Order) && $changePaymentTargetOrder instanceof WC_Order) {
            $payOrder = $changePaymentTargetOrder;
        }
        $isSubscriptionPayOrder = $payOrder instanceof WC_Order &&
            function_exists('krepling_subscriptions_should_process_order') &&
            krepling_subscriptions_should_process_order($payOrder);
        $isSubscriptionChangePayment = $changePaymentTargetOrder instanceof WC_Order || (
            function_exists('krepling_subscriptions_is_change_payment_page') &&
            krepling_subscriptions_is_change_payment_page($payOrder)
        );
        $pendingKreplingOrder = function_exists('krepling_get_current_pending_order')
            ? krepling_get_current_pending_order()
            : null;

        if (function_exists('krepling_checkout_debug_log')) {
            $requestMethod = isset($_SERVER['REQUEST_METHOD']) && !is_array($_SERVER['REQUEST_METHOD'])
                ? strtoupper(sanitize_text_field(wp_unslash((string) $_SERVER['REQUEST_METHOD'])))
                : '';
            $requestUri = isset($_SERVER['REQUEST_URI']) && !is_array($_SERVER['REQUEST_URI'])
                ? sanitize_text_field(wp_unslash((string) $_SERVER['REQUEST_URI']))
                : '';

            // phpcs:disable WordPress.Security.NonceVerification.Missing -- Read-only request inspection for checkout debug logging.
            krepling_checkout_debug_log('validate_fields.context', [
                'request_method' => $requestMethod,
                'request_uri' => $requestUri,
                'cart_empty' => !WC()->cart || WC()->cart->is_empty(),
                'pay_order_id' => $payOrder instanceof WC_Order ? $payOrder->get_id() : 0,
                'is_subscription_pay_order' => $isSubscriptionPayOrder,
                'is_subscription_change_payment' => $isSubscriptionChangePayment,
                'pending_order_id' => $pendingKreplingOrder instanceof WC_Order ? $pendingKreplingOrder->get_id() : 0,
                'posted_payment_method' => isset($_POST['payment_method']) && !is_array($_POST['payment_method'])
                    ? sanitize_text_field(wp_unslash((string) $_POST['payment_method']))
                    : '',
                'posted_wc_token_selector' => isset($_POST['wc-krepling-payment-token']) && !is_array($_POST['wc-krepling-payment-token'])
                    ? sanitize_text_field(wp_unslash((string) $_POST['wc-krepling-payment-token']))
                    : '',
                'posted_woocommerce_change_payment' => isset($_POST['woocommerce_change_payment']) && !is_array($_POST['woocommerce_change_payment'])
                    ? absint(wp_unslash((string) $_POST['woocommerce_change_payment']))
                    : 0,
                'has_woocommerce_pay_post' => isset($_POST['woocommerce_pay']),
                'has_woocommerce_pay_nonce_post' => isset($_POST['woocommerce-pay-nonce']),
                'has_wcsnonce_post' => isset($_POST['_wcsnonce']),
                'has_wpnonce_post' => isset($_POST['_wpnonce']),
            ]);
            // phpcs:enable WordPress.Security.NonceVerification.Missing
        }

        if ((!WC()->cart || WC()->cart->is_empty()) && !$isSubscriptionPayOrder && !$isSubscriptionChangePayment) {
            if ($pendingKreplingOrder instanceof WC_Order) {
                $retryMessage = sprintf(
                    /* translators: %s: payment page URL for the pending WooCommerce order. */
                    __('Your previous Krepling payment attempt is still pending. Please complete payment from <a href="%s">the order payment page</a>.', 'krepling-pay-for-woocommerce'),
                    esc_url($pendingKreplingOrder->get_checkout_payment_url())
                );
                wc_add_notice(wp_kses_post($retryMessage), 'error');
            } else {
                wc_add_notice(esc_html__('Your cart is empty.', 'krepling-pay-for-woocommerce'), 'error');
            }
            return false;
        }

        $merchant_id = trim((string) $this->get_option('merchant_id'));
        $secret_id = trim((string) $this->get_option('secret_id'));

        if ($merchant_id === '' || $secret_id === '') {
            wc_add_notice(esc_html__('Krepling payment is not configured correctly. Please contact the store administrator.', 'krepling-pay-for-woocommerce'), 'error');
            return false;
        }

        return true;
    }

    public function process_payment($order_id)
    {
        // KRPL-564: the checkout form must not carry a card number or security code.
        if (krepling_current_request_contains_card_data()) {
            krepling_card_data_log_rejection('process_payment');
            wc_add_notice(esc_html(krepling_card_data_rejected_message()), 'error');
            return [
                'result' => 'failure',
            ];
        }

        $order = wc_get_order($order_id);

        if (!($order instanceof WC_Order)) {
            wc_add_notice(esc_html__('Unable to start Krepling checkout. Please try again.', 'krepling-pay-for-woocommerce'), 'error');
            return [
                'result' => 'failure',
            ];
        }

        if (function_exists('krepling_checkout_debug_log')) {
            // phpcs:disable WordPress.Security.NonceVerification.Missing -- Read-only request inspection for checkout debug logging.
            krepling_checkout_debug_log('process_payment.entry', [
                'order_id' => $order->get_id(),
                'order_status' => $order->get_status(),
                'order_total' => wc_format_decimal((string) $order->get_total(), 2),
                'order_needs_payment' => $order->needs_payment(),
                'cart_empty' => !WC()->cart || WC()->cart->is_empty(),
                'is_checkout_pay_page' => function_exists('is_checkout_pay_page') ? (bool) is_checkout_pay_page() : false,
                'is_subscription_order' => function_exists('krepling_subscriptions_should_process_order')
                    ? krepling_subscriptions_should_process_order($order)
                    : false,
                'is_subscription_change_payment' => function_exists('krepling_subscriptions_is_change_payment_page')
                    ? krepling_subscriptions_is_change_payment_page($order)
                    : false,
                'posted_payment_method' => isset($_POST['payment_method']) && !is_array($_POST['payment_method'])
                    ? sanitize_text_field(wp_unslash((string) $_POST['payment_method']))
                    : '',
                'posted_wc_token_selector' => isset($_POST['wc-krepling-payment-token']) && !is_array($_POST['wc-krepling-payment-token'])
                    ? sanitize_text_field(wp_unslash((string) $_POST['wc-krepling-payment-token']))
                    : '',
                'posted_woocommerce_change_payment' => isset($_POST['woocommerce_change_payment']) && !is_array($_POST['woocommerce_change_payment'])
                    ? absint(wp_unslash((string) $_POST['woocommerce_change_payment']))
                    : 0,
                'has_woocommerce_pay_post' => isset($_POST['woocommerce_pay']),
                'has_woocommerce_pay_nonce_post' => isset($_POST['woocommerce-pay-nonce']),
                'has_wcsnonce_post' => isset($_POST['_wcsnonce']),
            ]);
            // phpcs:enable WordPress.Security.NonceVerification.Missing
        }

        if (
            function_exists('krepling_subscriptions_should_process_order') &&
            krepling_subscriptions_should_process_order($order)
        ) {
            return krepling_subscriptions_process_payment($this, $order);
        }

        if ((float) $order->get_total() <= 0) {
            $order->payment_complete();

            return [
                'result' => 'success',
                'redirect' => $this->get_return_url($order),
            ];
        }

        $order->update_status('pending', __('Awaiting confirmed Krepling payment response.', 'krepling-pay-for-woocommerce'));

        return [
            'result' => 'success',
            'redirect' => wc_get_checkout_url(),
        ];
    }

    /**
     * My account → Payment methods → Add payment method: saves the card the secure fields
     * tokenized as a WooCommerce token (inc/account-payment-methods.php).
     */
    public function add_payment_method()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the add-payment-method nonce.
        return krepling_account_add_payment_method(get_current_user_id(), $_POST);
    }

    /**
     * WooCommerce → Refund via Krepling: refunds the order's Krepling payment (full or partial).
     *
     * @return bool|WP_Error
     */
    public function process_refund($order_id, $amount = null, $reason = '')
    {
        if (!function_exists('krepling_process_wc_refund')) {
            require_once __DIR__ . '/refunds.php';
        }

        return krepling_process_wc_refund($order_id, $amount, $reason);
    }

    public function webhook()
    {
    }

    public function process_admin_options()
    {
        check_admin_referer('woocommerce-settings');

        if (!current_user_can('manage_woocommerce')) {
            return false;
        }

        if (
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Upload payload is validated in upload_krepling_logo() after WooCommerce settings nonce verification above.
            isset($_FILES['woocommerce_krepling_plugin_logo']) &&
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Upload payload is validated in upload_krepling_logo() after WooCommerce settings nonce verification above.
            is_array($_FILES['woocommerce_krepling_plugin_logo']) &&
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Upload payload is validated in upload_krepling_logo() after WooCommerce settings nonce verification above.
            !empty($_FILES['woocommerce_krepling_plugin_logo']['name'])
        ) {
            $this->upload_krepling_logo();
        }
        $delete_image = false;
        if (isset($_POST['delete_image']) && !is_array($_POST['delete_image'])) {
            $delete_image = wc_string_to_bool(sanitize_text_field(wp_unslash($_POST['delete_image'])));
        }

        if ($delete_image) {
            delete_option('woocommerce_krepling_logo');
        }

        $previousMerchantId = (string) $this->get_option('merchant_id');
        $previousSecretId   = (string) $this->get_option('secret_id');
        $previousSettings   = get_option($this->get_option_key(), []);

        $saved = parent::process_admin_options();

        $this->keep_settings_changed_elsewhere($previousSettings);

        $merchantId = trim((string) $this->get_option('merchant_id'));
        $secretId   = trim((string) $this->get_option('secret_id'));

        if ($merchantId !== trim($previousMerchantId) || $secretId !== trim($previousSecretId)) {
            if (function_exists('krepling_services_clear_cached_tokens')) {
                krepling_services_clear_cached_tokens();
            }
        }

        // Check the credentials now, so a wrong Merchant Id / Secret Id is reported
        // here instead of as a broken checkout.
        if ($this->get_option('enabled') === 'yes' && $merchantId !== '' && $secretId !== '' && function_exists('krepling_services_get_token')) {
            $token = krepling_services_get_token(true);
            if (is_wp_error($token) && class_exists('WC_Admin_Settings')) {
                $data   = $token->get_error_data();
                $status = is_array($data) && isset($data['status_code']) ? (int) $data['status_code'] : 0;
                WC_Admin_Settings::add_error(
                    $status === 401
                        ? __('Krepling couldn\'t verify this Merchant Id and Secret Id. Check both values (from your Krepling merchant portal) and save again. Checkout card payments won\'t work until they are correct.', 'krepling-pay-for-woocommerce')
                        : __('Krepling couldn\'t reach its services to check your Merchant Id and Secret Id. Your settings were saved; try saving again in a few minutes.', 'krepling-pay-for-woocommerce')
                );
            }
        }

        return $saved;
    }

    /**
     * The merchant portal can change settings (checkout display, colours) while this page is
     * open. Saving the page would write back the values it loaded with, so a field the
     * merchant didn't touch here keeps the value saved since then.
     */
    private function keep_settings_changed_elsewhere($previousSettings)
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked in process_admin_options(); value is only compared against hashes.
        $loaded = isset($_POST['krepling_loaded_settings']) ? json_decode(wp_unslash((string) $_POST['krepling_loaded_settings']), true) : null;
        if (!is_array($loaded) || !is_array($previousSettings)) {
            return;
        }

        $changed = false;
        foreach ($loaded as $key => $hash) {
            if ($key === 'secret_id' || !array_key_exists($key, $previousSettings) || !isset($this->settings[$key])) {
                continue;
            }
            $unchangedHere = md5((string) $this->settings[$key]) === $hash;
            $changedElsewhere = md5((string) $previousSettings[$key]) !== $hash;
            if ($unchangedHere && $changedElsewhere) {
                $this->settings[$key] = $previousSettings[$key];
                $changed = true;
            }
        }

        if ($changed) {
            update_option($this->get_option_key(), apply_filters('woocommerce_settings_api_sanitized_fields_' . $this->id, $this->settings), 'yes');
        }
    }

    public function upload_krepling_logo()
    {
        require_once ABSPATH . 'wp-admin/includes/image.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';

        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Upload payload is validated field-by-field below after WooCommerce settings nonce verification in process_admin_options().
        if (empty($_FILES['woocommerce_krepling_plugin_logo']) || !is_array($_FILES['woocommerce_krepling_plugin_logo'])) {
            WC_Admin_Settings::add_error('No file was uploaded.');
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Upload payload is validated field-by-field below after WooCommerce settings nonce verification in process_admin_options().
        $uploaded_file = $_FILES['woocommerce_krepling_plugin_logo'];

        if (!empty($uploaded_file['error'])) {
            WC_Admin_Settings::add_error('Upload failed. Please try again.');
            return;
        }

        if (empty($uploaded_file['tmp_name']) || !is_uploaded_file($uploaded_file['tmp_name'])) {
            WC_Admin_Settings::add_error('Invalid upload source.');
            return;
        }

        $max_file_size = 2 * 1024 * 1024;
        if (!empty($uploaded_file['size']) && (int) $uploaded_file['size'] > $max_file_size) {
            WC_Admin_Settings::add_error('Logo must be 2 MB or smaller.');
            return;
        }

        $allowed_mimes = [
            'jpg|jpeg|jpe' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
        ];

        $check = wp_check_filetype_and_ext(
            $uploaded_file['tmp_name'],
            $uploaded_file['name'],
            $allowed_mimes
        );

        if (
            empty($check['ext']) ||
            empty($check['type']) ||
            !in_array($check['type'], array_values($allowed_mimes), true)
        ) {
            WC_Admin_Settings::add_error('Invalid file type. Please upload JPG, PNG, WEBP, or GIF.');
            return;
        }

        $image_info = @getimagesize($uploaded_file['tmp_name']);
        if ($image_info === false) {
            WC_Admin_Settings::add_error('Uploaded file is not a valid image.');
            return;
        }

        $image_mime = isset($image_info['mime']) ? $image_info['mime'] : '';
        if (!in_array($image_mime, array_values($allowed_mimes), true)) {
            WC_Admin_Settings::add_error('Image content does not match an allowed format.');
            return;
        }

        $safe_name = sanitize_file_name($uploaded_file['name']);
        $uploadedfile = [
            'name' => $safe_name,
            'type' => $check['type'],
            'tmp_name' => $uploaded_file['tmp_name'],
            'error' => $uploaded_file['error'],
            'size' => $uploaded_file['size'],
        ];

        $upload_overrides = [
            'test_form' => false,
            'mimes' => $allowed_mimes,
        ];

        $movefile = wp_handle_upload($uploadedfile, $upload_overrides);

        if ($movefile && !isset($movefile['error']) && !empty($movefile['url']) && !empty($movefile['file'])) {
            $real_mime = function_exists('wp_get_image_mime') ? wp_get_image_mime($movefile['file']) : '';
            if (!in_array($real_mime, array_values($allowed_mimes), true)) {
                wp_delete_file($movefile['file']);
                WC_Admin_Settings::add_error('Uploaded file failed final validation.');
                return;
            }

            update_option('woocommerce_krepling_logo', esc_url_raw($movefile['url']));
            WC_Admin_Settings::add_message('Logo has been uploaded');
            return;
        }

        WC_Admin_Settings::add_error(!empty($movefile['error']) ? $movefile['error'] : 'Upload failed.');
    }

    public function admin_options()
    {
        parent::admin_options();
        $loaded = [];
        foreach (array_keys($this->get_form_fields()) as $key) {
            if ($key !== 'secret_id') {
                $loaded[$key] = md5((string) $this->get_option($key));
            }
        }
        ?>
        <input type="hidden" name="krepling_loaded_settings" value="<?php echo esc_attr(wp_json_encode($loaded)); ?>">
        <?php
        $logo_file = get_option('woocommerce_krepling_logo');
        if (isset($logo_file) && !empty($logo_file)) {
            $url = $logo_file;
        } else {
            $url = KREPLING_PLUGIN_URL . 'assets/images/krepling-logo.svg';
        }
        ?>
        <img src="<?php echo esc_url($url); ?>" class="krepling_uploaded_logo_image" alt="<?php echo esc_attr(basename((string) $logo_file)); ?>"><br>
        <label>
            <input type="checkbox" name="delete_image" class="delete_uploaded_image">
            <?php echo esc_html__('Delete image', 'krepling-pay-for-woocommerce'); ?>
        </label>
        <?php
    }

    public function wp_mime_types($mimes)
    {
        $mimes['webp'] = 'image/webp';
        unset($mimes['svg']);
        return $mimes;
    }

    public function add_meta_tags()
    {
        echo '<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=0">';
    }
}
