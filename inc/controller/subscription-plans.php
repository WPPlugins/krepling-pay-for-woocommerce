<?php
/**
 * Krepling subscription PLANS (gateway-side — NOT WooCommerce Subscriptions).
 *
 * Ported from krepling-pay-working: normalizes the Krepling services
 * `/subscriptions/plans/active` response into the shape the legacy-checkout
 * subscription UI (the One-time / Subscribe + plans selector) and payment flow
 * consume. Pure helpers + a debug wrapper; no hooks.
 */

defined('ABSPATH') || exit;

if (!function_exists('krepling_log_subscription_debug')) {
    /**
     * Thin wrapper over the plugin's subscription debug logger so the ported
     * code (which calls krepling_log_subscription_debug) works here, where the
     * logger is named krepling_subscriptions_debug_log.
     */
    function krepling_log_subscription_debug($label, $data = null, $isError = false)
    {
        if (function_exists('krepling_subscriptions_debug_log')) {
            krepling_subscriptions_debug_log($label, $data);
        }
    }
}

function krepling_plan_interval_key($billingInterval, $customFrequencyNumber = null, $customFrequencyUnit = '')
{
    if (!empty($customFrequencyNumber) && !empty($customFrequencyUnit)) {
        return sanitize_key((string) $customFrequencyUnit);
    }

    return sanitize_key((string) $billingInterval);
}

function krepling_plan_interval_count($customFrequencyNumber = null)
{
    $count = absint($customFrequencyNumber);
    return $count > 0 ? $count : 1;
}

function krepling_plan_effective_interval_count($intervalCount = null, $customFrequencyNumber = null)
{
    $customCount = absint($customFrequencyNumber);
    if ($customCount > 0) {
        return $customCount;
    }

    $baseCount = absint($intervalCount);
    return $baseCount > 0 ? $baseCount : 1;
}

function krepling_plan_interval_unit_label($intervalKey, $count = 1)
{
    $singular = 'month';
    $plural = 'months';

    switch (sanitize_key((string) $intervalKey)) {
        case 'day':
            $singular = 'day';
            $plural = 'days';
            break;
        case 'week':
            $singular = 'week';
            $plural = 'weeks';
            break;
        case 'year':
            $singular = 'year';
            $plural = 'years';
            break;
    }

    return absint($count) === 1 ? $singular : $plural;
}

function krepling_plan_minor_to_amount($minor)
{
    return number_format(((int) $minor) / 100, 2, '.', '');
}

function krepling_normalize_gateway_plan_item($plan)
{
    if (is_object($plan)) {
        $plan = json_decode(wp_json_encode($plan), true);
    }

    if (!is_array($plan)) {
        return null;
    }

    $customFrequencyNumber = isset($plan['custom_frequency_number'])
        ? absint($plan['custom_frequency_number'])
        : 0;
    $customFrequencyUnit = isset($plan['custom_frequency_unit'])
        ? sanitize_key((string) $plan['custom_frequency_unit'])
        : '';
    $billingInterval = isset($plan['billing_interval'])
        ? sanitize_key((string) $plan['billing_interval'])
        : 'month';
    $priceMinor = isset($plan['price_minor'])
        ? (int) $plan['price_minor']
        : (isset($plan['price']) ? (int) round(((float) $plan['price']) * 100) : 0);
    $discountRule = isset($plan['discount_rule']) ? max(0, (int) $plan['discount_rule']) : 0;
    $intervalCountRaw = isset($plan['interval_count']) ? absint($plan['interval_count']) : 0;
    // Describe the plan exactly as the gateway bills it: one charge every
    // interval_count x billing_interval (0 counts as 1), payment_count charges in total
    // when set. The gateway ignores custom_frequency_*, so checkout must too.
    $intervalKey = krepling_plan_interval_key($billingInterval);
    $intervalCount = max(1, $intervalCountRaw);
    $paymentCount = isset($plan['payment_count']) ? absint($plan['payment_count']) : 0;
    $customFrequencyNumber = 0;
    $customFrequencyUnit = '';
    $comparisonPriceMinor = 0;
    $conversionNudgeRaw = isset($plan['conversion_nudge'])
        ? sanitize_text_field((string) $plan['conversion_nudge'])
        : '';

    if ($discountRule > 0 && $discountRule < 100 && $priceMinor > 0) {
        $comparisonPriceMinor = (int) round($priceMinor / ((100 - $discountRule) / 100));
    }

    return array(
        'id'                     => isset($plan['id'])
            ? sanitize_text_field((string) $plan['id'])
            : (isset($plan['plan_id']) ? sanitize_text_field((string) $plan['plan_id']) : ''),
        'name'                   => isset($plan['name']) ? sanitize_text_field((string) $plan['name']) : '',
        'description'            => isset($plan['description']) ? sanitize_textarea_field((string) $plan['description']) : '',
        'currency'               => isset($plan['currency']) ? sanitize_text_field((string) $plan['currency']) : '',
        'status'                 => isset($plan['status']) ? sanitize_key((string) $plan['status']) : '',
        'billing_interval'       => $billingInterval,
        'interval_count'         => $intervalCount,
        'payment_count'          => $paymentCount,
        'trial_days'             => isset($plan['trial_days']) ? absint($plan['trial_days']) : 0,
        'custom_frequency_number'=> $customFrequencyNumber,
        'custom_frequency_unit'  => $customFrequencyUnit,
        'interval_unit'          => $intervalKey,
        'interval_unit_label'    => krepling_plan_interval_unit_label($intervalKey, $intervalCount),
        'interval_count_display' => $intervalCount,
        'price_minor'            => $priceMinor,
        'price'                  => krepling_plan_minor_to_amount($priceMinor),
        'discount_rule'          => $discountRule,
        'comparison_price_minor' => $comparisonPriceMinor,
        'comparison_price'       => $comparisonPriceMinor > 0 ? krepling_plan_minor_to_amount($comparisonPriceMinor) : '',
        'conversion_nudge'       => $conversionNudgeRaw !== '' ? sanitize_key($conversionNudgeRaw) : '',
        'conversion_nudge_label' => $conversionNudgeRaw,
    );
}

