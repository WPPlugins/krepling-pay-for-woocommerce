<?php
/**
 * Checkout Studio document `krepling.checkout-studio/1`: the defensive sanitiser.
 *
 * The gateway validates every document before it can be published; the store checks it again before it renders
 * anything (it never trusts the shape it was sent). Same registry, slots, counts, placement rules, text rule and
 * error codes as the gateway's validator (the document contract). A document with any error is not
 * rendered at all: the store keeps its standard checkout and reports `invalid_document`.
 *
 * Pure functions (no WordPress calls), so scripts/test-checkout-studio-document.php runs them directly.
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/document-rules.php';
require_once __DIR__ . '/publication.php';

if (!function_exists('krepling_checkout_studio_validate_document')) {
    /**
     * Every problem in $document as [{path, code}]; an empty list means it is valid. $document is the decoded
     * JSON (json_decode(..., true)).
     */
    function krepling_checkout_studio_validate_document(mixed $document): array
    {
        $errors = [];
        $add    = static function (string $path, string $code) use (&$errors): void {
            $errors[] = ['path' => $path, 'code' => $code];
        };
        if (!krepling_checkout_studio_exact_keys($document, ['schema', 'theme', 'components', 'thankYou'], '', $add)) {
            return $errors;
        }
        if (($document['schema'] ?? null) !== 'krepling.checkout-studio/1') {
            $add('schema', 'schema');
            return $errors;
        }
        if (krepling_checkout_studio_document_size($document) > 40000) {
            $add('', 'too_large');
            return $errors;
        }

        if (array_key_exists('theme', $document)) {
            $colors = ['accent', 'pageBackground', 'surfaceBackground', 'inputBackground', 'inputBorder'];
            $theme  = array_fill_keys($colors, ['color']) + [
                'headingFont'  => ['enum', ['grotesk', 'serif', 'system']],
                'inputRadius'  => ['int', 0, 20],
                'buttonRadius' => ['int', 0, 24],
            ];
            krepling_checkout_studio_validate_props($theme, $document['theme'], 'theme', $add);
        }
        if (array_key_exists('components', $document)) {
            krepling_checkout_studio_validate_components($document['components'], $add);
        }
        if (array_key_exists('thankYou', $document)) {
            $copy = ['heading' => ['text', 1, 60], 'message' => ['text', 0, 160], 'continueShopping' => ['bool']];
            krepling_checkout_studio_validate_props($copy, $document['thankYou'], 'thankYou', $add);
        }

        return $errors;
    }
}

if (!function_exists('krepling_checkout_studio_validate_row')) {
	/**
	 * Check a component against its registered slot, visibility and property rules.
	 *
	 * @param array    $row  Component to check.
	 * @param array    $spec Registry definition.
	 * @param string   $path Path in the document.
	 * @param callable $add  Record a validation error.
	 */
    function krepling_checkout_studio_validate_row(array $row, array $spec, string $path, callable $add): void
    {
        if (!in_array($row['slot'] ?? null, $spec['slots'], true)) {
            $add($path . '.slot', 'slot');
        }
        $visible = $row['visible'] ?? null;
        if (!is_bool($visible)) {
            $add($path . '.visible', 'type');
        } elseif (!$visible && !$spec['hideable']) {
            $add($path . '.visible', 'not_hideable');
        }
        if (array_key_exists('props', $row)) {
            krepling_checkout_studio_validate_props($spec['props'], $row['props'], $path . '.props', $add);
        }
    }
}

if (!function_exists('krepling_checkout_studio_validate_id')) {
	/**
	 * Record each valid component ID once and report duplicates at their source.
	 *
	 * @param mixed    $id   Proposed component ID.
	 * @param array    $seen IDs already encountered.
	 * @param string   $path Path in the document.
	 * @param callable $add  Record a validation error.
	 */
    function krepling_checkout_studio_validate_id(mixed $id, array &$seen, string $path, callable $add): void
    {
        if (!is_string($id) || !preg_match('/^c_[a-z0-9]{6,32}$/D', $id)) {
            $add($path . '.id', 'pattern');
        } elseif (isset($seen[$id])) {
            $add($path . '.id', 'duplicate_id');
        } else {
            $seen[$id] = true;
        }
    }
}

