<?php
defined('ABSPATH') || exit;

/**
 * "Advanced rules" from the Krepling portal's Checkout builder. Evaluated
 * fresh on every request against the real cart/customer context — no
 * caching, since a rule like "order total is below $20" has to react to
 * whatever's in the cart right now.
 */

if (!function_exists('krepling_rules_get_configured')) {
    function krepling_rules_get_configured()
    {
        $settings = get_option('woocommerce_krepling_settings', []);
        $rules = json_decode((string) ($settings['rules'] ?? ''), true);
        return is_array($rules) ? $rules : [];
    }
}

if (!function_exists('krepling_rules_region_label')) {
    function krepling_rules_region_label($countryCode)
    {
        $countryCode = strtoupper((string) $countryCode);
        $eu = ['AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE'];
        if ($countryCode === 'US') {
            return 'the United States';
        }
        if ($countryCode === 'GB') {
            return 'the United Kingdom';
        }
        if ($countryCode === 'CA') {
            return 'Canada';
        }
        if ($countryCode === 'AU') {
            return 'Australia';
        }
        if (in_array($countryCode, $eu, true)) {
            return 'the European Union';
        }
        return '';
    }
}

if (!function_exists('krepling_rules_current_country')) {
    function krepling_rules_current_country()
    {
        if (!class_exists('WC_Geolocation')) {
            return '';
        }
        $geo = WC_Geolocation::geolocate_ip('', true, true);
        return (string) ($geo['country'] ?? '');
    }
}

if (!function_exists('krepling_rules_customer_order_status')) {
    /**
     * @return bool|null true = known returning customer, false = known
     * first-time customer, null = identity not known yet (e.g. a fresh
     * guest session before an email has ever been captured) — callers must
     * treat null as "match neither 'returning' nor 'first order'", not as
     * a default to either state.
     */
    function krepling_rules_customer_order_status()
    {
        $email = '';
        if (function_exists('is_user_logged_in') && is_user_logged_in()) {
            $email = (string) wp_get_current_user()->user_email;
        } elseif (function_exists('WC') && WC() && WC()->customer) {
            $email = (string) WC()->customer->get_billing_email();
        }
        if ($email === '' || !function_exists('wc_get_orders')) {
            return null;
        }
        $priorOrders = wc_get_orders([
            'billing_email' => $email,
            'status' => ['wc-completed', 'wc-processing'],
            'limit' => 1,
            'return' => 'ids',
        ]);
        return !empty($priorOrders);
    }
}

if (!function_exists('krepling_rules_parse_discount')) {
    function krepling_rules_parse_discount($param, $subtotal)
    {
        $param = trim((string) $param);
        if ($param === '') {
            return 0.0;
        }
        if (substr($param, -1) === '%') {
            $pct = (float) rtrim($param, '%');
            return round(((float) $subtotal) * ($pct / 100), 2);
        }
        $num = (float) preg_replace('/[^0-9.]/', '', $param);
        return round($num, 2);
    }
}

