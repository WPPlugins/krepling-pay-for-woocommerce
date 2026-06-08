<?php
defined('ABSPATH') || exit;

function krepling_verify_nonce_or_fail()
{
    $nonce = krepling_request_string('_wpnonce', 'POST');

    if ($nonce === '') {
        $nonce = krepling_request_string('_wpnonce', 'GET');
    }

    if (!$nonce || !wp_verify_nonce($nonce, 'krepling_action_nonce')) {
        krepling_fail_json(403, 'Security check failed. Please refresh the page and try again.');
    }
}
