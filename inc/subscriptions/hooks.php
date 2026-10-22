<?php

defined('ABSPATH') || exit;

if (!has_action('woocommerce_scheduled_subscription_payment_krepling', 'krepling_subscriptions_process_scheduled_payment')) {
    add_action(
        'woocommerce_scheduled_subscription_payment_krepling',
        'krepling_subscriptions_process_scheduled_payment',
        10,
        2
    );
}

if (!has_action('template_redirect', 'krepling_subscriptions_maybe_show_change_payment_success_notice')) {
    add_action(
        'template_redirect',
        'krepling_subscriptions_maybe_show_change_payment_success_notice',
        9
    );
}

if (!has_filter('woocommerce_subscription_payment_meta', 'krepling_subscriptions_payment_meta')) {
    add_filter(
        'woocommerce_subscription_payment_meta',
        'krepling_subscriptions_payment_meta',
        10,
        2
    );
}

if (!has_filter('woocommerce_subscription_payment_method_to_display', 'krepling_subscriptions_payment_method_to_display')) {
    add_filter(
        'woocommerce_subscription_payment_method_to_display',
        'krepling_subscriptions_payment_method_to_display',
        10,
        3
    );
}

if (!has_action('woocommerce_subscription_validate_payment_meta', 'krepling_subscriptions_validate_payment_meta')) {
    add_action(
        'woocommerce_subscription_validate_payment_meta',
        'krepling_subscriptions_validate_payment_meta',
        10,
        2
    );
}

if (!has_action('wcs_save_other_payment_meta', 'krepling_subscriptions_save_other_payment_meta')) {
    add_action(
        'wcs_save_other_payment_meta',
        'krepling_subscriptions_save_other_payment_meta',
        10,
        4
    );
}

// A shopper paid a failed renewal (KRPL-455): future renewals must use the card they
// just paid with. WooCommerce Subscriptions 2.0+ fires this action with
// ($subscription, $renewal_order); the old woocommerce_subscriptions_changed_failing_
// payment_method_{gateway} name we listened on no longer reached us, so the
// subscription kept charging the card that had failed.
if (!has_action('woocommerce_subscription_failing_payment_method_updated_krepling', 'krepling_subscriptions_failing_payment_method_updated')) {
    add_action(
        'woocommerce_subscription_failing_payment_method_updated_krepling',
        'krepling_subscriptions_failing_payment_method_updated',
        10,
        2
    );
}

if (!has_filter('woocommerce_get_customer_payment_tokens', 'krepling_subscriptions_filter_customer_payment_tokens')) {
    add_filter(
        'woocommerce_get_customer_payment_tokens',
        'krepling_subscriptions_filter_customer_payment_tokens',
        10,
        3
    );
}

if (!has_filter('woocommerce_get_order_payment_tokens', 'krepling_subscriptions_filter_order_payment_tokens')) {
    add_filter(
        'woocommerce_get_order_payment_tokens',
        'krepling_subscriptions_filter_order_payment_tokens',
        10,
        2
    );
}

if (
    !has_action(
        'woocommerce_product_options_general_product_data',
        'krepling_subscriptions_render_debug_renewal_override_field'
    )
) {
    add_action(
        'woocommerce_product_options_general_product_data',
        'krepling_subscriptions_render_debug_renewal_override_field',
        30
    );
}

if (
    !has_action(
        'woocommerce_admin_process_product_object',
        'krepling_subscriptions_save_debug_renewal_override_field'
    )
) {
    add_action(
        'woocommerce_admin_process_product_object',
        'krepling_subscriptions_save_debug_renewal_override_field',
        30,
        1
    );
}

if (
    !has_action(
        'woocommerce_checkout_subscription_created',
        'krepling_subscriptions_handle_checkout_created_subscription'
    )
) {
    add_action(
        'woocommerce_checkout_subscription_created',
        'krepling_subscriptions_handle_checkout_created_subscription',
        10,
        1
    );
}

if (
    !has_action(
        'woocommerce_subscription_payment_complete',
        'krepling_subscriptions_handle_subscription_payment_complete'
    )
) {
    add_action(
        'woocommerce_subscription_payment_complete',
        'krepling_subscriptions_handle_subscription_payment_complete',
        20,
        1
    );
}

if (
    !has_action(
        'woocommerce_subscription_status_active',
        'krepling_subscriptions_handle_subscription_status_active'
    )
) {
    add_action(
        'woocommerce_subscription_status_active',
        'krepling_subscriptions_handle_subscription_status_active',
        20,
        1
    );
}
