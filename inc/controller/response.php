<?php
defined('ABSPATH') || exit;

function krepling_fail_json($status, $message, $extra = array())
{
    $httpStatus = (int) $status;

    if ($httpStatus < 100 || $httpStatus > 599) {
        $httpStatus = 500;
    }

    wp_send_json(array_merge(array(
        'status' => (int) $status,
        'message' => $message,
    ), $extra), $httpStatus);
}

function krepling_json_response(array $payload)
{
    return $payload;
}

function krepling_service_status_message_response(array $upstream, $defaultMessage, array $extra = array())
{
    $status = krepling_service_extract_status($upstream, 500);
    $message = krepling_service_extract_message($upstream, '');

    if ($message === '') {
        $message = in_array($status, array(1, 200, 201, 202, 204), true)
            ? 'Request completed successfully.'
            : (string) $defaultMessage;
    }

    return krepling_json_response(array_merge(array(
        'status'  => $status,
        'message' => $message,
    ), $extra));
}
