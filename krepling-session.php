<?php

defined('ABSPATH') || exit;

if (!function_exists('krepling_get_wc_session')) {
    function krepling_get_wc_session()
    {
        if (!function_exists('WC')) {
            return null;
        }

        $woocommerce = WC();
        if (!$woocommerce) {
            return null;
        }

        if ((!isset($woocommerce->session) || !is_object($woocommerce->session)) && method_exists($woocommerce, 'initialize_session')) {
            $woocommerce->initialize_session();
            $woocommerce = WC();
        }

        if ((!isset($woocommerce->session) || !is_object($woocommerce->session)) && function_exists('wc_load_cart')) {
            wc_load_cart();
            $woocommerce = WC();
        }

        if (!isset($woocommerce->session) || !is_object($woocommerce->session)) {
            return null;
        }

        return $woocommerce->session;
    }
}

if (!function_exists('krepling_plugin_session_keys')) {
    function krepling_plugin_session_keys()
    {
        return [
            'otp_token_info',
            'token_info',
            'shopper_token',
            'current_browserName',
            'current_deviceLocation',
            'login_data',
            'userDetail',
            'id_user',
            'isPhoneVerified',
            'isEmailVerified',
            'phoneSetDefault',
            'emailSetDefault',
            'defaultCurrencySymbol',
            'defaultCurrencyAndSymbol',
            'defaultCurrencyName',
            'baseCurrencySymbol',
            'baseCurrencyAndSymbol',
            'baseCurrencyName',
            'cart_amount',
            'listCurrency',
            'product_details',
            'deleted_payment_method_ids',
            'reviewDeviceData',
            'krepling_pending_order_id',
            'krepling_pending_smart_identifier',
            'krepling_verified_smart_identifier',
            'krepling_post_payment_ephemeral_auth',
        ];
    }
}

if (!function_exists('krepling_wc_session_get')) {
    function krepling_wc_session_get($key, $default = null)
    {
        $session = krepling_get_wc_session();
        if (!$session) {
            return $default;
        }

        $value = $session->get($key, null);

        return $value === null ? $default : $value;
    }
}

if (!function_exists('krepling_wc_session_has')) {
    function krepling_wc_session_has($key)
    {
        return krepling_wc_session_get($key, null) !== null;
    }
}

if (!function_exists('krepling_wc_session_set')) {
    function krepling_wc_session_set($key, $value)
    {
        $session = krepling_get_wc_session();
        if (!$session) {
            return;
        }

        $session->set($key, $value);
    }
}

if (!function_exists('krepling_wc_session_commit')) {
    function krepling_wc_session_commit()
    {
        $session = krepling_get_wc_session();
        if (!$session) {
            return;
        }

        if (method_exists($session, 'set_customer_session_cookie')) {
            $session->set_customer_session_cookie(true);
        }

        if (method_exists($session, 'save_data')) {
            $session->save_data();
        }
    }
}

if (!function_exists('krepling_wc_session_forget')) {
    function krepling_wc_session_forget($key)
    {
        $session = krepling_get_wc_session();
        if (!$session) {
            return;
        }

        if (method_exists($session, '__unset')) {
            $session->__unset($key);
            return;
        }

        $session->set($key, null);
    }
}

if (!function_exists('krepling_clear_plugin_session_state')) {
    function krepling_clear_plugin_session_state(array $preserveKeys = [])
    {
        $preserveMap = array_fill_keys(array_map('strval', $preserveKeys), true);

        foreach (krepling_plugin_session_keys() as $key) {
            if (isset($preserveMap[(string) $key])) {
                continue;
            }
            krepling_wc_session_forget($key);
        }
    }
}

if (!function_exists('krepling_wc_session_login_data')) {
    function krepling_wc_session_login_data()
    {
        $loginData = krepling_wc_session_get('login_data', []);

        return is_array($loginData) ? $loginData : [];
    }
}

