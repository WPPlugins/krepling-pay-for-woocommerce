<?php
/**
 * Cards saved with the store (My account → Payment methods, KRPL-782) at checkout.
 *
 * The Krepling checkout panel (Inline, side drawer, full page) lists the signed-in store
 * customer's saved WooCommerce Krepling cards next to the cards saved to their Krepling
 * account, as ONE list: a store card that is the same card as a Krepling account card (same
 * brand, last 4 and expiry) is shown once (the Krepling account entry). Paying with a store
 * card sends only the WooCommerce token id; the server checks the token belongs to the
 * signed-in customer and the gateway charges the saved payment method (customerId +
 * paymentMethodId, /checkout/one-time-payment), the same path block checkout uses for saved
 * cards. No card number or security code is involved.
 */

defined('ABSPATH') || exit;

if (!function_exists('krepling_store_cards_brand_key')) {
    /** Lower-case brand key used to compare cards ("Mastercard", "MC", "mastercard" → "mastercard"). */
    function krepling_store_cards_brand_key($brand)
    {
        // Same brand mapping as the saved-card logos (raw provider codes like "M" / "X" included).
        if (function_exists('krepling_subscriptions_normalize_card_type')) {
            $brand = krepling_subscriptions_normalize_card_type($brand);
        }

        return preg_replace('/[^a-z]/', '', strtolower(trim((string) $brand)));
    }
}

if (!function_exists('krepling_store_cards_fingerprint')) {
    /**
     * "brand|last4|MM|YYYY" for a card, or '' when the card can't be identified. Expiry is
     * "MM/YY", "MM/YYYY", "MMYY" or separate month + year.
     */
    function krepling_store_cards_fingerprint($brand, $last4, $expiryMonthOrDate, $expiryYear = '')
    {
        $last4 = substr(preg_replace('/\D/', '', (string) $last4), -4);
        $month = '';
        $year = preg_replace('/\D/', '', (string) $expiryYear);

        if ($year === '') {
            $digits = preg_replace('/\D/', '', (string) $expiryMonthOrDate);
            if (strlen($digits) === 4 || strlen($digits) === 6) {
                $month = substr($digits, 0, 2);
                $year = substr($digits, 2);
            }
        } else {
            $month = preg_replace('/\D/', '', (string) $expiryMonthOrDate);
        }

        if (strlen($year) === 2) {
            $year = '20' . $year;
        }

        $brandKey = krepling_store_cards_brand_key($brand);
        if (strlen($last4) !== 4 || $month === '' || strlen($year) !== 4 || $brandKey === '') {
            return '';
        }

        return implode('|', [$brandKey, $last4, str_pad((string) ((int) $month), 2, '0', STR_PAD_LEFT), $year]);
    }
}

if (!function_exists('krepling_store_cards_token_ids')) {
    /**
     * The Krepling customer id + payment method id a store card charges with, or null.
     *
     * @return array{customer_id:string,payment_method_id:string}|null
     */
    function krepling_store_cards_token_ids($paymentToken)
    {
        if (!is_object($paymentToken) || !method_exists($paymentToken, 'get_token')) {
            return null;
        }

        $paymentMethodId = trim((string) $paymentToken->get_token());
        $isPaymentMethodId = function_exists('krepling_account_is_payment_method_id')
            ? krepling_account_is_payment_method_id($paymentMethodId)
            : preg_match('/^kpm_[0-9a-f]{32}$/i', $paymentMethodId) === 1;

        if (!$isPaymentMethodId) {
            return null;
        }

        $customerId = method_exists($paymentToken, 'get_meta')
            ? trim((string) $paymentToken->get_meta('_krepling_customer_id', true))
            : '';
        if ($customerId === '' && preg_match('/^kpm_[0-9a-f]{32}$/i', $paymentMethodId) === 1) {
            // Hosted-fields tokens that came back without a customer id are their own customer (as at checkout).
            $customerId = $paymentMethodId;
        }

        if ($customerId === '') {
            return null;
        }

        return ['customer_id' => $customerId, 'payment_method_id' => $paymentMethodId];
    }
}

