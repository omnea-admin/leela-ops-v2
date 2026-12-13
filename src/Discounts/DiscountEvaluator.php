<?php

namespace Leela\Ops\Discounts;

use Leela\Ops\Costing\CostingEngine;

/**
 * The discount-rule evaluator: pure, no database. Port of leela-ops app/services/discounts/evaluate.js, which
 * reproduces the draft-order behaviour exactly. Nothing is "improved":
 *
 *  - applicable = active AND inside [starts_at, ends_at] AND the rule's category toggle is on (a non-blank campaign
 *    makes it an "event" rule, otherwise a "scope" rule) AND customer type matches (a rule with a type never matches a
 *    customer without one) AND place of supply matches the customer's province (case-insensitive) AND the PIN list
 *    contains the customer's PIN (exact) AND, for a product rule WITH targets, at least one cart line is targeted AND
 *    the minimum quantity and minimum amount (sum of unit price x quantity, all lines) are reached;
 *  - order: priority ascending, then last updated descending, then id;
 *  - auto-selection: the first applicable rule whose action is a percentage or fixed discount;
 *  - application: order scope gives ONE order-level discount, product scope a line discount on every targeted line
 *    (every line when the rule has no targets); a value of 0 applies nothing; exactly one rule per document.
 *  - NOT evaluated (stored and shown only): price_override, free_quantity, customer_tag, product_tag, allowed_roles,
 *    stop_processing.
 *
 * Rule: id, name, scope (order|product), campaign, priority, active, starts_at, ends_at, customer_type (code),
 * variant_ids[], min_qty, min_amount, place_of_supply[], pin_codes[], action_type, action_value, notes, rule_updated_at.
 * Context: customer {customer_type, province, zip}|null, items [{variant_id, quantity, unit_price}], apply_scope,
 * apply_event, now.
 */
final class DiscountEvaluator
{
    public const SUPPORTED_ACTIONS = ['percentage_discount', 'fixed_discount'];

    public const ORDER_TITLE = 'Leela Ops Discount';

    public const ORDER_DESCRIPTION = 'Leela Ops order discount';

    public const LINE_TITLE_FALLBACK = 'Leela Ops Discount Rule';

    public const LINE_DESCRIPTION_FALLBACK = 'Discount rule';

    private static function lower(mixed $v): string
    {
        return mb_strtolower((string) ($v ?? ''));
    }

    private static function list(mixed $v): array
    {
        return is_array($v) ? array_values($v) : [];
    }

    private static function moment(mixed $v): float
    {
        if ($v instanceof \DateTimeInterface) {
            return (float) $v->format('U.u');
        }

        return (float) (new \DateTimeImmutable((string) $v, new \DateTimeZone('UTC')))->format('U.u');
    }

    public static function isSupported(?array $rule): bool
    {
        return $rule !== null && in_array($rule['action_type'] ?? null, self::SUPPORTED_ACTIONS, true);
    }

    public static function isEventRule(array $rule): bool
    {
        return trim((string) ($rule['campaign'] ?? '')) !== '';
    }

    public static function lineTargeted(array $rule, array $item): bool
    {
        $variants = self::list($rule['variant_ids'] ?? []);

        return $variants === [] || in_array($item['variant_id'], $variants, true);
    }

