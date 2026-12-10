<?php
/**
 * Transport errors (KRPL-808).
 *
 * When Krepling's servers can't be reached or don't answer in time, WordPress returns a WP_Error whose message is the
 * raw transport text ("cURL error 28: Operation timed out after 25002 milliseconds…"). Those messages reached the
 * shopper at checkout. Every outbound Krepling request now passes its result through
 * krepling_normalize_transport_error(): the technical detail is logged, and callers get a WP_Error with a friendly,
 * translatable message they can show as is. The original code and message stay in the error data
 * (transport_code / transport_message) for logs and support.
 */

defined('ABSPATH') || exit;

if (!function_exists('krepling_payment_unavailable_message')) {
    function krepling_payment_unavailable_message()
    {
        return __(
            "Your payment couldn't be completed. Please try again or use another payment method.",
            'krepling-pay-for-woocommerce'
        );
    }
}

if (!function_exists('krepling_is_transport_error')) {
    /**
     * True for a WP_Error that means "no answer from the server" (timeout, DNS, refused, TLS), not a server reply.
     */
    function krepling_is_transport_error($error)
    {
        if (!is_wp_error($error)) {
            return false;
        }
        if (in_array($error->get_error_code(), array('http_request_failed', 'http_request_not_executed'), true)) {
            return true;
        }
        $message = (string) $error->get_error_message();
        return (bool) preg_match(
            '/cURL error \d+|timed out|Could not resolve host|Connection refused|Failed to connect|SSL connect error|Empty reply from server/i',
            $message
        );
    }
}

if (!function_exists('krepling_normalize_transport_error')) {
    /**
     * Pass a wp_remote_* result through. A transport WP_Error is logged and replaced by a shopper-safe WP_Error;
     * everything else (responses, other WP_Errors) is returned unchanged.
     *
     * @param array|WP_Error $response wp_remote_* result.
     * @param string         $context  Short label for the log (e.g. "services POST /checkout/subscription/initial-payment").
     * @return array|WP_Error
     */
    function krepling_normalize_transport_error($response, $context = '')
    {
        if (!krepling_is_transport_error($response)) {
            return $response;
        }

        $code = (string) $response->get_error_code();
        $message = (string) $response->get_error_message();
        $data = $response->get_error_data();
        $data = is_array($data) ? $data : array();

        $line = sprintf('[krepling] transport error%s: %s %s', $context !== '' ? ' (' . $context . ')' : '', $code, $message);
        if (function_exists('krepling_log_debug_message')) {
            krepling_log_debug_message($line);
        }
        if (function_exists('error_log')) {
            error_log($line); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }

        return new WP_Error(
            'krepling_transport_error',
            krepling_payment_unavailable_message(),
            array_merge(
                $data,
                array(
                    'status' => 504,
                    'http_status' => 504,
                    'transport_code' => $code,
                    'transport_message' => $message,
                    'context' => $context,
                )
            )
        );
    }
}