if (!function_exists('krepling_rules_evaluate')) {
    /**
     * @param WC_Cart|null $cart
     * @return array{hide_apple_pay:bool,force_apple_pay:bool,force_nudges:array,require_fields:array,messages:array,discount_amount:float,discount_label:string,free_shipping:bool,suggest_query:string}
     */
    function krepling_rules_evaluate($cart = null)
    {
        $effects = [
            'hide_apple_pay' => false,
            'force_apple_pay' => false,
            'force_nudges' => [],
            'require_fields' => [],
            'messages' => [],
            'discount_amount' => 0.0,
            'discount_label' => '',
            'free_shipping' => false,
            'suggest_query' => '',
        ];

        $rules = krepling_rules_get_configured();
        if (empty($rules)) {
            return $effects;
        }

        $subtotal = $cart && method_exists($cart, 'get_subtotal') ? (float) $cart->get_subtotal() : 0.0;
        $itemNames = [];
        if ($cart && method_exists($cart, 'get_cart')) {
            foreach ($cart->get_cart() as $item) {
                $product = $item['data'] ?? null;
                if ($product) {
                    $itemNames[] = mb_strtolower($product->get_name());
                }
            }
        }
        $regionLabel = krepling_rules_region_label(krepling_rules_current_country());
        // true/false = known; null = identity not known yet this request
        // (e.g. a fresh guest session with no email captured yet) — a null
        // must match neither 'returning' nor 'first_order' below, since
        // defaulting an unknown shopper to either state is a guess, not a
        // real signal.
        $customerOrderStatus = krepling_rules_customer_order_status();

        $nudgeLabelMap = [
            'Gift option' => 'gift',
            'Promo banner' => 'promo',
            'Trust badges' => 'trust',
            'Urgency cue' => 'urgency',
        ];

        foreach ($rules as $rule) {
            $cond = (string) ($rule['cond'] ?? '');
            $value = (string) ($rule['value'] ?? '');
            $matched = false;

            switch ($cond) {
                case 'total_below':
                    $matched = $value !== '' && $subtotal < (float) $value;
                    break;
                case 'total_above':
                    $matched = $value !== '' && $subtotal > (float) $value;
                    break;
                case 'region_is':
                    $matched = $regionLabel !== '' && $regionLabel === $value;
                    break;
                case 'returning':
                    $matched = $customerOrderStatus === true;
                    break;
                case 'first_order':
                    $matched = $customerOrderStatus === false;
                    break;
                case 'has_item':
                    $needle = mb_strtolower($value);
                    $matched = $needle !== '' && !empty(array_filter($itemNames, static function ($name) use ($needle) {
                        return str_contains($name, $needle);
                    }));
                    break;
            }

            if (!$matched) {
                continue;
            }

            foreach ((array) ($rule['actions'] ?? []) as $action) {
                $id = (string) ($action['id'] ?? '');
                $param = (string) ($action['param'] ?? '');

                switch ($id) {
                    case 'hide_express':
                        $effects['hide_apple_pay'] = true;
                        break;
                    case 'require_field':
                        if ($param !== '') {
                            $effects['require_fields'][] = $param;
                        }
                        break;
                    case 'discount':
                        $amount = krepling_rules_parse_discount($param, $subtotal);
                        if ($amount > 0) {
                            $effects['discount_amount'] += $amount;
                            $effects['discount_label'] = 'Discount';
                        }
                        break;
                    case 'free_shipping':
                        $effects['free_shipping'] = true;
                        break;
                    case 'message':
                        if ($param !== '') {
                            $effects['messages'][] = $param;
                        }
                        break;
                    case 'add_nudge':
                        if (isset($nudgeLabelMap[$param])) {
                            $effects['force_nudges'][] = $nudgeLabelMap[$param];
                        }
                        break;
                    case 'suggest':
                        if ($param !== '') {
                            $effects['suggest_query'] = $param;
                        }
                        break;
                    case 'offer_method':
                        // Apple Pay is the only real express method — this
                        // force-enables it for matching orders even if the
                        // Express payment methods section itself has it off.
                        if ($param === 'Apple Pay') {
                            $effects['force_apple_pay'] = true;
                        }
                        break;
                }
            }
        }

        return $effects;
    }
}

/* Apply a matched "discount" action to the real cart total — a rule that
 * promises money off has to actually take it off, not just show a line. */
add_action('woocommerce_cart_calculate_fees', function ($cart) {
    if (!$cart || !method_exists($cart, 'add_fee')) {
        return;
    }
    $effects = krepling_rules_evaluate($cart);
    if ($effects['discount_amount'] > 0) {
        $cart->add_fee($effects['discount_label'] ?: 'Discount', -1 * $effects['discount_amount'], false);
    }
}, 20);

/* Apply a matched "free shipping" action by zeroing whatever shipping rates
 * would otherwise apply, rather than only labeling shipping "Free" in copy. */
add_filter('woocommerce_package_rates', function ($rates) {
    $cart = function_exists('WC') ? WC()->cart : null;
    $effects = krepling_rules_evaluate($cart);
    if (empty($effects['free_shipping'])) {
        return $rates;
    }
    foreach ($rates as $rate) {
        $rate->cost = 0;
        if (!empty($rate->taxes) && is_array($rate->taxes)) {
            $rate->taxes = array_map(static function () {
                return 0;
            }, $rate->taxes);
        }
    }
    return $rates;
}, 100);
