<?php
/**
 * WooCommerce → Krepling: subscription status (KRPL-809).
 *
 * WooCommerce owns a subscription's status. When a subscription paid with Krepling is put on
 * hold, cancelled, expired or reactivated (by the shopper, the merchant or WooCommerce itself),
 * the merchant portal should show it. The change is sent to krepling-services
 * POST /checkout/subscription/status, from WP-Cron, never inside the request that changed it,
 * so a slow or unreachable Krepling can't hold up the store. Failed sends are retried twice.
 * Moves no money.
 */

defined('ABSPATH') || exit;

if (!defined('KREPLING_SUBSCRIPTION_STATUS_SYNC_HOOK')) {
    define('KREPLING_SUBSCRIPTION_STATUS_SYNC_HOOK', 'krepling_subscription_status_sync');
}

if (!function_exists('krepling_status_sync_statuses')) {
    /** WooCommerce subscription statuses Krepling understands (others, e.g. "switched", aren't sent). */
    function krepling_status_sync_statuses()
    {
        return ['active', 'on-hold', 'pending', 'pending-cancel', 'cancelled', 'expired'];
    }
}

if (!function_exists('krepling_status_sync_is_krepling_subscription')) {
    function krepling_status_sync_is_krepling_subscription($subscription)
    {
        return is_object($subscription)
            && method_exists($subscription, 'get_payment_method')
            && $subscription->get_payment_method() === 'krepling';
    }
}

if (!function_exists('krepling_status_sync_queue')) {
    /** Hooked to woocommerce_subscription_status_updated: queue the change for WP-Cron. */
    function krepling_status_sync_queue($subscription, $newStatus, $oldStatus = '')
    {
        try {
            $status = sanitize_key((string) $newStatus);
            if (!krepling_status_sync_is_krepling_subscription($subscription)
                || !in_array($status, krepling_status_sync_statuses(), true)) {
                return false;
            }
            $changedAt = gmdate('Y-m-d\TH:i:s\Z');
            wp_schedule_single_event(
                time(),
                KREPLING_SUBSCRIPTION_STATUS_SYNC_HOOK,
                [absint($subscription->get_id()), $status, $changedAt, 1]
            );
            return true;
        } catch (\Throwable $e) {
            return false; // never break WooCommerce's own status change
        }
    }
}

if (!function_exists('krepling_status_sync_send')) {
    /**
     * Send one status change. Returns true when Krepling accepted it. A network error, 429 or 5xx
     * is retried (5 then 10 minutes later); a 4xx is not (the request itself is wrong).
     */
    function krepling_status_sync_send($subscriptionId, $status, $changedAt, $attempt = 1)
    {
        if (!function_exists('krepling_services_json_request')) {
            return false;
        }
        $subscription = function_exists('wcs_get_subscription') ? wcs_get_subscription(absint($subscriptionId)) : null;
        if (!krepling_status_sync_is_krepling_subscription($subscription)) {
            return false;
        }

        $response = krepling_services_json_request('POST', '/checkout/subscription/status', [
            'subscriptionId' => (string) absint($subscriptionId),
            'status' => sanitize_key((string) $status),
            'changedAt' => (string) $changedAt,
        ], true);
        $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);

        if ($code === 200) {
            return true;
        }
        $attempt = absint($attempt);
        if (($code === 0 || $code === 429 || $code >= 500) && $attempt < 3) {
            wp_schedule_single_event(
                time() + 300 * $attempt,
                KREPLING_SUBSCRIPTION_STATUS_SYNC_HOOK,
                [absint($subscriptionId), (string) $status, (string) $changedAt, $attempt + 1]
            );
        }
        return false;
    }
}

if (function_exists('add_action')) {
    add_action('woocommerce_subscription_status_updated', 'krepling_status_sync_queue', 20, 3);
    add_action(KREPLING_SUBSCRIPTION_STATUS_SYNC_HOOK, 'krepling_status_sync_send', 10, 4);
}
