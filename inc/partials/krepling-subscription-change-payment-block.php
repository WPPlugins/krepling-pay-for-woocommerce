<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template variables are local to this include file.

$krepling_change_payment_title = isset($args['title']) ? trim((string) $args['title']) : '';
$krepling_change_payment_description = isset($args['description'])
    ? trim((string) $args['description'])
    : '';
$krepling_change_payment_order = function_exists('krepling_subscriptions_get_change_payment_target_order')
    ? krepling_subscriptions_get_change_payment_target_order()
    : null;
if (!($krepling_change_payment_order instanceof WC_Order) && function_exists('krepling_subscriptions_get_current_pay_order')) {
    $krepling_change_payment_order = krepling_subscriptions_get_current_pay_order();
}
$krepling_change_payment_tokens = $krepling_change_payment_order instanceof WC_Order &&
    function_exists('krepling_subscriptions_get_customer_payment_tokens_for_order')
        ? krepling_subscriptions_get_customer_payment_tokens_for_order($krepling_change_payment_order)
        : [];
$krepling_posted_token_id = function_exists('krepling_subscriptions_posted_wc_payment_token_id')
    ? absint(krepling_subscriptions_posted_wc_payment_token_id('krepling'))
    : 0;
$krepling_preferred_token_id = $krepling_change_payment_order instanceof WC_Order &&
    function_exists('krepling_subscriptions_get_preferred_change_payment_token_id')
        ? absint(krepling_subscriptions_get_preferred_change_payment_token_id($krepling_change_payment_order))
        : 0;
$krepling_selected_token_id = $krepling_posted_token_id > 0
    ? $krepling_posted_token_id
    : $krepling_preferred_token_id;
$krepling_visible_token_ids = array_map(
    static function ($payment_token) {
        return $payment_token instanceof WC_Payment_Token ? absint($payment_token->get_id()) : 0;
    },
    is_array($krepling_change_payment_tokens) ? $krepling_change_payment_tokens : []
);
if ($krepling_selected_token_id > 0 && !in_array($krepling_selected_token_id, $krepling_visible_token_ids, true)) {
    $krepling_selected_token_id = 0;
}
$krepling_use_new_card = empty($krepling_change_payment_tokens) || $krepling_selected_token_id < 1;
$krepling_show_apple_pay_change_payment = $krepling_change_payment_order instanceof WC_Order &&
    function_exists('krepling_is_apple_pay_frontend_available') &&
    krepling_is_apple_pay_frontend_available() &&
    function_exists('krepling_apple_pay_subscriptions_enabled') &&
    krepling_apple_pay_subscriptions_enabled() &&
    function_exists('krepling_subscriptions_is_subscription_order') &&
    krepling_subscriptions_is_subscription_order($krepling_change_payment_order);
$krepling_apple_pay_change_payment_markup = $krepling_show_apple_pay_change_payment &&
    function_exists('krepling_get_apple_pay_markup')
        ? krepling_get_apple_pay_markup('subscription_change_payment', null, $krepling_change_payment_order)
        : '';
$krepling_gateway_label = function_exists('krepling_get_gateway_button_title')
    ? krepling_get_gateway_button_title()
    : __('Krepling Pay', 'krepling-pay-for-woocommerce');
$krepling_frontend_script_data = function_exists('krepling_get_frontend_script_data')
    ? krepling_get_frontend_script_data()
    : [];
$krepling_hosted_fields_config = isset($krepling_frontend_script_data['hosted_fields']) && is_array($krepling_frontend_script_data['hosted_fields'])
    ? $krepling_frontend_script_data['hosted_fields']
    : [];
$krepling_change_payment_hosted_fields_enabled = !empty($krepling_hosted_fields_config['enabled']) &&
    !empty($krepling_hosted_fields_config['sdk_url']) &&
    !empty($krepling_hosted_fields_config['iframe_origin']) &&
    !empty($krepling_hosted_fields_config['authorization_endpoint']) &&
    !empty($krepling_hosted_fields_config['tokenization_url']) &&
    !empty($krepling_hosted_fields_config['merchant_id']);
$krepling_change_payment_customer_context = [];
$krepling_change_payment_source_meta = [];

