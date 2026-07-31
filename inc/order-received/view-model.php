<?php
/**
 * Builds the data shown on the Krepling Pay order confirmation page from a
 * WC_Order. Read-only — formats existing order data with standard WooCommerce
 * accessors; writes nothing.
 */

defined('ABSPATH') || exit;

if (!function_exists('krepling_order_received_payment_label')) {
    /**
     * Human label for how the order was paid: "Apple Pay" / "Google Pay" / "Card".
     */
    function krepling_order_received_payment_label(WC_Order $order)
    {
        $title = strtolower((string) $order->get_payment_method_title());
        $source = strtolower((string) $order->get_meta('_krepling_recurring_payment_source'));

        if (strpos($title, 'apple') !== false || $source === 'apple_pay') {
            return __('Apple Pay', 'krepling-pay-for-woocommerce');
        }

        if (strpos($title, 'google') !== false || $source === 'google_pay') {
            return __('Google Pay', 'krepling-pay-for-woocommerce');
        }

        return __('Card', 'krepling-pay-for-woocommerce');
    }
}

if (!function_exists('krepling_order_received_view_model')) {
    /**
     * @return array Structured, escaped-ready data for the confirmation template.
     */
    function krepling_order_received_view_model(WC_Order $order)
    {
        // Line items: "Product name × qty" + formatted line total.
        $items = [];
        foreach ($order->get_items('line_item') as $item) {
            if (!($item instanceof WC_Order_Item_Product)) {
                continue;
            }

            $items[] = [
                'name'  => $item->get_name(),
                'qty'   => (int) $item->get_quantity(),
                'total' => wp_strip_all_tags(
                    wc_price(
                        $order->get_line_total($item, true),
                        ['currency' => $order->get_currency()]
                    )
                ),
            ];
        }

        // Money breakdown rows (Subtotal / Shipping / Tax …) exactly as WooCommerce
        // formats them — minus the payment-method and grand-total rows, which we
        // present separately.
        $totalRows = [];
        $rawTotals = $order->get_order_item_totals();
        if (is_array($rawTotals)) {
            foreach ($rawTotals as $key => $row) {
                if (in_array($key, ['payment_method', 'order_total'], true)) {
                    continue;
                }
                if (!is_array($row) || !isset($row['label'], $row['value'])) {
                    continue;
                }

                $totalRows[] = [
                    'label' => wp_strip_all_tags((string) $row['label']),
                    'value' => wp_strip_all_tags((string) $row['value']),
                ];
            }
        }

        // Delivery address: prefer shipping, fall back to billing; null if neither.
        $deliverTo = $order->get_formatted_shipping_address();
        if (!$deliverTo) {
            $deliverTo = $order->get_formatted_billing_address();
        }

        $accountCreated = $order->get_meta('_krepling_account_created') === 'yes';
        $accountEmail = $accountCreated
            ? (string) $order->get_meta('_krepling_account_email')
            : '';
        if ($accountCreated && $accountEmail === '') {
            $accountEmail = (string) $order->get_billing_email();
        }

        $shopUrl = function_exists('wc_get_page_permalink')
            ? wc_get_page_permalink('shop')
            : home_url('/');
        if (!$shopUrl) {
            $shopUrl = home_url('/');
        }

        // Order state → drives the hero copy / icon and the available actions.
        if ($order->is_paid()) {
            $state = 'success';
        } elseif ($order->has_status('failed')) {
            $state = 'failed';
        } else {
            // pending / on-hold
            $state = 'pending';
        }

        // For a failed order, offer a retry into the WooCommerce order-pay page.
        $retryUrl = $state === 'failed' ? $order->get_checkout_payment_url() : '';

        return [
            'state'           => $state,
            'retry_url'       => $retryUrl,
            'order_number'    => $order->get_order_number(),
            'date'            => $order->get_date_created()
                ? wc_format_datetime($order->get_date_created())
                : '',
            'email'           => (string) $order->get_billing_email(),
            'paid_with'       => krepling_order_received_payment_label($order),
            'deliver_to'      => $deliverTo ?: '',
            'items'           => $items,
            'total_rows'      => $totalRows,
            'order_total'     => wp_strip_all_tags($order->get_formatted_order_total()),
            'account_created' => $accountCreated,
            'account_email'   => $accountEmail,
            'track_url'       => function_exists('krepling_get_order_tracking_url')
                ? krepling_get_order_tracking_url()
                : 'https://www.krepling.com/',
            'shop_url'        => $shopUrl,
            'merchant_name'   => get_bloginfo('name'),
        ];
    }
}
