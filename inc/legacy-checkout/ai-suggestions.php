<?php
defined('ABSPATH') || exit;

/**
 * "Product suggestions" (Krepling portal's Checkout builder, section 8) —
 * when enabled with no explicit "suggest products" rule override, asks the
 * Kora gateway's Gemini-backed endpoint to pick up to 2 genuinely
 * complementary products from the catalog based on real cart contents,
 * instead of a random pick. Results are cached per cart-contents fingerprint
 * (a WP transient) so a repeat view of the same cart doesn't re-call Gemini
 * on every page load, and any failure (missing key, timeout, bad response)
 * falls back to a plain random pick rather than breaking the section.
 */

// No built-in default: set KREPLING_AI_SUGGEST_GATEWAY_URL in wp-config.php.
// An empty value disables AI suggestions entirely so no external requests are
// made without explicit merchant configuration and consent.
if (!defined('KREPLING_AI_SUGGEST_GATEWAY_URL')) {
    define('KREPLING_AI_SUGGEST_GATEWAY_URL', '');
}

if (!function_exists('krepling_ai_suggest_cache_key')) {
    function krepling_ai_suggest_cache_key(array $cartIds, array $candidateIds)
    {
        sort($cartIds);
        sort($candidateIds);
        return 'kp_ai_suggest_' . md5(implode(',', $cartIds) . '|' . implode(',', $candidateIds));
    }
}

if (!function_exists('krepling_ai_suggest_fetch')) {
    /**
     * @param WC_Product[] $cartProducts
     * @param WC_Product[] $candidateProducts
     * @return int[]|null Product IDs Gemini picked (an empty array is a
     * confirmed "nothing fits"), or null on failure — callers must not
     * cache a null result.
     */
    function krepling_ai_suggest_fetch(array $cartProducts, array $candidateProducts)
    {
        if (KREPLING_AI_SUGGEST_GATEWAY_URL === '') {
            return new WP_Error('krepling_ai_suggest_not_configured', 'AI suggestions gateway URL is not configured.');
        }
        $cartPayload = array_map(static function ($p) {
            return ['name' => $p->get_name()];
        }, $cartProducts);

        $candidatePayload = array_map(static function ($p) {
            $description = $p->get_short_description();
            if ($description === '') {
                $description = $p->get_description();
            }
            return [
                'id' => $p->get_id(),
                'name' => $p->get_name(),
                'description' => wp_strip_all_tags((string) $description),
            ];
        }, array_slice($candidateProducts, 0, 30));

        $response = wp_remote_post(KREPLING_AI_SUGGEST_GATEWAY_URL, [
            'headers' => ['Content-Type' => 'application/json'],
            'body' => wp_json_encode([
                'cart_items' => $cartPayload,
                'candidates' => $candidatePayload,
            ]),
            'timeout' => 4,
        ]);

        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($data) || !isset($data['suggested_ids']) || !is_array($data['suggested_ids'])) {
            return null;
        }

        $validIds = array_map(static function ($p) { return $p->get_id(); }, $candidateProducts);
        return array_values(array_intersect(array_map('intval', $data['suggested_ids']), $validIds));
    }
}

if (!function_exists('krepling_ai_suggest_products')) {
    /**
     * @param WC_Product[] $cartProducts
     * @param WC_Product[] $candidateProducts
     * @return WC_Product[] up to 2 products, AI-picked when possible
     */
    function krepling_ai_suggest_products(array $cartProducts, array $candidateProducts)
    {
        if (empty($candidateProducts)) {
            return [];
        }

        $cartIds = array_map(static function ($p) { return $p->get_id(); }, $cartProducts);
        $candidateIds = array_map(static function ($p) { return $p->get_id(); }, $candidateProducts);
        $cacheKey = krepling_ai_suggest_cache_key($cartIds, $candidateIds);

        $cached = get_transient($cacheKey);
        if ($cached === false) {
            $cached = krepling_ai_suggest_fetch($cartProducts, $candidateProducts);
            // Cache both successful picks AND a confirmed-empty result —
            // only a failed/unreachable call is left uncached, so the next
            // page view retries Gemini instead of being stuck on a fallback.
            if ($cached !== null) {
                set_transient($cacheKey, $cached, 6 * HOUR_IN_SECONDS);
            }
        }

        if (is_array($cached) && !empty($cached)) {
            $byId = [];
            foreach ($candidateProducts as $product) {
                $byId[$product->get_id()] = $product;
            }
            $picked = [];
            foreach ($cached as $id) {
                if (isset($byId[$id])) {
                    $picked[] = $byId[$id];
                }
                if (count($picked) >= 2) {
                    break;
                }
            }
            if (!empty($picked)) {
                return $picked;
            }
        }

        if (is_array($cached)) {
            // Gemini was reached and confirmed nothing fits — respect that
            // rather than second-guessing it with a random pick.
            return [];
        }

        // Gemini unavailable or timed out — fall back to a plain random
        // pick so the section still shows something reasonable.
        shuffle($candidateProducts);
        return array_slice($candidateProducts, 0, 2);
    }
}
