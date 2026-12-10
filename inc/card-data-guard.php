<?php
defined('ABSPATH') || exit;

/*
 * Raw card data guard (KRPL-564, PCI DSS Req 3 / 4).
 *
 * Card numbers and security codes are entered only in the Krepling hosted-field
 * iframes, which tokenize inside the Krepling origin. The merchant's WordPress
 * therefore never needs to receive them, so every Krepling entry point rejects a
 * request that carries one. Values are never logged — only that a forbidden key
 * was present.
 */

/** Shopper-facing message for a refused request (translatable). */
function krepling_card_data_rejected_message()
{
    return __('Card details must be entered in the secure card fields.', 'krepling-pay-for-woocommerce');
}

/**
 * Normalised (lower-case, letters and digits only) request keys that carry a full
 * card number or a security code.
 */
function krepling_card_data_forbidden_keys()
{
    return array(
        'cardnumber',
        'cardnum',
        'cardno',
        'ccnumber',
        'creditcardnumber',
        'kreplingcustomercardnum',
        'kreplingcustomercardnumber',
        'kreplingcardnumber',
        'cvv',
        'cvv2',
        'cvc',
        'cvc2',
        'cardcvv',
        'cardcvc',
        'cardcvvnumber',
        'cvvnumber',
        'kreplingcustomercardcvv',
        'kreplingcardcvv',
        'securitycode',
        'cardsecuritycode',
        'txtcvvnumberid',
    );
}

function krepling_card_data_normalize_key($key)
{
    return strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $key));
}

/**
 * True when $data (array, JSON string or url-encoded string, any depth) has a
 * non-empty value under a forbidden key.
 */
function krepling_request_contains_card_data($data, $depth = 0)
{
    if ($depth > 8) {
        return false;
    }

    if (is_object($data)) {
        $data = (array) $data;
    }

    if (is_string($data)) {
        $trimmed = trim($data);
        if ($trimmed === '' || strlen($trimmed) > 200000) {
            return false;
        }
        if ($trimmed[0] === '{' || $trimmed[0] === '[') {
            $decoded = json_decode($trimmed, true);
            return is_array($decoded) ? krepling_request_contains_card_data($decoded, $depth + 1) : false;
        }
        if (strpos($trimmed, '=') !== false && strpos($trimmed, ' ') === false) {
            $parsed = array();
            parse_str($trimmed, $parsed);
            return is_array($parsed) && !empty($parsed)
                ? krepling_request_contains_card_data($parsed, $depth + 1)
                : false;
        }
        return false;
    }

    if (!is_array($data)) {
        return false;
    }

    $forbidden = krepling_card_data_forbidden_keys();

    foreach ($data as $key => $value) {
        if (!is_int($key) && in_array(krepling_card_data_normalize_key($key), $forbidden, true)) {
            if (is_array($value) ? !empty($value) : trim((string) $value) !== '') {
                return true;
            }
        }

        if (is_array($value) || is_object($value)) {
            if (krepling_request_contains_card_data($value, $depth + 1)) {
                return true;
            }
        } elseif (is_string($value) && ($key === 'post_data' || $key === 'payload' || $key === 'data')) {
            // WooCommerce sends the checkout form url-encoded in post_data; some actions send JSON.
            if (krepling_request_contains_card_data($value, $depth + 1)) {
                return true;
            }
        }
    }

    return false;
}

/**
 * True when the current HTTP request ($_GET, $_POST, JSON body) carries card data.
 */
function krepling_current_request_contains_card_data()
{
    // phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended -- Read-only inspection to reject card data; nothing is processed.
    $sources = array(
        isset($_POST) && is_array($_POST) ? wp_unslash($_POST) : array(),
        isset($_GET) && is_array($_GET) ? wp_unslash($_GET) : array(),
    );
    // phpcs:enable WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended

    $contentType = isset($_SERVER['CONTENT_TYPE']) && !is_array($_SERVER['CONTENT_TYPE'])
        ? strtolower((string) $_SERVER['CONTENT_TYPE'])
        : '';
    if (strpos($contentType, 'json') !== false) {
        $raw = file_get_contents('php://input');
        if (is_string($raw) && $raw !== '') {
            $sources[] = $raw;
        }
    }

    foreach ($sources as $source) {
        if (krepling_request_contains_card_data($source)) {
            return true;
        }
    }

    return false;
}

function krepling_card_data_rejected_response()
{
    return array(
        'status'     => 400,
        'error_code' => 'RAW_CARD_NOT_ACCEPTED',
        'message'    => krepling_card_data_rejected_message(),
    );
}

function krepling_card_data_log_rejection($entryPoint)
{
    if (function_exists('krepling_checkout_debug_log')) {
        // Only the entry point is logged, never the request or any value.
        krepling_checkout_debug_log('raw_card.rejected', array('entry_point' => sanitize_key((string) $entryPoint)));
    }
}

/**
 * Stop an AJAX request that carries card data (400 JSON). Used by the
 * krepling_dispatch bridge before any action runs.
 */
function krepling_reject_card_data_in_ajax_request($entryPoint = 'ajax')
{
    if (!krepling_current_request_contains_card_data()) {
        return;
    }

    krepling_card_data_log_rejection($entryPoint);
    wp_send_json(krepling_card_data_rejected_response(), 400);
}