function krepling_extract_gateway_plan_items($decoded)
{
    if (!is_array($decoded)) {
        return array();
    }

    $rawItems = array();
    if (isset($decoded['plans']) && is_array($decoded['plans'])) {
        $rawItems = $decoded['plans'];
    } elseif (isset($decoded['results']) && is_array($decoded['results'])) {
        $rawItems = $decoded['results'];
    } elseif (isset($decoded['items']) && is_array($decoded['items'])) {
        $rawItems = $decoded['items'];
    }

    $items = array();
    foreach ($rawItems as $rawItem) {
        $normalized = krepling_normalize_gateway_plan_item($rawItem);

        if ($normalized === null) {
            continue;
        }

        if ($normalized['status'] !== '' && $normalized['status'] !== 'active') {
            continue;
        }

        $items[] = $normalized;
    }

    return $items;
}

function krepling_select_best_subscription_plan(array $plans)
{
    $bestPlan = null;

    foreach ($plans as $plan) {
        if (!is_array($plan)) {
            continue;
        }

        if (
            $bestPlan === null ||
            (int) $plan['discount_rule'] > (int) $bestPlan['discount_rule']
        ) {
            $bestPlan = $plan;
        }
    }

    return $bestPlan;
}

/**
 * Read the shopper's subscription selection from the request (the hidden inputs
 * the JS maintains). Adapted from krepling-pay-working: it does NOT hard-fail
 * the payment when subscribe mode is missing a plan — it downgrades to one_time
 * instead, so a not-yet-wired subscription never blocks a sale (capture-only).
 */
function krepling_read_subscription_selection()
{
    $mode = krepling_request_string('subscription_mode');
    $mode = $mode === 'subscribe' ? 'subscribe' : 'one_time';

    $selection = array(
        'mode'                 => $mode,
        'plan_id'              => '',
        'plan_name'            => '',
        'plan_price_minor'     => 0,
        'plan_interval_unit'   => '',
        'plan_interval_count'  => 1,
        'plan_discount_rule'   => 0,
    );

    if ($mode !== 'subscribe') {
        return $selection;
    }

    $selection['plan_id'] = krepling_request_string('subscription_plan_id');

    // Subscribe with no plan chosen — record as one-time rather than blocking
    // the charge (the recurring create is not wired yet).
    if ($selection['plan_id'] === '') {
        $selection['mode'] = 'one_time';
        return $selection;
    }

    $selection['plan_name'] = krepling_request_string('subscription_plan_name');
    $selection['plan_price_minor'] = krepling_request_int('subscription_plan_price_minor');
    $selection['plan_interval_unit'] = sanitize_key(krepling_request_string('subscription_plan_interval_unit'));
    $selection['plan_interval_count'] = max(1, krepling_request_int('subscription_plan_interval_count'));
    $selection['plan_discount_rule'] = krepling_request_int('subscription_plan_discount_rule');

    return $selection;
}

/**
 * Persist the subscription selection on the order (meta + an order note). Pure
 * capture — does NOT create a recurring subscription (that needs the gateway's
 * tokenized subscription-create contract; see krepling-subscription-port memo).
 * Ported from krepling-pay-working.
 */
