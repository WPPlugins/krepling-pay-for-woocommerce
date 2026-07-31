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

    case 'getSubscriptionPlans':
        krepling_log_subscription_debug('getSubscriptionPlans request start', array(
            'request_uri' => isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '',
        ));
        $response = krepling_services_json_request('POST', '/subscriptions/plans/active', array(), true);

        if (is_wp_error($response)) {
            krepling_log_subscription_debug('getSubscriptionPlans wp_error', array(
                'message' => $response->get_error_message(),
                'data'    => $response->get_error_data(),
            ), true);
            $actionResponse = krepling_json_response(array(
                'status'  => 502,
                'message' => $response->get_error_message(),
                'plans'   => array(),
            ));
            break;
        }

        $statusCode = wp_remote_retrieve_response_code($response);
        $responseBody = wp_remote_retrieve_body($response);
        $decodedBody = json_decode($responseBody, true);

        if ($statusCode < 200 || $statusCode >= 300 || !is_array($decodedBody)) {
            krepling_log_subscription_debug('getSubscriptionPlans invalid upstream response', array(
                'status_code' => $statusCode,
                'body'        => $decodedBody ?: $responseBody,
            ), true);
            $actionResponse = krepling_json_response(array(
                'status'  => $statusCode ?: 502,
                'message' => 'Unable to load subscription plans.',
                'plans'   => array(),
            ));
            break;
        }

        if (isset($decodedBody['status']) && (int) $decodedBody['status'] !== 1) {
            krepling_log_subscription_debug('getSubscriptionPlans service_status_failed', array(
                'status_code' => $statusCode,
                'body'        => $decodedBody,
            ), true);
            $actionResponse = krepling_json_response(array(
                'status'  => isset($decodedBody['status']) ? (int) $decodedBody['status'] : ($statusCode ?: 502),
                'message' => !empty($decodedBody['message']) ? (string) $decodedBody['message'] : 'Unable to load subscription plans.',
                'plans'   => array(),
            ));
            break;
        }

        $plans = krepling_extract_gateway_plan_items($decodedBody);
        $bestPlan = krepling_select_best_subscription_plan($plans);

        if (empty($plans)) {
            krepling_log_subscription_debug('getSubscriptionPlans empty plan list', array(
                'status_code' => $statusCode,
                'body'        => $decodedBody,
            ), true);
        } else {
            krepling_log_subscription_debug('getSubscriptionPlans success', array(
                'status_code'  => $statusCode,
                'plan_count'   => count($plans),
                'best_plan_id' => isset($bestPlan['id']) ? $bestPlan['id'] : '',
            ));
        }

        $actionResponse = krepling_json_response(array(
            'status'    => 1,
            'message'   => 'Subscription plans loaded.',
            'plans'     => $plans,
            'best_plan' => $bestPlan,
        ));
        break;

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