if (!function_exists('krepling_wc_session_login_email')) {
    function krepling_wc_session_login_email()
    {
        $loginData = krepling_wc_session_login_data();

        return isset($loginData['email']) ? sanitize_email((string) $loginData['email']) : '';
    }
}

if (!function_exists('krepling_wc_session_user_detail')) {
    function krepling_wc_session_user_detail()
    {
        return krepling_wc_session_get('userDetail');
    }
}

if (!function_exists('krepling_wc_session_user_id')) {
    function krepling_wc_session_user_id()
    {
        $userDetail = krepling_wc_session_user_detail();

        if (
            is_object($userDetail) &&
            isset($userDetail->userVM) &&
            is_object($userDetail->userVM) &&
            isset($userDetail->userVM->userId)
        ) {
            return absint($userDetail->userVM->userId);
        }

        return absint(krepling_wc_session_get('id_user', 0));
    }
}

if (!function_exists('krepling_wc_session_cart_amount')) {
    function krepling_wc_session_cart_amount()
    {
        $cartAmount = krepling_wc_session_get('cart_amount', []);

        return is_array($cartAmount) ? $cartAmount : [];
    }
}

if (!function_exists('krepling_wc_session_list_currency')) {
    function krepling_wc_session_list_currency()
    {
        $listCurrency = krepling_wc_session_get('listCurrency', []);

        return is_array($listCurrency) ? $listCurrency : [];
    }
}

if (!function_exists('krepling_wc_session_deleted_payment_method_ids')) {
    function krepling_wc_session_deleted_payment_method_ids()
    {
        $deletedIds = krepling_wc_session_get('deleted_payment_method_ids', []);

        if (!is_array($deletedIds)) {
            return [];
        }

        return array_values(array_filter(array_map(static function ($value) {
            return sanitize_text_field((string) $value);
        }, $deletedIds)));
    }
}

if (!function_exists('krepling_wc_session_mark_deleted_payment_method_id')) {
    function krepling_wc_session_mark_deleted_payment_method_id($cardId)
    {
        $cardId = sanitize_text_field((string) $cardId);

        if ($cardId === '') {
            return;
        }

        $deletedIds = krepling_wc_session_deleted_payment_method_ids();
        $deletedIds[] = $cardId;
        $deletedIds = array_values(array_unique(array_filter($deletedIds)));
        krepling_wc_session_set('deleted_payment_method_ids', $deletedIds);
    }
}

if (!function_exists('krepling_wc_session_unmark_deleted_payment_method_id')) {
    function krepling_wc_session_unmark_deleted_payment_method_id($cardId)
    {
        $cardId = sanitize_text_field((string) $cardId);

        if ($cardId === '') {
            return;
        }

        $deletedIds = array_values(array_filter(
            krepling_wc_session_deleted_payment_method_ids(),
            static function ($deletedId) use ($cardId) {
                return $deletedId !== $cardId;
            }
        ));

        if (empty($deletedIds)) {
            krepling_wc_session_forget('deleted_payment_method_ids');
            return;
        }

        krepling_wc_session_set('deleted_payment_method_ids', $deletedIds);
    }
}

if (!function_exists('krepling_wc_session_base_currency_name')) {
    function krepling_wc_session_base_currency_name()
    {
        $currencyName = sanitize_text_field((string) krepling_wc_session_get('baseCurrencyName', ''));

        return $currencyName !== '' ? strtoupper($currencyName) : '';
    }
}

if (!function_exists('krepling_wc_session_set_base_currency_context')) {
    function krepling_wc_session_set_base_currency_context($currencyName, $currencySymbol = '')
    {
        $currencyName = strtoupper(sanitize_text_field((string) $currencyName));
        if ($currencyName === '') {
            return;
        }

        $currencySymbol = sanitize_text_field((string) $currencySymbol);
        if ($currencySymbol === '' && function_exists('get_woocommerce_currency_symbol')) {
            $currencySymbol = sanitize_text_field((string) get_woocommerce_currency_symbol($currencyName));
        }

        krepling_wc_session_set('baseCurrencyName', $currencyName);

        if ($currencySymbol !== '') {
            krepling_wc_session_set('baseCurrencySymbol', $currencySymbol);
            krepling_wc_session_set('baseCurrencyAndSymbol', $currencyName . '(' . $currencySymbol . ')');
        }
    }
}