if ($krepling_change_payment_order instanceof WC_Order) {
    $krepling_change_payment_customer_context = [
        'firstName' => $krepling_change_payment_order->get_billing_first_name(),
        'lastName' => $krepling_change_payment_order->get_billing_last_name(),
        'email' => $krepling_change_payment_order->get_billing_email(),
        'phone' => $krepling_change_payment_order->get_billing_phone(),
        'billingAddress' => [
            'line1' => $krepling_change_payment_order->get_billing_address_1(),
            'line2' => $krepling_change_payment_order->get_billing_address_2(),
            'city' => $krepling_change_payment_order->get_billing_city(),
            'state' => $krepling_change_payment_order->get_billing_state(),
            'postalCode' => $krepling_change_payment_order->get_billing_postcode(),
            'country' => $krepling_change_payment_order->get_billing_country(),
        ],
    ];

    if (function_exists('krepling_subscriptions_fill_missing_recurring_meta_from_sources')) {
        $krepling_change_payment_source_meta = krepling_subscriptions_fill_missing_recurring_meta_from_sources(
            $krepling_change_payment_order,
            []
        );
    }
}

$krepling_change_payment_hosted_fields_bootstrap = [
    'enabled' => (bool) $krepling_change_payment_hosted_fields_enabled,
    'sdkUrl' => esc_url_raw((string) ($krepling_hosted_fields_config['sdk_url'] ?? '')),
    'iframeOrigin' => esc_url_raw((string) ($krepling_hosted_fields_config['iframe_origin'] ?? '')),
    'fieldUrl' => sanitize_text_field((string) ($krepling_hosted_fields_config['field_url'] ?? '/hosted-fields/v2/field.html')),
    'authorizationEndpoint' => esc_url_raw((string) ($krepling_hosted_fields_config['authorization_endpoint'] ?? '')),
    'tokenizationUrl' => esc_url_raw((string) ($krepling_hosted_fields_config['tokenization_url'] ?? '')),
    'merchantId' => sanitize_text_field((string) ($krepling_hosted_fields_config['merchant_id'] ?? '')),
    'fieldHeight' => absint($krepling_hosted_fields_config['field_height'] ?? 34),
    'source' => sanitize_text_field((string) ($krepling_hosted_fields_config['source'] ?? 'woocommerce_iframe')),
    'baseUrl' => esc_url_raw((string) ($krepling_frontend_script_data['base_url'] ?? '')),
    'customer' => $krepling_change_payment_customer_context,
    'currentPaymentMethodId' => sanitize_text_field((string) ($krepling_change_payment_source_meta['payment_method_id'] ?? '')),
];

if (function_exists('krepling_subscriptions_debug_log')) {
    // phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended -- Read-only request inspection for change-payment debug logging.
    $krepling_request_method = isset($_SERVER['REQUEST_METHOD']) && !is_array($_SERVER['REQUEST_METHOD'])
        ? strtoupper(sanitize_text_field(wp_unslash((string) $_SERVER['REQUEST_METHOD'])))
        : '';
    $krepling_request_uri = isset($_SERVER['REQUEST_URI']) && !is_array($_SERVER['REQUEST_URI'])
        ? sanitize_text_field(wp_unslash((string) $_SERVER['REQUEST_URI']))
        : '';
    $krepling_posted_change_payment = isset($_POST['woocommerce_change_payment']) && !is_array($_POST['woocommerce_change_payment'])
        ? absint(wp_unslash((string) $_POST['woocommerce_change_payment']))
        : 0;
    $krepling_query_change_payment = isset($_GET['change_payment_method']) && !is_array($_GET['change_payment_method'])
        ? absint(wp_unslash((string) $_GET['change_payment_method']))
        : 0;
    $krepling_query_order_pay = isset($_GET['order-pay']) && !is_array($_GET['order-pay'])
        ? absint(wp_unslash((string) $_GET['order-pay']))
        : 0;

    krepling_subscriptions_debug_log('change_payment.block_template_render', [
        'request_method' => $krepling_request_method,
        'request_uri' => $krepling_request_uri,
        'order_id' => $krepling_change_payment_order instanceof WC_Order ? $krepling_change_payment_order->get_id() : 0,
        'token_count' => is_array($krepling_change_payment_tokens) ? count($krepling_change_payment_tokens) : 0,
        'posted_token_id' => $krepling_posted_token_id,
        'preferred_token_id' => $krepling_preferred_token_id,
        'selected_token_id' => $krepling_selected_token_id,
        'use_new_card' => $krepling_use_new_card,
        'has_woocommerce_pay_post' => isset($_POST['woocommerce_pay']),
        'has_woocommerce_pay_nonce_post' => isset($_POST['woocommerce-pay-nonce']),
        'has_wcsnonce_post' => isset($_POST['_wcsnonce']),
        'posted_payment_method' => isset($_POST['payment_method']) && !is_array($_POST['payment_method'])
            ? sanitize_text_field(wp_unslash((string) $_POST['payment_method']))
            : '',
        'posted_wc_token_selector' => isset($_POST['wc-krepling-payment-token']) && !is_array($_POST['wc-krepling-payment-token'])
            ? sanitize_text_field(wp_unslash((string) $_POST['wc-krepling-payment-token']))
            : '',
        'posted_change_payment_target' => $krepling_posted_change_payment,
        'query_change_payment_target' => $krepling_query_change_payment,
        'query_order_pay' => $krepling_query_order_pay,
        'will_output_woocommerce_pay_fields' => $krepling_change_payment_order instanceof WC_Order,
    ]);
    // phpcs:enable WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended
}

