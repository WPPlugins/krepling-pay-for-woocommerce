<?php
defined('ABSPATH') || exit;

function krepling_dispatch_misc_action($requestAction)
{
    $actionResponse = null;
    $resolveRequestedAccountIdentifier = static function ($auth = []) {
        $requestedUserId = absint(krepling_request_string('user_id'));

        if (
            $requestedUserId <= 0 &&
            !empty($auth['user_detail']) &&
            function_exists('krepling_new_legacy_checkout_extract_user_id_from_payload')
        ) {
            $requestedUserId = absint(krepling_new_legacy_checkout_extract_user_id_from_payload($auth['user_detail']));
        }

        if ($requestedUserId <= 0) {
            $requestedUserId = absint($auth['user_id'] ?? 0);
        }

        if ($requestedUserId <= 0) {
            $requestedUserId = absint($auth['customer_id'] ?? 0);
        }

        return $requestedUserId > 0 ? (string) $requestedUserId : '';
    };

    switch ($requestAction) {

    case 'deleteUserAccount':
        $auth = krepling_require_checkout_authentication([
            'allow_missing_user_id' => true,
            'context' => 'deleteUserAccount',
        ]);
        $accountIdentifier = $resolveRequestedAccountIdentifier($auth);

        if ($accountIdentifier === '') {
            krepling_validation_error('Unable to determine the current account.', [], 400);
        }

        $upstream = krepling_service_private_upstream(
            '/account/delete',
            array(
                'Id' => (int) $accountIdentifier,
            )
        );

        if (krepling_service_extract_status($upstream, 500) === 1) {
            krepling_destroy_current_session();
        }

        $actionResponse = krepling_service_status_message_response(
            $upstream,
            'Unable to delete account.'
        );
        break;

    case 'getReviewDevices':
        $auth = krepling_require_checkout_authentication([
            'allow_missing_user_id' => true,
            'context' => 'getReviewDevices',
        ]);
        $accountIdentifier = $resolveRequestedAccountIdentifier($auth);

        if ($accountIdentifier === '') {
            krepling_validation_error('Unable to determine the current account.', [], 400);
        }

        $upstream = krepling_service_private_upstream(
            '/account/review-devices',
            array(
                'Id' => (int) $accountIdentifier,
            )
        );

        if (!empty($upstream['logoutDevices'])) {
            $reviewDevices = json_decode(wp_json_encode($upstream['logoutDevices']));
            krepling_wc_session_set('reviewDeviceData', $reviewDevices);

            $actionResponse = krepling_json_response(array(
                'logoutDevices' => $reviewDevices,
            ));
        } else {
            $actionResponse = krepling_json_response(array(
                'status'  => isset($upstream['status']) ? (int) $upstream['status'] : 500,
                'message' => !empty($upstream['message'])
                    ? $upstream['message']
                    : 'Unable to load review devices.',
            ));
        }
        break;

    // Logout unrecognized devices

        default:
            return null;
    }

    return $actionResponse;
}
