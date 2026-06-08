<?php
defined('ABSPATH') || exit;

function krepling_cookie_options($expires)
{
    $isSecureRequest = function_exists('krepling_request_is_secure')
        ? krepling_request_is_secure()
        : (function_exists('is_ssl') ? is_ssl() : false);

    return array(
        'expires' => $expires,
        'path' => defined('COOKIEPATH') && COOKIEPATH ? COOKIEPATH : '/',
        'domain' => defined('COOKIE_DOMAIN') && COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
        'secure' => $isSecureRequest,
        'httponly' => true,
        'samesite' => 'Lax',
    );
}

function krepling_set_cookie($name, $value, $expires)
{
    setcookie($name, $value, krepling_cookie_options($expires));
}

function krepling_clear_cookie($name)
{
    setcookie($name, '', krepling_cookie_options(time() - (86400 * 14)));
}

function krepling_clear_legacy_password_cookie()
{
    krepling_clear_cookie('kp_user_password');
}

function krepling_regenerate_session_after_login()
{
    $session = krepling_get_wc_session();

    if ($session && method_exists($session, 'set_customer_session_cookie')) {
        $session->set_customer_session_cookie(true);
    }
}

function krepling_destroy_current_session(array $preservePluginKeys = array())
{
    krepling_clear_legacy_password_cookie();
    krepling_clear_plugin_session_state($preservePluginKeys);
}

function krepling_store_user_detail_state($userDetail)
{
    $existingSessionUserId = function_exists('krepling_wc_session_get')
        ? absint(krepling_wc_session_get('id_user', 0))
        : 0;

    if (function_exists('krepling_normalize_authenticated_user_detail_payload')) {
        $normalizedUserDetail = krepling_normalize_authenticated_user_detail_payload($userDetail);
        if (is_array($normalizedUserDetail) && !empty($normalizedUserDetail)) {
            $normalizedUserDetailObject = json_decode(wp_json_encode($normalizedUserDetail));
            if ($normalizedUserDetailObject) {
                $userDetail = $normalizedUserDetailObject;
            }
        }
    }

    if (
        is_object($userDetail) &&
        $existingSessionUserId > 0
    ) {
        if (!isset($userDetail->userVM) || !is_object($userDetail->userVM)) {
            $userDetail->userVM = (object) array();
        }

        if (empty($userDetail->userVM->userId)) {
            $userDetail->userVM->userId = $existingSessionUserId;
        }
    }

    krepling_wc_session_set('userDetail', $userDetail);
    $storedUserId = (
        is_object($userDetail) &&
        isset($userDetail->userVM) &&
        is_object($userDetail->userVM) &&
        !empty($userDetail->userVM->userId)
    ) ? absint($userDetail->userVM->userId) : $existingSessionUserId;
    krepling_wc_session_set('id_user', $storedUserId);

    if (
        is_object($userDetail) &&
        isset($userDetail->userVM) &&
        is_object($userDetail->userVM)
    ) {
        if (isset($userDetail->userVM->isPhoneVerified)) {
            krepling_wc_session_set('isPhoneVerified', $userDetail->userVM->isPhoneVerified);
        }

        if (isset($userDetail->userVM->isEmailVerified)) {
            krepling_wc_session_set('isEmailVerified', $userDetail->userVM->isEmailVerified);
        }

        if (isset($userDetail->userVM->phoneSetDefault)) {
            krepling_wc_session_set('phoneSetDefault', $userDetail->userVM->phoneSetDefault);
        }

        if (isset($userDetail->userVM->emailSetDefault)) {
            krepling_wc_session_set('emailSetDefault', $userDetail->userVM->emailSetDefault);
        }
    }
}
