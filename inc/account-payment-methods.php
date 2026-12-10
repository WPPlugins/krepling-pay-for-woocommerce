<?php
/**
 * My account → Payment methods → Add payment method.
 *
 * The shopper types the card only into the Krepling hosted-field iframes (the same secure fields as
 * checkout). The iframe tokenizes it with Krepling for later use (usage off_session) and this page
 * receives the payment method id plus brand, last 4 and expiry, which the gateway saves as a
 * WooCommerce card token for the signed-in customer. No card number or security code reaches
 * WordPress; a request that carries one is refused.
 */

defined('ABSPATH') || exit;

if (!function_exists('krepling_account_is_add_payment_method_request')) {
    /** The My account "Add payment method" page, or its form submission. */
    function krepling_account_is_add_payment_method_request()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only detects the request; WooCommerce checks the nonce.
        if (isset($_POST['woocommerce_add_payment_method'])) {
            return true;
        }

        return function_exists('is_add_payment_method_page') && is_add_payment_method_page();
    }
}

if (!function_exists('krepling_account_posted_value')) {
    function krepling_account_posted_value(array $posted, array $keys)
    {
        foreach ($keys as $key) {
            if (isset($posted[$key]) && is_scalar($posted[$key])) {
                $value = trim(sanitize_text_field(wp_unslash((string) $posted[$key])));
                if ($value !== '') {
                    return $value;
                }
            }
        }

        return '';
    }
}

if (!function_exists('krepling_account_is_payment_method_id')) {
    function krepling_account_is_payment_method_id($value)
    {
        if (function_exists('krepling_subscriptions_is_payment_method_id')) {
            return krepling_subscriptions_is_payment_method_id($value);
        }

        $value = trim((string) $value);

        return preg_match('/^kpm_[0-9a-f]{32}$/i', $value) === 1 ||
            preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1;
    }
}

if (!function_exists('krepling_account_card_type')) {
    function krepling_account_card_type($brand)
    {
        if (function_exists('krepling_subscriptions_normalize_card_type')) {
            return (string) krepling_subscriptions_normalize_card_type($brand);
        }

        return strtolower(trim((string) $brand));
    }
}

if (!function_exists('krepling_account_tokenized_card_from_post')) {
    /**
     * Reads the hosted-fields result the page posted (token + display details only).
     *
     * @return array|WP_Error
     */
    function krepling_account_tokenized_card_from_post(array $posted)
    {
        $paymentMethodId = krepling_account_posted_value($posted, ['newPaymentMethodId', 'new_payment_method_id', 'paymentMethodId', 'payment_method_id']);
        $customerId = krepling_account_posted_value($posted, ['customerId', 'customer_id']);
        $last4 = preg_replace('/\D/', '', krepling_account_posted_value($posted, ['card_last4']));
        $month = preg_replace('/\D/', '', krepling_account_posted_value($posted, ['card_expiry_month']));
        $year = preg_replace('/\D/', '', krepling_account_posted_value($posted, ['card_expiry_year']));
        $cardType = krepling_account_card_type(krepling_account_posted_value($posted, ['card_brand', 'payment_card_type']));

        if (strlen($year) === 2) {
            $year = '20' . $year;
        }
        if ($month !== '') {
            $month = str_pad((string) absint($month), 2, '0', STR_PAD_LEFT);
        }

        if (!krepling_account_is_payment_method_id($paymentMethodId)) {
            return new WP_Error('krepling_add_card_no_token', __('Enter the card in the secure card fields, then try again.', 'krepling-pay-for-woocommerce'));
        }

        if (strlen($last4) !== 4 || $month === '' || absint($month) < 1 || absint($month) > 12 || strlen($year) !== 4 || $cardType === '') {
            return new WP_Error('krepling_add_card_incomplete', __('The card could not be saved. Please enter it again.', 'krepling-pay-for-woocommerce'));
        }

        return [
            'payment_method_id' => $paymentMethodId,
            'customer_id' => $customerId !== '' ? $customerId : $paymentMethodId,
            'last4' => $last4,
            'expiry_month' => $month,
            'expiry_year' => $year,
            'card_type' => $cardType,
        ];
    }
}

