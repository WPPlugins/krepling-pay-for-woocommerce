<?php
/**
 * Krepling portal → WooCommerce: refunds made outside the store (KRPL-809).
 *
 * A refund made in the Krepling merchant portal (or by Krepling support) returns the money, but
 * WooCommerce never heard of it, so the order stayed "Processing". Every 15 minutes WP-Cron asks
 * krepling-services POST /checkout/refund/feed for refunds made since the last check and records
 * each on its order as a WooCommerce refund with refund_payment = false: WooCommerce does NOT
 * call Krepling again and no money moves. Refunds made from WooCommerce itself aren't in the feed.
 *
 * Safe to repeat: each Krepling refund id is recorded on its order (meta _krepling_portal_refund_ids)
 * and never applied twice; an order is matched only when it's paid with Krepling and its
 * transaction id, order key or order number matches the payment; a refund bigger than what's
 * left to refund on the order isn't recorded (a note explains it).
 */

defined('ABSPATH') || exit;

if (!defined('KREPLING_PORTAL_REFUND_SYNC_HOOK')) {
    define('KREPLING_PORTAL_REFUND_SYNC_HOOK', 'krepling_portal_refund_sync');
    define('KREPLING_PORTAL_REFUND_CURSOR', 'krepling_portal_refund_cursor');
    define('KREPLING_PORTAL_REFUND_META', '_krepling_portal_refund_ids');
    define('KREPLING_PORTAL_REFUND_FIRST_LOOKBACK', 7 * DAY_IN_SECONDS);
}

if (!function_exists('krepling_portal_refund_find_order')) {
    /** The store order a feed item belongs to, or null. Only Krepling-paid orders that match. */
    function krepling_portal_refund_find_order(array $item)
    {
        $orderId = absint($item['orderId'] ?? 0);
        $reference = (string) ($item['orderReference'] ?? '');
        $order = $orderId > 0 ? wc_get_order($orderId) : false;

        if (!$order && strpos($reference, 'wc_order_') === 0 && function_exists('wc_get_order_id_by_order_key')) {
            $order = wc_get_order(wc_get_order_id_by_order_key($reference));
        }
        if (!($order instanceof WC_Order) || $order instanceof WC_Order_Refund) {
            return null;
        }
        if ($order->get_payment_method() !== 'krepling') {
            return null;
        }

        $transaction = (string) $order->get_transaction_id();
        $matches = ($transaction !== '' && in_array($transaction, [(string) ($item['paymentId'] ?? ''), (string) ($item['transactionId'] ?? '')], true))
            || ($reference !== '' && $reference === (string) $order->get_order_key())
            || ($reference !== '' && preg_match('/^woo_[A-Za-z]+_' . preg_quote((string) $order->get_id(), '/') . '$/', $reference));

        return $matches ? $order : null;
    }
}