if (!function_exists('krepling_checkout_studio_validate_components')) {
	/**
	 * Validate the component list before checking layout constraints.
	 *
	 * @param mixed    $rows Document components.
	 * @param callable $add  Record a validation error.
	 */
    function krepling_checkout_studio_validate_components(mixed $rows, callable $add): void
    {
        if (!krepling_checkout_studio_is_list($rows)) {
            $add('components', 'type');
            return;
        }
        if (count($rows) < 8 || count($rows) > 20) {
            $add('components', 'count');
        }

        $registry = krepling_checkout_studio_registry();
        $seen     = [];
        $typed    = [];
        foreach ($rows as $i => $row) {
            $path = 'components[' . $i . ']';
            if (!krepling_checkout_studio_exact_keys($row, ['id', 'type', 'slot', 'visible', 'props'], $path, $add)) {
                continue;
            }
            krepling_checkout_studio_validate_id($row['id'] ?? null, $seen, $path, $add);
            $type = $row['type'] ?? null;
            if (!is_string($type) || !isset($registry[$type])) {
                $add($path . '.type', 'enum');
                continue;
            }
            krepling_checkout_studio_validate_row($row, $registry[$type], $path, $add);
            $typed[] = $row;
        }

        krepling_checkout_studio_validate_layout($typed, $registry, $add);
    }
}

if (!function_exists('krepling_checkout_studio_validate_layout')) {
	/**
	 * Check required rows, per-type limits and placement across the slots.
	 *
	 * @param array    $typed    Rows grouped by type.
	 * @param array    $registry Component definitions.
	 * @param callable $add      Record a validation error.
	 */
    function krepling_checkout_studio_validate_layout(array $typed, array $registry, callable $add): void
    {
        $counts = array_count_values(array_column($typed, 'type'));
        foreach ($registry as $type => $spec) {
            $count = $counts[$type] ?? 0;
            if ($count < $spec['min'] || $count > $spec['max']) {
                $add('components', 'count');
                break;
            }
        }

        if (!krepling_checkout_studio_placement_ok($typed)) {
            $add('components', 'order');
        }
    }
}

if (!function_exists('krepling_checkout_studio_form_placement_ok')) {
	/**
	 * Check that address, delivery instructions, shipping and payment stay in order.
	 *
	 * @param array $form Form component order.
	 */
    function krepling_checkout_studio_form_placement_ok(array $form): bool
    {
        if (($form[0] ?? null) !== 'express-checkout' || end($form) !== 'payment-methods') {
            return false;
        }
        $address = array_search('shipping-address', $form, true);
        if (false === $address) {
            return true; // Missing address is already reported by the component counts.
        }
        $methods  = array_search('shipping-methods', $form, true);
        $delivery = array_search('delivery-instructions', $form, true);

        return (false === $methods || $methods > $address) && (false === $delivery || $delivery === $address + 1);
    }
}

if (!function_exists('krepling_checkout_studio_rows')) {
	/**
	 * Preserve document order, including hidden rows that reserve a position.
	 *
	 * @param array  $rows Component rows.
	 * @param string $slot Slot to select.
	 */
    function krepling_checkout_studio_rows(array $rows, string $slot): array
    {
        return array_values(array_filter(
            $rows,
            static fn(array $row): bool => ($row['slot'] ?? null) === $slot
        ));
    }
}

if (!function_exists('krepling_checkout_studio_placement_ok')) {
	/**
	 * Apply the protected ordering rules independently within each slot.
	 *
	 * @param array $rows Document components.
	 */
    function krepling_checkout_studio_placement_ok(array $rows): bool
    {
        $types   = static fn(string $slot): array => array_column(krepling_checkout_studio_rows($rows, $slot), 'type');
        $summary = $types('summary');
        $after   = $types('after-action');

        return krepling_checkout_studio_form_placement_ok($types('form'))
            && ([] === $summary || 'order-summary' === $summary[0])
            && (!in_array('trust-badges', $after, true) || 'trust-badges' === $after[0]);
    }
}