if (function_exists('krepling_block_checkout_enqueue_subscription_change_payment_script')) {
    krepling_block_checkout_enqueue_subscription_change_payment_script();
}
?>
<div
    class="krepling-subscription-change-payment-block krepling-block-checkout-content"
    data-krepling-change-payment-root="1"
    data-krepling-change-payment-config="<?php echo esc_attr(wp_json_encode($krepling_change_payment_hosted_fields_bootstrap)); ?>"
>
    <div class="krepling-subscription-change-payment-block__content krepling-block-checkout-fields krepling-block-checkout-fields--blocks">
        <?php if ($krepling_change_payment_title !== '') : ?>
            <p class="krepling-subscription-change-payment-block__title">
                <strong><?php echo esc_html($krepling_change_payment_title); ?></strong>
            </p>
        <?php endif; ?>

        <?php if ($krepling_change_payment_description !== '') : ?>
            <p class="krepling-subscription-change-payment-block__description">
                <?php echo esc_html($krepling_change_payment_description); ?>
            </p>
        <?php endif; ?>

        <?php if ($krepling_apple_pay_change_payment_markup !== '') : ?>
            <div class="krepling-subscription-change-payment-block__express-option">
                <?php
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Safe HTML generated by internal template helper.
                echo $krepling_apple_pay_change_payment_markup;
                ?>
            </div>
        <?php endif; ?>

        <?php if (!empty($krepling_change_payment_tokens)) : ?>
            <div class="krepling-subscription-change-payment-block__options">
                <div
                    class="krepling-subscription-token-selector"
                    data-krepling-subscription-token-selector
                >
                    <input
                        type="hidden"
                        name="wc-krepling-payment-token"
                        id="wc-krepling-payment-token"
                        value="<?php echo esc_attr($krepling_use_new_card ? 'new' : (string) $krepling_selected_token_id); ?>"
                    >

                    <div class="krepling-subscription-token-list">
                        <?php foreach ($krepling_change_payment_tokens as $krepling_payment_token) : ?>
                            <?php
                            $krepling_token_id = absint($krepling_payment_token->get_id());
                            $krepling_token_meta = function_exists('krepling_subscriptions_payment_token_to_meta')
                                ? krepling_subscriptions_payment_token_to_meta($krepling_payment_token, [])
                                : [];
                            $krepling_token_brand = (string) ($krepling_token_meta['card_type'] ?? $krepling_token_meta['card_brand'] ?? '');
                            $krepling_token_last4 = sanitize_text_field((string) ($krepling_token_meta['card_last4'] ?? ''));
                            $krepling_token_expiry = sanitize_text_field((string) ($krepling_token_meta['card_expiry'] ?? ''));
                            $krepling_token_selected = $krepling_token_id === $krepling_selected_token_id && !$krepling_use_new_card;
                            $krepling_token_label = function_exists('krepling_subscriptions_format_card_brand_label')
                                ? krepling_subscriptions_format_card_brand_label($krepling_token_brand)
                                : __('Card', 'krepling-pay-for-woocommerce');
                            if ($krepling_token_label === '') {
                                $krepling_token_label = __('Card', 'krepling-pay-for-woocommerce');
                            }
                            ?>
                            <button
                                type="button"
                                class="krepling-subscription-token-option<?php echo esc_attr($krepling_token_selected ? ' is-active active_card' : ''); ?>"
                                data-krepling-token-button
                                data-krepling-mode="saved"
                                data-krepling-token-id="<?php echo esc_attr((string) $krepling_token_id); ?>"
                                aria-pressed="<?php echo esc_attr($krepling_token_selected ? 'true' : 'false'); ?>"
                            >
                                <span class="krepling-subscription-token-option__radio" aria-hidden="true"></span>
                                <span class="krepling-subscription-token-option__label">
                                    <?php
                                    echo esc_html(
                                        sprintf(
                                            /* translators: 1: card brand, 2: card last four, 3: card expiry */
                                            __('%1$s ending in %2$s (expires %3$s)', 'krepling-pay-for-woocommerce'),
                                            $krepling_token_label,
                                            $krepling_token_last4 !== '' ? $krepling_token_last4 : __('saved card', 'krepling-pay-for-woocommerce'),
                                            $krepling_token_expiry !== '' ? $krepling_token_expiry : __('N/A', 'krepling-pay-for-woocommerce')
                                        )
                                    );
                                    ?>
                                </span>
                            </button>
                        <?php endforeach; ?>
                    </div>

                    <div class="krepling-subscription-change-payment-block__alternate-label">
                        <?php echo esc_html__('Use another payment method.', 'krepling-pay-for-woocommerce'); ?>
                    </div>

                    <div
                        class="krepling-subscription-change-payment-panel<?php echo esc_attr($krepling_use_new_card ? ' is-active active_card' : ''); ?>"
                        data-krepling-new-card-panel
                    >
                        <button
                            type="button"
                            class="krepling-subscription-change-payment-panel__selector"
                            data-krepling-token-button
                            data-krepling-mode="new"
                            data-krepling-token-id=""
                            aria-pressed="<?php echo esc_attr($krepling_use_new_card ? 'true' : 'false'); ?>"
                        >
                            <span class="krepling-subscription-token-option__radio" aria-hidden="true"></span>
                            <span class="krepling-subscription-change-payment-panel__gateway-name">
                                <?php echo esc_html($krepling_gateway_label); ?>
                            </span>
                        </button>

                        <div
                            class="krepling-subscription-change-payment-block__new-card krepling-block-payment-panel<?php echo esc_attr($krepling_use_new_card ? ' is-expanded' : ' is-collapsed'); ?>"
                            data-krepling-new-card-fields
                            aria-hidden="<?php echo esc_attr($krepling_use_new_card ? 'false' : 'true'); ?>"
                            style="<?php echo esc_attr($krepling_use_new_card ? '' : 'max-height:0px;'); ?>"
                        >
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
                                'class' => 'krepling-block-checkout-footer krepling-subscription-change-payment-panel__footer',
                            ]);
                            ?>
                        </div>
                    </div>
                </div>
            </div>
        <?php else : ?>
            <div class="krepling-subscription-change-payment-block__alternate-label">
                <?php echo esc_html__('Use another payment method.', 'krepling-pay-for-woocommerce'); ?>
            </div>

            <div class="krepling-subscription-change-payment-panel is-active active_card">
                <button type="button" class="krepling-subscription-change-payment-panel__selector" disabled aria-pressed="true">
                    <span class="krepling-subscription-token-option__radio" aria-hidden="true"></span>
                    <span class="krepling-subscription-change-payment-panel__gateway-name">
                        <?php echo esc_html($krepling_gateway_label); ?>
                    </span>
                </button>

                <div
                    class="krepling-subscription-change-payment-block__new-card krepling-block-payment-panel is-expanded"
                    data-krepling-new-card-fields
                    aria-hidden="false"
                >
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
                        'class' => 'krepling-block-checkout-footer krepling-subscription-change-payment-panel__footer',
                    ]);
                    ?>
                </div>
            </div>
        <?php endif; ?>

        <p class="krepling-standard-checkout-note">
            <?php
            echo esc_html(
                $krepling_apple_pay_change_payment_markup !== ''
                    ? __('Use Apple Pay to update this subscription immediately, or choose another option below and use WooCommerce\'s Place order button.', 'krepling-pay-for-woocommerce')
                    : __('Use WooCommerce\'s Place order button to confirm the payment-method update for this subscription.', 'krepling-pay-for-woocommerce')
            );
            ?>
        </p>

        <?php if ($krepling_change_payment_order instanceof WC_Order) : ?>
            <input type="hidden" name="woocommerce_pay" value="1">
            <?php wp_nonce_field('woocommerce-pay', 'woocommerce-pay-nonce'); ?>
        <?php endif; ?>
    </div>
</div>
