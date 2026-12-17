<?php
/**
 * Checkout Studio receipts: tell Krepling which publication this store applied (or refused).
 *
 * When the checkout renders a publication (APPLIED) or refuses one (REJECTED + detail: invalid_document,
 * digest_mismatch, block_checkout), the store queues ONE background single event that POSTs
 * {number, digest, status, detail?, checkoutMode} to {services base}/checkout/studio/receipt with the
 * services token. The page never waits for it. The same receipt is never sent twice: the last one is kept in the
 * Studio option (`receipt`: number, digest, status, detail, sent, failed_at); a failed send is queued again by a
 * later render, at most every 10 minutes.
 */

defined('ABSPATH') || exit;

if (!defined('KREPLING_CHECKOUT_STUDIO_RECEIPT_RETRY')) {
    define('KREPLING_CHECKOUT_STUDIO_RECEIPT_RETRY', 600);
}

if (!function_exists('krepling_checkout_studio_note_receipt')) {
	/**
	 * Queue one report for the publication rendered on this request.
	 *
	 * @param string   $status      APPLIED or REJECTED.
	 * @param array    $publication Publication number and SHA-256 digest.
	 * @param string   $detail      Rejection reason, if any.
	 * @param int|null $now         Scheduling time in Unix seconds. Defaults to the current time.
	 */
    function krepling_checkout_studio_note_receipt(string $status, array $publication, string $detail = '', ?int $now = null): bool
    {
        $state = krepling_checkout_studio_state();
        // The stored envelope already guarantees a positive number and a SHA-256 digest.
        if (null === $state['number'] || $state['number'] !== $publication['number'] || $state['digest'] !== $publication['digest']) {
            return false;
        }
        if (!krepling_checkout_studio_can_report($status)) {
            return false;
        }
        $now   ??= time();
        $receipt = [
            'owner'  => $state['owner'],
            'number' => $state['number'],
            'digest' => $state['digest'],
            'status' => $status === 'APPLIED' ? 'APPLIED' : 'REJECTED',
            'detail' => 'APPLIED' === $status ? '' : $detail,
        ];
        if (!krepling_checkout_studio_receipt_due($state['receipt'], $receipt, $now)) {
            return false;
        }

        $scheduled = wp_schedule_single_event($now, 'krepling_checkout_studio_send_receipt', [$receipt]);
        krepling_checkout_studio_save_state(['receipt' => $receipt + ['sent' => false, 'failed_at' => $scheduled ? 0 : $now]]);

        return $scheduled;
    }
}

if ( ! function_exists( 'krepling_checkout_studio_receipt_due' ) ) {
	/**
	 * Avoid repeating successful receipts or retrying a failure too soon.
	 *
	 * @param array $last    Previous receipt state.
	 * @param array $receipt Current receipt.
	 * @param int   $now     Current Unix timestamp.
	 */
	function krepling_checkout_studio_receipt_due( array $last, array $receipt, int $now ): bool {
		if ( ! krepling_checkout_studio_same_receipt( $last, $receipt ) ) {
			return true;
		}
		$failed_at = (int) ( $last['failed_at'] ?? 0 );
		return empty( $last['sent'] ) && $failed_at > 0 && $now - $failed_at >= KREPLING_CHECKOUT_STUDIO_RECEIPT_RETRY;
	}
}

if ( ! function_exists( 'krepling_checkout_studio_can_report' ) ) {
	/**
	 * Avoid reporting a preview as live while the store shows a coming-soon page.
	 *
	 * @param string $status Proposed receipt status.
	 */
	function krepling_checkout_studio_can_report( string $status ): bool {
		return 'APPLIED' !== $status || 'yes' !== get_option( 'woocommerce_coming_soon' );
	}
}

if (!function_exists('krepling_checkout_studio_same_receipt')) {
    /** Whether two receipts report the same thing (number, digest, status, detail). */
    function krepling_checkout_studio_same_receipt(array $a, array $b): bool
    {
        foreach (['owner', 'number', 'digest', 'status', 'detail'] as $key) {
            if (!isset($a[$key]) || ($b[$key] ?? null) !== $a[$key]) {
                return false;
            }
        }

        return true;
    }
}

if (!function_exists('krepling_checkout_studio_receipt_payload')) {
    /** The POST body for a receipt. */
    function krepling_checkout_studio_receipt_payload(array $receipt): array
    {
        $payload = [
            'number' => (int) $receipt['number'],
            'digest' => (string) $receipt['digest'],
            'status' => (string) $receipt['status'],
        ];
        // The plugin version travels in the services token (KMS sets it), so it is not repeated here.
        $mode = function_exists('krepling_get_checkout_display_mode') ? (string) krepling_get_checkout_display_mode() : '';
        if ($mode !== '') {
            $payload['checkoutMode'] = $mode;
        }
        if (($receipt['detail'] ?? '') !== '') {
            $payload['detail'] = (string) $receipt['detail'];
        }

        return $payload;
    }
}

if (!function_exists('krepling_checkout_studio_send_receipt')) {
    /**
     * The background event: POST the receipt, then mark it sent (or failed, so a later render retries it). A
     * receipt that is no longer the latest (a newer publication was applied meanwhile) is dropped.
     */
    function krepling_checkout_studio_send_receipt(mixed $receipt): bool
    {
        if (!is_array($receipt) || !function_exists('krepling_services_json_request')) {
            return false;
        }
        $last = krepling_checkout_studio_state()['receipt'];
        if (!empty($last['sent']) || !empty($last['failed_at']) || !krepling_checkout_studio_same_receipt($last, $receipt)) {
            return false;
        }
        if (!krepling_checkout_studio_can_report($receipt['status'])) {
            krepling_checkout_studio_save_state(['receipt' => []]);
            return false;
        }

        $sent    = krepling_checkout_studio_post_receipt($receipt);
        $current = krepling_checkout_studio_reload_state()['receipt'];
        if (empty($current['sent']) && krepling_checkout_studio_same_receipt($current, $receipt)) {
            $current['sent']      = $sent;
            $current['failed_at'] = $sent ? 0 : time();
            krepling_checkout_studio_save_state(['receipt' => $current]);
        }
        return $sent;
    }
}

if ( ! function_exists( 'krepling_checkout_studio_post_receipt' ) ) {
	/**
	 * Require acknowledgement of the receipt by the publication service.
	 *
	 * @param array $receipt Current receipt.
	 */
	function krepling_checkout_studio_post_receipt( array $receipt ): bool {
		$response = krepling_services_json_request(
			'POST',
			'/checkout/studio/receipt',
			krepling_checkout_studio_receipt_payload( $receipt ),
			true,
			array(
				'timeout'  => 10,
				'site_url' => home_url( '/' ),
			)
		);
		$status   = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		return 200 === $status && json_decode( wp_remote_retrieve_body( $response ), true ) === array( 'recorded' => true );
	}
}