    public static function isApplicable(array $rule, array $ctx): bool
    {
        if (empty($rule['active'])) {
            return false;
        }
        $now = self::moment($ctx['now'] ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        if (! empty($rule['starts_at']) && self::moment($rule['starts_at']) > $now) {
            return false;
        }
        if (! empty($rule['ends_at']) && self::moment($rule['ends_at']) < $now) {
            return false;
        }
        $event = self::isEventRule($rule);
        if (! ((! empty($ctx['apply_event']) && $event) || (! empty($ctx['apply_scope']) && ! $event))) {
            return false;
        }
        $customer = $ctx['customer'] ?? null;
        $customerType = $customer['customer_type'] ?? null;
        if (! empty($rule['customer_type'])) {
            if (! $customerType || self::lower($rule['customer_type']) !== self::lower($customerType)) {
                return false;
            }
        }
        $places = self::list($rule['place_of_supply'] ?? []);
        if ($places) {
            $province = self::lower($customer['province'] ?? '');
            if (! array_filter($places, fn ($p) => self::lower($p) === $province)) {
                return false;
            }
        }
        $pins = self::list($rule['pin_codes'] ?? []);
        if ($pins && ! in_array((string) ($customer['zip'] ?? ''), array_map('strval', $pins), true)) {
            return false;
        }
        $items = self::list($ctx['items'] ?? []);
        $targets = self::list($rule['variant_ids'] ?? []);
        if (($rule['scope'] ?? null) === 'product' && $targets && ! array_filter($items, fn ($i) => in_array($i['variant_id'], $targets, true))) {
            return false;
        }
        $qty = array_sum(array_map(fn ($i) => (float) ($i['quantity'] ?? 0), $items));
        if (($rule['min_qty'] ?? null) !== null && $qty < (float) $rule['min_qty']) {
            return false;
        }
        $gross = array_sum(array_map(fn ($i) => (float) ($i['unit_price'] ?? 0) * (float) ($i['quantity'] ?? 0), $items));
        if (($rule['min_amount'] ?? null) !== null && $gross < (float) $rule['min_amount']) {
            return false;
        }

        return true;
    }

    /** Priority ascending, last updated descending, then id (deterministic). */
    public static function compareRules(array $a, array $b): int
    {
        $p = (int) ($a['priority'] ?? 100) <=> (int) ($b['priority'] ?? 100);
        if ($p !== 0) {
            return $p;
        }
        $t = self::moment($b['rule_updated_at'] ?? '1970-01-01') <=> self::moment($a['rule_updated_at'] ?? '1970-01-01');
        if ($t !== 0) {
            return $t;
        }

        return strcmp((string) $a['id'], (string) $b['id']);
    }

    /** The rule's own notes without the "[Legacy] ..." lines the migration appended. */
    public static function businessNotes(?string $notes): string
    {
        $lines = array_filter(preg_split('/\r?\n/', (string) $notes), fn ($l) => ! str_starts_with($l, '[Legacy] '));

        return trim(implode("\n", $lines));
    }

    public static function applicableRules(array $rules, array $ctx): array
    {
        $list = array_values(array_filter($rules, fn ($r) => self::isApplicable($r, $ctx)));
        usort($list, [self::class, 'compareRules']);

        return $list;
    }

    /** The first applicable rule with a supported action, or null. */
    public static function autoSelect(array $applicable): ?array
    {
        foreach ($applicable as $rule) {
            if (self::isSupported($rule)) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * The discount a rule produces on a cart.
     *
     * @return array{rule_id: ?string, order: ?array, lines: array<string, array>}
     */
    public static function discountFor(?array $rule, array $items): array
    {
        $out = ['rule_id' => $rule['id'] ?? null, 'order' => null, 'lines' => []];
        if (! $rule || ! self::isSupported($rule)) {
            return $out;
        }
        $type = $rule['action_type'] === 'percentage_discount' ? 'PERCENTAGE' : 'FIXED_AMOUNT';
        $value = (float) ($rule['action_value'] ?? 0);
        if ($rule['scope'] === 'order') {
            if ($value > 0) {
                $out['order'] = ['value_type' => $type, 'value' => $value, 'title' => self::ORDER_TITLE, 'description' => self::ORDER_DESCRIPTION];
            }

            return $out;
        }
        if ($rule['scope'] === 'product') {
            foreach ($items as $item) {
                if (! self::lineTargeted($rule, $item) || ! ($value > 0)) {
                    continue;
                }
                $out['lines'][$item['variant_id']] = [
                    'value_type' => $type, 'value' => $value,
                    'title' => ($rule['name'] ?? '') !== '' ? $rule['name'] : self::LINE_TITLE_FALLBACK,
                    'description' => self::businessNotes($rule['notes'] ?? null) ?: self::LINE_DESCRIPTION_FALLBACK,
                ];
            }
        }

        return $out;
    }

    /** The estimate of the discount amount: line discounts first, then the order discount on the remainder. */
    public static function estimateDiscount(array $decision, array $items): float
    {
        $subtotal = array_sum(array_map(fn ($i) => (float) $i['unit_price'] * (float) $i['quantity'], $items));
        $lineTotal = 0.0;
        foreach ($items as $item) {
            $d = $decision['lines'][$item['variant_id']] ?? null;
            if (! $d) {
                continue;
            }
            $gross = (float) $item['unit_price'] * (float) $item['quantity'];
            $lineTotal += $d['value_type'] === 'FIXED_AMOUNT' ? $d['value'] * (float) $item['quantity'] : $gross * ($d['value'] / 100);
        }
        $afterLines = $subtotal - $lineTotal;
        $order = $decision['order'] ?? null;
        $orderDiscount = ! $order ? 0.0 : ($order['value_type'] === 'PERCENTAGE' ? $afterLines * ($order['value'] / 100) : (float) $order['value']);
        $estimatedTotal = max(0.0, $afterLines - $orderDiscount);

        return CostingEngine::round($subtotal - $estimatedTotal, 2);
    }

    /** Differences between two decisions (empty = identical). */
    public static function diffDecisions(array $a, array $b): array
    {
        $same = fn ($x, $y) => (! $x && ! $y) || ($x && $y && $x['value_type'] === $y['value_type'] && abs((float) $x['value'] - (float) $y['value']) < 1e-9);
        $out = [];
        if (($a['rule_id'] ?? null) !== ($b['rule_id'] ?? null)) {
            $out[] = ['field' => 'rule', 'a' => $a['rule_id'] ?? null, 'b' => $b['rule_id'] ?? null];
        }
        if (! $same($a['order'] ?? null, $b['order'] ?? null)) {
            $out[] = ['field' => 'order_discount', 'a' => $a['order'] ?? null, 'b' => $b['order'] ?? null];
        }
        $keys = array_unique(array_merge(array_keys($a['lines'] ?? []), array_keys($b['lines'] ?? [])));
        sort($keys);
        foreach ($keys as $k) {
            if (! $same($a['lines'][$k] ?? null, $b['lines'][$k] ?? null)) {
                $out[] = ['field' => "line:$k", 'a' => $a['lines'][$k] ?? null, 'b' => $b['lines'][$k] ?? null];
            }
        }

        return $out;
    }

    /** Signature (sha256 hex) of everything a decision depended on. */
    public static function cartSignature(array $ctx): string
    {
        $customer = $ctx['customer'] ?? null;
        $items = array_map(fn ($i) => [(string) $i['variant_id'], (float) $i['quantity'], (float) $i['unit_price']], self::list($ctx['items'] ?? []));
        usort($items, fn ($x, $y) => strcmp($x[0], $y[0]));

        return hash('sha256', json_encode([
            'customer' => $customer['id'] ?? null, 'customer_type' => $customer['customer_type'] ?? '',
            'province' => $customer['province'] ?? '', 'zip' => $customer['zip'] ?? '', 'items' => $items,
            'apply_scope' => (bool) ($ctx['apply_scope'] ?? false), 'apply_event' => (bool) ($ctx['apply_event'] ?? false),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