if (!function_exists('krepling_portal_refund_apply')) {
    /** Record one Krepling refund on its order. Returns "recorded", "skipped" or "not_found". */
    function krepling_portal_refund_apply(array $item)
    {
        $refundId = sanitize_text_field((string) ($item['refundId'] ?? ''));
        $amountMinor = absint($item['amountMinor'] ?? 0);
        if ($refundId === '' || $amountMinor <= 0) {
            return 'skipped';
        }
        $order = krepling_portal_refund_find_order($item);
        if (!$order) {
            return 'not_found';
        }

        $recorded = $order->get_meta(KREPLING_PORTAL_REFUND_META);
        $recorded = is_array($recorded) ? $recorded : [];
        if (in_array($refundId, $recorded, true)) {
            return 'skipped';
        }
        $remember = function () use ($order, $recorded, $refundId) {
            $recorded[] = $refundId;
            $order->update_meta_data(KREPLING_PORTAL_REFUND_META, array_values(array_slice($recorded, -50)));
            $order->save();
        };

        $currency = strtoupper((string) ($item['currency'] ?? ''));
        $amount = $amountMinor / 100;
        $amountText = html_entity_decode(
            wp_strip_all_tags(wc_price($amount, ['currency' => $order->get_currency()])),
            ENT_QUOTES,
            'UTF-8'
        );
        $where = ($item['refundedBy'] ?? '') === 'admin'
            ? __('by Krepling support', 'krepling-pay-for-woocommerce')
            : __('in the Krepling merchant portal', 'krepling-pay-for-woocommerce');

        $remaining = (float) $order->get_total() - (float) $order->get_total_refunded();
        if (($currency !== '' && $currency !== strtoupper((string) $order->get_currency())) || $amount > $remaining + 0.005) {
            $order->add_order_note(sprintf(
                /* translators: 1: amount, 2: where it was refunded */
                __('Krepling refunded %1$s %2$s, but it wasn\'t recorded here because it doesn\'t fit this order (more than is left to refund, or another currency). Check the order and record it by hand if needed.', 'krepling-pay-for-woocommerce'),
                $amountText,
                $where
            ));
            $remember();
            return 'skipped';
        }

        $refund = wc_create_refund([
            'order_id' => $order->get_id(),
            'amount' => wc_format_decimal($amount, 2),
            'reason' => sprintf(
                /* translators: %s: where it was refunded */
                __('Refunded %s', 'krepling-pay-for-woocommerce'),
                $where
            ),
            'refund_payment' => false, // Krepling already returned the money: WooCommerce must not refund again
            'restock_items' => false,
        ]);
        if (is_wp_error($refund)) {
            $order->add_order_note(sprintf(
                /* translators: 1: amount, 2: where it was refunded, 3: error */
                __('Krepling refunded %1$s %2$s, but WooCommerce couldn\'t record it: %3$s', 'krepling-pay-for-woocommerce'),
                $amountText,
                $where,
                $refund->get_error_message()
            ));
            $remember();
            return 'skipped';
        }

        $order->add_order_note(sprintf(
            /* translators: 1: amount, 2: where it was refunded */
            __('Krepling refunded %1$s %2$s. Recorded here so the order matches; WooCommerce moved no money.', 'krepling-pay-for-woocommerce'),
            $amountText,
            $where
        ));
        $remember();
        return 'recorded';
    }
}

if (!function_exists('krepling_portal_refund_sync_run')) {
    /** One check: ask for refunds since the last cursor and record them. Returns counts. */
    function krepling_portal_refund_sync_run()
    {
        $counts = ['recorded' => 0, 'skipped' => 0, 'not_found' => 0];
        if (!function_exists('krepling_services_json_request') || !function_exists('wc_create_refund')) {
            return $counts;
        }
        if (get_transient('krepling_portal_refund_sync_lock')) {
            return $counts;
        }
        set_transient('krepling_portal_refund_sync_lock', 1, 5 * MINUTE_IN_SECONDS);

        try {
            $since = (string) get_option(KREPLING_PORTAL_REFUND_CURSOR, '');
            if ($since === '') {
                // First run: only recent refunds, so old portal refunds aren't added to old orders.
                $since = gmdate('Y-m-d\TH:i:s\Z', time() - KREPLING_PORTAL_REFUND_FIRST_LOOKBACK);
            }
            for ($page = 0; $page < 5; $page++) {
                $response = krepling_services_json_request('POST', '/checkout/refund/feed', ['since' => $since, 'limit' => 100], true);
                if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
                    break; // try again on the next run; the cursor doesn't move
                }
                $body = json_decode((string) wp_remote_retrieve_body($response), true);
                $refunds = is_array($body['refunds'] ?? null) ? $body['refunds'] : [];
                foreach ($refunds as $item) {
                    if (is_array($item)) {
                        $counts[krepling_portal_refund_apply($item)]++;
                    }
                }
                $next = (string) ($body['next'] ?? '');
                if ($next !== '') {
                    update_option(KREPLING_PORTAL_REFUND_CURSOR, $next, false);
                }
                if (count($refunds) < 100 || $next === '' || $next === $since) {
                    break;
                }
                $since = $next;
            }
        } finally {
            delete_transient('krepling_portal_refund_sync_lock');
        }
        return $counts;
    }
}

if (function_exists('add_filter')) {
    add_filter('cron_schedules', function ($schedules) {
        $schedules['krepling_15min'] = ['interval' => 15 * MINUTE_IN_SECONDS, 'display' => 'Every 15 minutes (Krepling)'];
        return $schedules;
    });
    add_action(KREPLING_PORTAL_REFUND_SYNC_HOOK, 'krepling_portal_refund_sync_run');
    add_action('init', function () {
        if (!wp_next_scheduled(KREPLING_PORTAL_REFUND_SYNC_HOOK)) {
            wp_schedule_event(time() + MINUTE_IN_SECONDS, 'krepling_15min', KREPLING_PORTAL_REFUND_SYNC_HOOK);
        }
    });
}