if (!function_exists('krepling_account_save_payment_token')) {
    /**
     * Saves the tokenized card as the customer's WooCommerce token (updates it if this payment
     * method is already saved for them).
     *
     * @return WC_Payment_Token_CC|WP_Error
     */
    function krepling_account_save_payment_token($userId, array $card)
    {
        $userId = absint($userId);
        if ($userId < 1 || !class_exists('WC_Payment_Token_CC')) {
            return new WP_Error('krepling_add_card_no_user', __('Sign in to add a payment method.', 'krepling-pay-for-woocommerce'));
        }

        $paymentToken = null;
        if (class_exists('WC_Payment_Tokens')) {
            foreach ((array) WC_Payment_Tokens::get_customer_tokens($userId, 'krepling') as $existing) {
                if ($existing instanceof WC_Payment_Token_CC && $existing->get_token() === $card['payment_method_id']) {
                    $paymentToken = $existing;
                    break;
                }
            }
        }

        if (!($paymentToken instanceof WC_Payment_Token_CC)) {
            $paymentToken = new WC_Payment_Token_CC();
            $paymentToken->set_gateway_id('krepling');
            $paymentToken->set_user_id($userId);
        }

        $paymentToken->set_token($card['payment_method_id']);
        $paymentToken->set_last4($card['last4']);
        $paymentToken->set_expiry_month($card['expiry_month']);
        $paymentToken->set_expiry_year($card['expiry_year']);
        $paymentToken->set_card_type($card['card_type']);
        $paymentToken->update_meta_data('_krepling_customer_id', $card['customer_id']);
        $paymentToken->update_meta_data('_krepling_payment_source', 'account_add_card');

        if (!$paymentToken->save()) {
            return new WP_Error('krepling_add_card_save_failed', __('The card could not be saved. Please try again.', 'krepling-pay-for-woocommerce'));
        }

        return $paymentToken;
    }
}

if (!function_exists('krepling_account_add_payment_method')) {
    /**
     * WC_Krepling_Gateway::add_payment_method(): WooCommerce has checked the form nonce.
     *
     * @return array WooCommerce result (success + redirect, or failure).
     */
    function krepling_account_add_payment_method($userId, array $posted)
    {
        // inc/card-data-guard.php (KRPL-564): a card number or security code in the form is refused.
        if (krepling_current_request_contains_card_data()) {
            krepling_card_data_log_rejection('add_payment_method');
            wc_add_notice(esc_html(krepling_card_data_rejected_message()), 'error');

            return ['result' => 'failure'];
        }

        $card = krepling_account_tokenized_card_from_post($posted);
        if (!is_wp_error($card)) {
            $card = krepling_account_save_payment_token($userId, $card);
        }

        if (is_wp_error($card)) {
            wc_add_notice(esc_html($card->get_error_message()), 'error');

            return ['result' => 'failure'];
        }

        return [
            'result' => 'success',
            'redirect' => wc_get_endpoint_url('payment-methods'),
        ];
    }
}

if (!function_exists('krepling_account_customer_context')) {
    /** Name, email and billing address sent with the tokenize request (the email is required). */
    function krepling_account_customer_context()
    {
        $customer = function_exists('WC') && WC() && isset(WC()->customer) && WC()->customer
            ? WC()->customer
            : null;
        $user = wp_get_current_user();
        $email = $customer ? (string) $customer->get_billing_email() : '';
        if ($email === '' && $user && !empty($user->user_email)) {
            $email = (string) $user->user_email;
        }
        $firstName = $customer ? (string) $customer->get_billing_first_name() : '';
        $lastName = $customer ? (string) $customer->get_billing_last_name() : '';
        if ($firstName === '' && $user) {
            $firstName = (string) $user->first_name;
        }
        if ($lastName === '' && $user) {
            $lastName = (string) $user->last_name;
        }

        return [
            'firstName' => $firstName,
            'lastName' => $lastName,
            'email' => $email,
            'phone' => $customer ? (string) $customer->get_billing_phone() : '',
            'billingAddress' => [
                'line1' => $customer ? (string) $customer->get_billing_address_1() : '',
                'line2' => $customer ? (string) $customer->get_billing_address_2() : '',
                'city' => $customer ? (string) $customer->get_billing_city() : '',
                'state' => $customer ? (string) $customer->get_billing_state() : '',
                'postalCode' => $customer ? (string) $customer->get_billing_postcode() : '',
                'country' => $customer ? (string) $customer->get_billing_country() : '',
            ],
        ];
    }
}