if (!function_exists('krepling_store_cards_token_is_expired')) {
    function krepling_store_cards_token_is_expired($paymentToken, $now = null)
    {
        $month = (int) $paymentToken->get_expiry_month();
        $year = (int) $paymentToken->get_expiry_year();
        if ($year > 0 && $year < 100) {
            $year += 2000;
        }
        if ($month < 1 || $month > 12 || $year < 2000) {
            return false; // Unknown expiry: let the gateway decide.
        }

        $now = $now === null ? time() : (int) $now;
        $currentYear = (int) gmdate('Y', $now);
        $currentMonth = (int) gmdate('n', $now);

        return $year < $currentYear || ($year === $currentYear && $month < $currentMonth);
    }
}

if (!function_exists('krepling_store_cards_customer_tokens')) {
    /**
     * The customer's chargeable Krepling store cards (WooCommerce card tokens), newest first.
     * Not filtered by the checkout's WooCommerce token gate (that only offers tokens to
     * subscription carts in the classic checkout); Apple Pay tokens and expired cards are left out.
     *
     * @return WC_Payment_Token_CC[]
     */
    function krepling_store_cards_customer_tokens($userId)
    {
        $userId = absint($userId);
        if ($userId < 1 || !class_exists('WC_Payment_Tokens') || !class_exists('WC_Payment_Token_CC')) {
            return [];
        }

        $tokens = function_exists('krepling_subscriptions_get_customer_tokens_internal')
            ? krepling_subscriptions_get_customer_tokens_internal($userId, 'krepling')
            : WC_Payment_Tokens::get_customer_tokens($userId, 'krepling');
        $tokens = is_array($tokens) ? $tokens : [];

        if (function_exists('krepling_subscriptions_filter_visible_payment_tokens')) {
            $tokens = krepling_subscriptions_filter_visible_payment_tokens($tokens, 'krepling', 'checkout_store_cards');
        }

        $cards = [];
        foreach ($tokens as $paymentToken) {
            if (
                !($paymentToken instanceof WC_Payment_Token_CC) ||
                $paymentToken->get_gateway_id() !== 'krepling' ||
                absint($paymentToken->get_user_id()) !== $userId ||
                krepling_store_cards_token_ids($paymentToken) === null ||
                krepling_store_cards_token_is_expired($paymentToken) ||
                (
                    function_exists('krepling_subscriptions_get_payment_token_source') &&
                    krepling_subscriptions_get_payment_token_source($paymentToken) === 'apple_pay'
                )
            ) {
                continue;
            }

            $cards[] = $paymentToken;
        }

        usort($cards, static function ($a, $b) {
            return absint($b->get_id()) <=> absint($a->get_id());
        });

        return $cards;
    }
}

if (!function_exists('krepling_store_cards_holder_name')) {
    /** Name shown on a store card (WooCommerce tokens don't keep one): the billing or account name. */
    function krepling_store_cards_holder_name($userId)
    {
        $first = trim((string) get_user_meta($userId, 'billing_first_name', true));
        $last = trim((string) get_user_meta($userId, 'billing_last_name', true));
        $name = trim($first . ' ' . $last);

        if ($name === '') {
            $user = function_exists('get_userdata') ? get_userdata($userId) : null;
            if ($user) {
                $name = trim((string) $user->first_name . ' ' . (string) $user->last_name);
            }
        }

        return $name !== '' ? sanitize_text_field($name) : __('Saved card', 'krepling-pay-for-woocommerce');
    }
}