function krepling_store_subscription_selection_on_order($order, array $selection)
{
    if (!($order instanceof WC_Order)) {
        return;
    }

    $order->update_meta_data('_krepling_checkout_mode', $selection['mode']);

    if ($selection['mode'] !== 'subscribe') {
        $order->delete_meta_data('_krepling_subscription_plan_id');
        $order->delete_meta_data('_krepling_subscription_plan_name');
        $order->delete_meta_data('_krepling_subscription_plan_price_minor');
        $order->delete_meta_data('_krepling_subscription_plan_interval_unit');
        $order->delete_meta_data('_krepling_subscription_plan_interval_count');
        $order->delete_meta_data('_krepling_subscription_plan_discount_rule');
        $order->save();
        return;
    }

    $order->update_meta_data('_krepling_subscription_plan_id', $selection['plan_id']);
    $order->update_meta_data('_krepling_subscription_plan_name', $selection['plan_name']);
    $order->update_meta_data('_krepling_subscription_plan_price_minor', $selection['plan_price_minor']);
    $order->update_meta_data('_krepling_subscription_plan_interval_unit', $selection['plan_interval_unit']);
    $order->update_meta_data('_krepling_subscription_plan_interval_count', $selection['plan_interval_count']);
    $order->update_meta_data('_krepling_subscription_plan_discount_rule', $selection['plan_discount_rule']);

    $note = 'Checkout captured a Krepling subscription selection';
    if ($selection['plan_name'] !== '') {
        $note .= ': ' . $selection['plan_name'];
    }
    $note .= '. (Recurring subscription create not yet wired — selection stored for follow-up.)';

    $order->add_order_note($note);
    $order->save();
}

/**
 * The merchant's active plan with this id, as the gateway reports it (normalized), or null.
 * Checkout must price a subscription from this, never from values the browser posts.
 */
function krepling_trusted_subscription_plan($planId)
{
    $planId = sanitize_text_field((string) $planId);
    if ($planId === '' || !function_exists('krepling_services_json_request')) {
        return null;
    }

    $response = krepling_services_json_request('POST', '/subscriptions/plans/active', array(), true);
    if (is_wp_error($response)) {
        return null;
    }
    $statusCode = (int) wp_remote_retrieve_response_code($response);
    $decoded = json_decode(wp_remote_retrieve_body($response), true);
    if ($statusCode < 200 || $statusCode >= 300 || !is_array($decoded)) {
        return null;
    }

    foreach (krepling_extract_gateway_plan_items($decoded) as $plan) {
        if (is_array($plan) && isset($plan['id']) && (string) $plan['id'] === $planId) {
            return $plan;
        }
    }

    return null;
}

/**
 * Apply a plan's subscribe-and-save percentage to the order as a negative fee, so the
 * order total, the first charge and every renewal equal the price checkout showed
 * (cart total less the discount, rounded to the cent like the checkout display).
 * Idempotent: an order only ever gets one subscription discount line.
 */
function krepling_apply_subscription_discount_to_order(WC_Order $order, array $plan)
{
    $discountRule = isset($plan['discount_rule']) ? (int) $plan['discount_rule'] : 0;
    if ($discountRule <= 0 || $discountRule >= 100 || $order->get_meta('_krepling_subscription_discount_applied')) {
        return;
    }

    $decimals = function_exists('wc_get_price_decimals') ? (int) wc_get_price_decimals() : 2;
    $factor = pow(10, $decimals);
    $totalMinor = (int) round((float) $order->get_total() * $factor);
    if ($totalMinor <= 0) {
        return;
    }
    $discountedMinor = (int) round($totalMinor * (100 - $discountRule) / 100);
    $discountMinor = $totalMinor - $discountedMinor;
    if ($discountMinor <= 0) {
        return;
    }

    $fee = new WC_Order_Item_Fee();
    $fee->set_name(sprintf(
        /* translators: %d: subscription discount percentage */
        __('Subscribe & save (%d%%)', 'krepling-pay-for-woocommerce'),
        $discountRule
    ));
    $fee->set_amount((string) (-$discountMinor / $factor));
    $fee->set_total((string) (-$discountMinor / $factor));
    $fee->set_tax_status('none');
    $order->add_item($fee);
    // Keep the taxes already calculated on the cart; the discount is applied to the final total.
    $order->calculate_totals(false);
    $order->update_meta_data('_krepling_subscription_discount_applied', $discountRule);
    $order->update_meta_data('_krepling_subscription_plan_discount_rule', $discountRule);
    $order->save();
}