if (!function_exists('krepling_account_add_payment_method_markup')) {
    function krepling_account_add_payment_method_markup()
    {
        $scriptData = function_exists('krepling_get_frontend_script_data') ? krepling_get_frontend_script_data() : [];
        $hosted = isset($scriptData['hosted_fields']) && is_array($scriptData['hosted_fields']) ? $scriptData['hosted_fields'] : [];
        $enabled = !empty($hosted['enabled']) && !empty($hosted['sdk_url']) && !empty($hosted['iframe_origin']) &&
            !empty($hosted['authorization_endpoint']) && !empty($hosted['tokenization_url']) && !empty($hosted['merchant_id']);

        if (!$enabled) {
            return '<p class="krepling-account-add-card__unavailable">' .
                esc_html__('Cards can\'t be added right now. Please try again later.', 'krepling-pay-for-woocommerce') .
                '</p>';
        }

        $config = [
            'enabled' => true,
            'context' => 'add_payment_method',
            'sdkUrl' => esc_url_raw((string) $hosted['sdk_url']),
            'iframeOrigin' => esc_url_raw((string) $hosted['iframe_origin']),
            'fieldUrl' => sanitize_text_field((string) ($hosted['field_url'] ?? '/hosted-fields/v2/field.html')),
            'authorizationEndpoint' => esc_url_raw((string) $hosted['authorization_endpoint']),
            'tokenizationUrl' => esc_url_raw((string) $hosted['tokenization_url']),
            'merchantId' => sanitize_text_field((string) $hosted['merchant_id']),
            'fieldHeight' => absint($hosted['field_height'] ?? 34),
            'source' => sanitize_text_field((string) ($hosted['source'] ?? 'woocommerce_iframe')),
            'baseUrl' => esc_url_raw((string) ($scriptData['base_url'] ?? '')),
            'customer' => krepling_account_customer_context(),
            'currentPaymentMethodId' => '',
        ];

        if (function_exists('krepling_block_checkout_enqueue_subscription_change_payment_script')) {
            krepling_block_checkout_enqueue_subscription_change_payment_script();
        }

        ob_start();
        ?>
        <div
            class="krepling-subscription-change-payment-block krepling-account-add-card krepling-block-checkout-content"
            data-krepling-change-payment-root="1"
            data-krepling-change-payment-config="<?php echo esc_attr(wp_json_encode($config)); ?>"
        >
            <div class="krepling-subscription-change-payment-block__content krepling-block-checkout-fields krepling-block-checkout-fields--blocks">
                <div class="krepling-subscription-change-payment-block__new-card krepling-block-payment-panel is-expanded" data-krepling-new-card-fields aria-hidden="false">
                    <?php
                    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Safe HTML generated by internal template helper.
                    echo krepling_get_guest_card_fields_markup([
                        'context' => 'blocks',
                        'title' => __('Card Details', 'krepling-pay-for-woocommerce'),
                    ]);
                    ?>
                    <p id="cardHolderNameError" class="krepling-card-message" role="alert" aria-live="polite"></p>
                    <p id="cardDetailsError" class="krepling-card-message" role="alert" aria-live="polite"></p>
                    <?php
                    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Safe HTML generated by internal template helper.
                    echo krepling_get_powered_footer_markup([
                        'context' => 'blocks',
                        'class' => 'krepling-block-checkout-footer',
                    ]);
                    ?>
                </div>
            </div>
        </div>
        <?php

        return (string) ob_get_clean();
    }
}

if (!function_exists('krepling_account_add_payment_method_assets')) {
    /** Card-field styles on the Add payment method page (checkout enqueues them itself). */
    function krepling_account_add_payment_method_assets()
    {
        if (!function_exists('is_add_payment_method_page') || !is_add_payment_method_page()) {
            return;
        }
        if (!function_exists('krepling_block_checkout_enqueue_style')) {
            return;
        }

        krepling_block_checkout_enqueue_style();
        if (function_exists('krepling_get_dynamic_css_vars')) {
            wp_add_inline_style('krepling-blocks-style', krepling_get_dynamic_css_vars());
        }
        if (function_exists('krepling_block_checkout_css_relative_path') && defined('KREPLING_PLUGIN_URL')) {
            $iconPath = krepling_block_checkout_css_relative_path('krepling-icons.css');
            wp_enqueue_style(
                'krepling-icons',
                KREPLING_PLUGIN_URL . $iconPath,
                ['krepling-blocks-style'],
                function_exists('krepling_block_checkout_asset_version') ? krepling_block_checkout_asset_version($iconPath) : null
            );
        }
    }
}
add_action('wp_enqueue_scripts', 'krepling_account_add_payment_method_assets', 20);