if (!function_exists('krepling_wc_session_sync_currency_context')) {
    function krepling_wc_session_sync_currency_context($currencyName, $currencySymbol = '')
    {
        $currencyName = strtoupper(sanitize_text_field((string) $currencyName));
        if ($currencyName === '') {
            return false;
        }

        $currencySymbol = sanitize_text_field((string) $currencySymbol);
        if ($currencySymbol === '' && function_exists('get_woocommerce_currency_symbol')) {
            $currencySymbol = sanitize_text_field((string) get_woocommerce_currency_symbol($currencyName));
        }

        $storedBaseCurrency = function_exists('krepling_wc_session_base_currency_name')
            ? krepling_wc_session_base_currency_name()
            : strtoupper(sanitize_text_field((string) krepling_wc_session_get('baseCurrencyName', '')));
        $needsReset = $storedBaseCurrency !== '' && $storedBaseCurrency !== $currencyName;
        $expectedCurrencyLabel = $currencyName . '(' . $currencySymbol . ')';
        $storedDefaultCurrency = strtoupper(sanitize_text_field((string) krepling_wc_session_get('defaultCurrencyName', '')));
        $storedDefaultSymbol = sanitize_text_field((string) krepling_wc_session_get('defaultCurrencySymbol', ''));
        $storedDefaultLabel = sanitize_text_field((string) krepling_wc_session_get('defaultCurrencyAndSymbol', ''));
        $needsDisplayReset = $storedDefaultCurrency !== $currencyName ||
            $storedDefaultSymbol !== $currencySymbol ||
            $storedDefaultLabel !== $expectedCurrencyLabel;

        krepling_wc_session_set_base_currency_context($currencyName, $currencySymbol);

        if ($needsReset || $needsDisplayReset) {
            krepling_wc_session_set('defaultCurrencySymbol', $currencySymbol);
            krepling_wc_session_set('defaultCurrencyAndSymbol', $expectedCurrencyLabel);
            krepling_wc_session_set('defaultCurrencyName', $currencyName);
            krepling_wc_session_forget('cart_amount');
            krepling_wc_session_forget('product_details');

            if (function_exists('krepling_local_currency_catalog')) {
                krepling_wc_session_set('listCurrency', krepling_local_currency_catalog($currencyName));
            }

            return true;
        }

        if (krepling_wc_session_get('cart_amount') !== null) {
            krepling_wc_session_forget('cart_amount');
        }

        if (krepling_wc_session_get('product_details') !== null) {
            krepling_wc_session_forget('product_details');
        }

        if (empty(krepling_wc_session_list_currency()) && function_exists('krepling_local_currency_catalog')) {
            krepling_wc_session_set('listCurrency', krepling_local_currency_catalog($currencyName));
        }

        return false;
    }
}

if (!function_exists('krepling_wc_session_review_devices')) {
    function krepling_wc_session_review_devices()
    {
        $reviewDevices = krepling_wc_session_get('reviewDeviceData', []);

        if (is_array($reviewDevices)) {
            return $reviewDevices;
        }

        return empty($reviewDevices) ? [] : [$reviewDevices];
    }
}

if (!function_exists('krepling_cookie_value')) {
    function krepling_cookie_value($key, $default = '')
    {
        if (!isset($_COOKIE[$key]) || is_array($_COOKIE[$key])) {
            return $default;
        }

        return sanitize_text_field(wp_unslash((string) $_COOKIE[$key]));
    }
}