if (!function_exists('krepling_store_cards_for_checkout')) {
    /**
     * Store cards for the checkout's saved-card list, in the same shape as the Krepling account
     * cards ($accountCards, from krepling_new_legacy_checkout_saved_payment_methods()), minus any
     * card already in $accountCards. Each carries source "store" and its WooCommerce token id;
     * no Krepling identifiers go to the page.
     */
    function krepling_store_cards_for_checkout($userId, array $accountCards = [])
    {
        $userId = absint($userId);
        $tokens = krepling_store_cards_customer_tokens($userId);
        if (empty($tokens)) {
            return [];
        }

        $known = [];
        $hasAccountDefault = false;
        foreach ($accountCards as $accountCard) {
            $fingerprint = krepling_store_cards_fingerprint(
                $accountCard['card_type'] ?? '',
                $accountCard['last4'] ?? '',
                $accountCard['expiry_date'] ?? ''
            );
            if ($fingerprint !== '') {
                $known[$fingerprint] = true;
            }
            if (!empty($accountCard['is_default'])) {
                $hasAccountDefault = true;
            }
        }

        $holderName = krepling_store_cards_holder_name($userId);
        $cards = [];
        foreach ($tokens as $paymentToken) {
            $last4 = substr(preg_replace('/\D/', '', (string) $paymentToken->get_last4()), -4);
            $month = str_pad((string) absint($paymentToken->get_expiry_month()), 2, '0', STR_PAD_LEFT);
            $year = (string) $paymentToken->get_expiry_year();
            $fingerprint = krepling_store_cards_fingerprint($paymentToken->get_card_type(), $last4, $month, $year);

            if ($fingerprint !== '') {
                if (isset($known[$fingerprint])) {
                    continue; // Same card as one already listed (Krepling account, or an earlier store token).
                }
                $known[$fingerprint] = true;
            }

            $tokenId = absint($paymentToken->get_id());
            $cards[] = [
                'card_id' => 'wc-token-' . $tokenId,
                'card_type' => sanitize_key((string) $paymentToken->get_card_type()),
                'card_holder_name' => $holderName,
                'expiry_date' => $month . '/' . substr($year, -2),
                'last4' => $last4,
                /* translators: %s: last four digits of the saved card number. */
                'masked_card_display' => sprintf(__('Ending in %s', 'krepling-pay-for-woocommerce'), $last4),
                'supports_saved_method_charge' => true,
                'is_default' => empty($accountCards) && !$hasAccountDefault && $paymentToken->is_default(),
                'is_new_card' => false,
                'source' => 'store',
                'wc_token_id' => $tokenId,
            ];
        }

        return $cards;
    }
}

if (!function_exists('krepling_store_cards_resolve_for_payment')) {
    /**
     * The store card a checkout payment asked for, only if it is a chargeable Krepling card token
     * of the signed-in customer.
     *
     * @return WC_Payment_Token_CC|WP_Error
     */
    function krepling_store_cards_resolve_for_payment($tokenId, $userId)
    {
        $tokenId = absint($tokenId);
        $userId = absint($userId);
        $invalid = new WP_Error(
            'krepling_store_card_invalid',
            __('This saved card can\'t be used. Choose another card or enter a new one.', 'krepling-pay-for-woocommerce'),
            ['status' => 422]
        );

        if ($userId < 1) {
            return new WP_Error(
                'krepling_store_card_signed_out',
                __('Sign in to your account on this store to pay with a saved card.', 'krepling-pay-for-woocommerce'),
                ['status' => 401]
            );
        }

        if ($tokenId < 1 || !class_exists('WC_Payment_Tokens')) {
            return $invalid;
        }

        $paymentToken = WC_Payment_Tokens::get($tokenId);
        if (
            !($paymentToken instanceof WC_Payment_Token_CC) ||
            $paymentToken->get_gateway_id() !== 'krepling' ||
            absint($paymentToken->get_user_id()) !== $userId ||
            krepling_store_cards_token_ids($paymentToken) === null
        ) {
            return $invalid;
        }

        if (
            function_exists('krepling_subscriptions_get_payment_token_source') &&
            krepling_subscriptions_get_payment_token_source($paymentToken) === 'apple_pay'
        ) {
            return $invalid;
        }

        if (krepling_store_cards_token_is_expired($paymentToken)) {
            return new WP_Error(
                'krepling_store_card_expired',
                __('This saved card has expired. Choose another card or enter a new one.', 'krepling-pay-for-woocommerce'),
                ['status' => 422]
            );
        }

        return $paymentToken;
    }
}

if (!function_exists('krepling_store_cards_payment_data')) {
    /**
     * Payment data for paying with a store card: the WooCommerce token id (block-payment saved
     * method path) plus its Krepling ids for the Krepling subscription create.
     */
    function krepling_store_cards_payment_data($paymentToken)
    {
        $ids = krepling_store_cards_token_ids($paymentToken);
        $month = str_pad((string) absint($paymentToken->get_expiry_month()), 2, '0', STR_PAD_LEFT);

        return [
            'payment_source' => 'saved_card',
            'wc-krepling-payment-token' => (string) absint($paymentToken->get_id()),
            'customerId' => $ids['customer_id'],
            'paymentMethodId' => $ids['payment_method_id'],
            'customer_id' => $ids['customer_id'],
            'payment_method_id' => $ids['payment_method_id'],
            'payment_card_type' => sanitize_key((string) $paymentToken->get_card_type()),
            'card_brand' => sanitize_key((string) $paymentToken->get_card_type()),
            'card_last4' => (string) $paymentToken->get_last4(),
            'card_expiry_month' => $month,
            'card_expiry_year' => (string) $paymentToken->get_expiry_year(),
        ];
    }
}
