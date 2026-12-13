<?php

namespace Leela\Ops\Costing;

/**
 * The costing engine: pure functions, no database. Ported line by line from leela-ops app/costing/engine.js.
 *
 * Every money value is in rupees. Unless a name says "incl", values are EX GST (recoverable input GST is never a cost,
 * output GST is never revenue). MRP is GST-inclusive by law, so a channel's buy price derived from MRP is GST-inclusive
 * too, and our net revenue is buy price / (1 + GST rate). Cost basis: the LATEST landed material cost (replacement
 * cost), with the weighted average of the last 365 days reported alongside for reference only.
 *
 * Rows are the database rows as plain arrays with their column names (valid_from, voided_at, qty_kg ...). Results use
 * snake_case keys. Numbers are rounded the same way JavaScript's Math.round does (halves go up), so results match the
 * Node version digit for digit.
 */
final class CostingEngine
{
    public const FORMULA_VERSION = 'costing-v1';

    public static function round(null|int|float|string $n, int $dp = 2): ?float
    {
        if ($n === null || $n === '' || ! is_finite((float) $n)) {
            return null;
        }
        $scale = 10 ** $dp;

        return floor((float) $n * $scale + 0.5) / $scale;
    }

    public static function money(null|int|float|string $n): ?float
    {
        return self::round($n, 2);
    }

    private static function num(mixed $v): ?float
    {
        return $v === null || $v === '' ? null : (float) $v;
    }

    /** 'YYYY-MM-DD' (UTC calendar date) of a date or datetime value. */
    public static function dateKey(mixed $value): ?string
    {
        if ($value === null || $value === '' || $value === false) {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
        }
        $text = (string) $value;
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $text)) {
            return substr($text, 0, 10);
        }
        $time = strtotime($text);

        return $time === false ? null : gmdate('Y-m-d', $time);
    }

    private static function live(array $row): bool
    {
        return empty($row['voided_at']);
    }

    private static function enteredAt(array $row): float
    {
        if (empty($row['entered_at'])) {
            return 0.0;
        }
        try {
            return (float) (new \DateTimeImmutable((string) $row['entered_at'], new \DateTimeZone('UTC')))->format('U.u');
        } catch (\Exception) {
            return 0.0;
        }
    }

    /**
     * The row in force on $asOf among effective-dated rows: valid_from <= asOf, not voided, latest valid_from, ties
     * broken by the latest entry. An end date is never stored: a row lasts until the next valid_from.
     */
    public static function effectiveRow(array $rows, mixed $asOf, string $dateField = 'valid_from'): ?array
    {
        $day = self::dateKey($asOf);
        $best = null;
        foreach ($rows as $row) {
            if (! self::live($row)) {
                continue;
            }
            $from = self::dateKey($row[$dateField] ?? null);
            if ($from === null || $from > $day) {
                continue;
            }
            if ($best === null) {
                $best = $row;
                continue;
            }
            $bestFrom = self::dateKey($best[$dateField]);
            if ($from > $bestFrom || ($from === $bestFrom && self::enteredAt($row) > self::enteredAt($best))) {
                $best = $row;
            }
        }

        return $best;
    }

    // ------------------------------------------------------------------ materials

    /**
     * Landed cost of every receipt line of non-voided trips: the trip charge is split by weight, so every line of a
     * trip carries the same freight per kg.
     *
     * @param  array<int, array>  $trips  each with id, trip_date, trip_cost, voided_at, entered_at and receipts[] (article_id, qty_kg, price_per_kg, supplier_name, invoice_no)
     */
    public static function landedReceipts(array $trips): array
    {
        $out = [];
        foreach ($trips as $trip) {
            if (! self::live($trip)) {
                continue;
            }
            $lines = $trip['receipts'] ?? [];
            $totalKg = array_sum(array_map(fn ($r) => (float) $r['qty_kg'], $lines));
            $freightPerKg = $totalKg > 0 ? (float) $trip['trip_cost'] / $totalKg : 0.0;
            foreach ($lines as $r) {
                $price = (float) $r['price_per_kg'];
                $out[] = array_merge($r, [
                    'trip_id' => $trip['id'],
                    'trip_date' => self::dateKey($trip['trip_date']),
                    'entered_at' => $trip['entered_at'] ?? null,
                    'qty_kg' => (float) $r['qty_kg'],
                    'price_per_kg' => $price,
                    'freight_per_kg' => self::round($freightPerKg, 4),
                    'landed_per_kg' => self::round($price + $freightPerKg, 4),
                ]);
            }
        }

        return $out;
    }

    /**
     * Cost per kg of a raw article on $asOf: the latest landed receipt, or with no receipt the latest quote or estimate.
     *
     * @return array{per_kg: ?float, basis: ?string, date: ?string, wac365: ?float, detail: string}
     */
    public static function materialCostPerKg(array $receipts, array $estimates, mixed $asOf): array
    {
        $day = self::dateKey($asOf);
        $usable = array_values(array_filter($receipts, fn ($r) => ! empty($r['trip_date']) && $r['trip_date'] <= $day));
        $latest = null;
        foreach ($usable as $r) {
            if ($latest === null || $r['trip_date'] > $latest['trip_date'] || ($r['trip_date'] === $latest['trip_date'] && self::enteredAt($r) > self::enteredAt($latest))) {
                $latest = $r;
            }
        }
        $windowStart = gmdate('Y-m-d', strtotime("$day 00:00:00 UTC -365 days"));
        $recent = array_values(array_filter($usable, fn ($r) => $r['trip_date'] > $windowStart));
        $kg = array_sum(array_map(fn ($r) => $r['qty_kg'], $recent));
        $wac365 = $kg > 0 ? self::round(array_sum(array_map(fn ($r) => $r['qty_kg'] * $r['landed_per_kg'], $recent)) / $kg, 4) : null;
        if ($latest !== null) {
            return [
                'per_kg' => $latest['landed_per_kg'], 'basis' => 'receipt', 'date' => $latest['trip_date'], 'wac365' => $wac365,
                'detail' => '₹'.self::round($latest['price_per_kg'], 2).'/kg + freight ₹'.self::round($latest['freight_per_kg'], 2).'/kg'
                    .(! empty($latest['supplier_name']) ? " ({$latest['supplier_name']})" : ''),
            ];
        }
        $estimate = self::effectiveRow($estimates, $day);
        if ($estimate !== null) {
            return [
                'per_kg' => (float) $estimate['cost_per_kg'], 'basis' => $estimate['source'], 'date' => self::dateKey($estimate['valid_from']), 'wac365' => $wac365,
                'detail' => $estimate['source'].(! empty($estimate['supplier_name']) ? " from {$estimate['supplier_name']}" : ''),
            ];
        }

        return ['per_kg' => null, 'basis' => null, 'date' => null, 'wac365' => $wac365, 'detail' => 'no receipt or estimate'];
    }

    /** kg of material in one pack. Oils: ml to litres to kg via density. Powders: g to kg. */
    public static function materialKgPerPack(array $material, mixed $fillQty): ?float
    {
        $q = (float) $fillQty;
        if (! ($q > 0)) {
            return null;
        }
        if (($material['fill_unit'] ?? null) === 'g') {
            return $q / 1000;
        }
        $density = self::num($material['density_kg_per_l'] ?? null);

        return $density > 0 ? ($q / 1000) * $density : null;
    }

    // ------------------------------------------------------------------ pack

    /**
     * Cost of the pack (container, label, seal, sleeve, labour, carton share, other), ex GST. Packing loss applies to
     * physical components, not to labour. A carton line is shared by the units per carton.
     *
     * @param  array  $format  packing_loss_pct, units_per_carton, lines[] each {qty, component {id, kind, name}, price {unit_cost, valid_from}|null}
     * @return array{total: ?float, parts: array, flags: array}
     */
    public static function packCost(array $format): array
    {
        $flags = [];
        $loss = 1 + (self::num($format['packing_loss_pct'] ?? null) ?? 0) / 100;
        $parts = [];
        $total = 0.0;
        $lines = $format['lines'] ?? [];
        foreach ($lines as $line) {
            $c = $line['component'];
            $qty = (float) $line['qty'];
            if (empty($line['price'])) {
                $flags[] = ['code' => 'missing_component_price', 'message' => "No price for {$c['name']}"];
                $parts[] = ['kind' => $c['kind'], 'name' => $c['name'], 'cost' => null];
                continue;
            }
            $cost = (float) $line['price']['unit_cost'] * $qty;
            if ($c['kind'] === 'carton') {
                $upc = self::num($format['units_per_carton'] ?? null);
                if (! ($upc > 0)) {
                    $flags[] = ['code' => 'missing_units_per_carton', 'message' => "Set units per carton to share {$c['name']}"];
                    $parts[] = ['kind' => $c['kind'], 'name' => $c['name'], 'cost' => null];
                    continue;
                }
                $cost = ($cost / $upc) * $loss;
            } elseif ($c['kind'] !== 'labour') {
                $cost *= $loss;
            }
            $parts[] = ['kind' => $c['kind'], 'name' => $c['name'], 'cost' => self::round($cost, 4), 'price_date' => self::dateKey($line['price']['valid_from'] ?? null)];
            $total += $cost;
        }
        if (! array_filter($lines, fn ($l) => $l['component']['kind'] === 'container')) {
            $flags[] = ['code' => 'no_container', 'message' => 'Pack format has no container (jar / pouch)', 'level' => 'info'];
        }
        $blocking = array_filter($flags, fn ($f) => $f['code'] !== 'no_container');

        return ['total' => $blocking ? null : self::round($total, 4), 'parts' => $parts, 'flags' => $flags];
    }

    /**
     * Unit cost of one variant (ex GST): material plus pack.
     *
     * @param  array  $material  name, fill_unit, density_kg_per_l, fill_loss_pct
     * @param  array  $materialCost  result of materialCostPerKg
     * @param  array  $pack  result of packCost
     */
    public static function unitCost(array $material, mixed $fillQty, array $materialCost, array $pack, mixed $asOf, int|float $staleDays = 90): array
    {
        $flags = $pack['flags'];
        $kg = self::materialKgPerPack($material, $fillQty);
        if ($kg === null) {
            $flags[] = ['code' => 'missing_density', 'message' => "Density missing for {$material['name']}"];
        }
        if ($materialCost['per_kg'] === null) {
            $flags[] = ['code' => 'missing_material_cost', 'message' => "No receipt or estimate for {$material['name']}"];
        } elseif ($materialCost['basis'] !== 'receipt') {
            $flags[] = ['code' => 'estimated_material_cost', 'message' => "{$material['name']} cost is a {$materialCost['basis']}, not a receipt", 'level' => 'info'];
        }
        if (! empty($materialCost['date']) && $staleDays > 0) {
            $age = (strtotime(self::dateKey($asOf).' 00:00:00 UTC') - strtotime($materialCost['date'].' 00:00:00 UTC')) / 86400;
            if ($age > $staleDays) {
                $flags[] = ['code' => 'stale_material_cost', 'message' => "{$material['name']} cost is ".(int) floor($age + 0.5).' days old'];
            }
        }
        $fillLoss = 1 + (self::num($material['fill_loss_pct'] ?? null) ?? 0) / 100;
        $materialPart = $kg !== null && $materialCost['per_kg'] !== null ? $kg * $materialCost['per_kg'] * $fillLoss : null;
        $total = $materialPart !== null && $pack['total'] !== null ? $materialPart + $pack['total'] : null;

        return [
            'kg_per_pack' => self::round($kg, 6), 'material' => self::round($materialPart, 4), 'pack' => $pack['total'],
            'pack_parts' => $pack['parts'], 'total' => self::round($total, 4), 'flags' => $flags,
        ];
    }

    // ------------------------------------------------------------------ commercial terms

    /**
     * Resolve channel terms for (customer type, account, variant) on $asOf. Scopes from general to specific:
     * type, type+variant, type+account, type+account+variant. In each scope the effective row is taken, then fields are
     * merged so a more specific scope overrides only the fields it sets (margin basis and value travel together).
     *
     * @param  array  $who  customer_type, account_id?, variant_id?
     * @return array{margin: ?array, extra_deduction_pct: ?float, credit_days: ?float, listing_fee_per_unit: ?float, sources: array}
     */
    public static function resolveTerms(array $rows, array $who, mixed $asOf): array
    {
        $type = $who['customer_type'];
        $account = $who['account_id'] ?? null;
        $variant = $who['variant_id'] ?? null;
        $inType = array_values(array_filter($rows, fn ($r) => $r['customer_type'] === $type));
        $scopes = [
            ['type', fn ($r) => empty($r['account_id']) && empty($r['variant_id'])],
            ['type+variant', fn ($r) => empty($r['account_id']) && $variant && ($r['variant_id'] ?? null) === $variant],
            ['type+account', fn ($r) => $account && ($r['account_id'] ?? null) === $account && empty($r['variant_id'])],
            ['type+account+variant', fn ($r) => $account && $variant && ($r['account_id'] ?? null) === $account && ($r['variant_id'] ?? null) === $variant],
        ];
        $resolved = ['margin' => null, 'extra_deduction_pct' => null, 'credit_days' => null, 'listing_fee_per_unit' => null, 'sources' => []];
        foreach ($scopes as [$key, $match]) {
            $row = self::effectiveRow(array_values(array_filter($inType, $match)), $asOf);
            if ($row === null) {
                continue;
            }
            $values = [
                'margin' => ! empty($row['margin_basis']) ? ['basis' => $row['margin_basis'], 'value' => (float) $row['margin_value']] : null,
                'extra_deduction_pct' => self::num($row['extra_deduction_pct'] ?? null),
                'credit_days' => self::num($row['credit_days'] ?? null),
                'listing_fee_per_unit' => self::num($row['listing_fee_per_unit'] ?? null),
            ];
            foreach ($values as $field => $value) {
                if ($value !== null) {
                    $resolved[$field] = $value;
                    $resolved['sources'][$field] = ['scope' => $key, 'id' => $row['id'], 'valid_from' => self::dateKey($row['valid_from'])];
                }
            }
        }

        return $resolved;
    }

    /** Outbound freight per carton: type+account, then type, then all customers (most specific scope with a live rate). */
    public static function resolveFreight(array $rows, array $who, mixed $asOf): ?array
    {
        $type = $who['customer_type'] ?? null;
        $account = $who['account_id'] ?? null;
        $scopes = [
            fn ($r) => $account && ($r['customer_type'] ?? null) === $type && ($r['account_id'] ?? null) === $account,
            fn ($r) => ($r['customer_type'] ?? null) === $type && empty($r['account_id']),
            fn ($r) => empty($r['customer_type']) && empty($r['account_id']),
        ];
        foreach ($scopes as $match) {
            $row = self::effectiveRow(array_values(array_filter($rows, $match)), $asOf);
            if ($row !== null) {
                return ['per_carton' => (float) $row['cost_per_carton'], 'id' => $row['id'], 'valid_from' => self::dateKey($row['valid_from'])];
            }
        }

        return null;
    }

    // ------------------------------------------------------------------ channel economics

    /** The channel's buy price (GST-inclusive) from MRP and the margin policy. Consumers pay MRP. */
    public static function buyPriceIncl(float $mrp, ?array $margin): float
    {
        if (! $margin) {
            return $mrp;
        }
        if ($margin['basis'] === 'pct_off_mrp') {
            return $mrp * (1 - $margin['value'] / 100);
        }
        if ($margin['basis'] === 'fixed_rs_off_mrp') {
            return $mrp - $margin['value'];
        }
        throw new \InvalidArgumentException("Unknown margin basis {$margin['basis']}");
    }

    /**
     * Full per-unit economics of selling one variant to one channel.
     *
     * @param  array  $p  mrp, gst_rate (percent), unit_cost (ex GST, ?float), terms (resolveTerms), freight (resolveFreight|null),
     *                    units_per_carton, cost_of_credit_pct (annual percent), target_pct (target contribution percent of net revenue), is_consumer
     */
    public static function channelEconomics(array $p): array
    {
        $flags = [];
        $mrp = self::num($p['mrp'] ?? null);
        $gst = self::num($p['gst_rate'] ?? null);
        if (! ($mrp > 0)) {
            $flags[] = ['code' => 'missing_mrp', 'message' => 'No MRP (no approved price and no reference MRP)'];
        }
        if ($gst === null || $gst < 0) {
            $flags[] = ['code' => 'missing_gst_rate', 'message' => 'No GST rate on the product'];
        }
        $terms = $p['terms'] ?? [];
        $isConsumer = ! empty($p['is_consumer']);
        if (! $isConsumer && empty($terms['margin'])) {
            $flags[] = ['code' => 'missing_terms', 'message' => 'No margin policy for this channel'];
        }
        $deductionPct = $terms['extra_deduction_pct'] ?? 0;
        $creditPct = (($terms['credit_days'] ?? 0) / 365) * ($p['cost_of_credit_pct'] ?? 0);
        $listing = $terms['listing_fee_per_unit'] ?? 0;
        $freightUnit = 0.0;
        if (! empty($p['freight'])) {
            $upc = self::num($p['units_per_carton'] ?? null);
            if ($upc > 0) {
                $freightUnit = $p['freight']['per_carton'] / $upc;
            } else {
                $flags[] = ['code' => 'missing_units_per_carton', 'message' => 'Freight is per carton but the pack format has no units per carton'];
            }
        }
        $unitCost = $p['unit_cost'] ?? null;
        $result = [
            'mrp' => $mrp, 'gst_rate' => $gst, 'margin' => $terms['margin'] ?? null, 'buy_price_incl' => null, 'net_revenue' => null,
            'deductions' => null, 'credit_cost' => null, 'freight' => self::round($freightUnit, 4), 'listing_fee' => self::round($listing, 4),
            'unit_cost' => $unitCost, 'contribution' => null, 'contribution_pct' => null, 'min_viable_mrp' => null, 'flags' => [],
        ];
        $targetPct = $p['target_pct'] ?? 0;
        if ($mrp > 0 && $gst !== null && $gst >= 0 && ($isConsumer || ! empty($terms['margin']))) {
            $buy = self::buyPriceIncl($mrp, $isConsumer ? null : $terms['margin']);
            $net = $buy / (1 + $gst / 100);
            $result['buy_price_incl'] = self::round($buy, 2);
            $result['net_revenue'] = self::round($net, 4);
            $result['deductions'] = self::round(($net * $deductionPct) / 100, 4);
            $result['credit_cost'] = self::round(($net * $creditPct) / 100, 4);
            if ($buy <= 0) {
                $flags[] = ['code' => 'margin_exceeds_mrp', 'message' => 'The channel margin is larger than the MRP'];
            }
            if ($unitCost !== null) {
                $contribution = $net - $result['deductions'] - $result['credit_cost'] - $freightUnit - $listing - $unitCost;
                $result['contribution'] = self::round($contribution, 4);
                $result['contribution_pct'] = $net > 0 ? self::round(($contribution / $net) * 100, 2) : null;
                $result['min_viable_mrp'] = self::minViableMrp(
                    unitCost: $unitCost, gstRate: $gst, margin: $isConsumer ? null : $terms['margin'], deductionPct: $deductionPct,
                    creditPct: $creditPct, freightUnit: $freightUnit, listing: $listing, targetPct: $targetPct,
                );
                if ($contribution < 0) {
                    $flags[] = ['code' => 'loss', 'message' => 'Loss-making at this MRP'];
                } elseif ($result['contribution_pct'] !== null && $result['contribution_pct'] < $targetPct) {
                    $flags[] = ['code' => 'below_target', 'message' => "Below the {$targetPct}% target contribution"];
                }
                if ($result['min_viable_mrp'] !== null && $result['min_viable_mrp'] > $mrp) {
                    $flags[] = ['code' => 'mrp_change_needed', 'message' => "MRP must be at least ₹{$result['min_viable_mrp']} for this channel"];
                }
                if ($result['min_viable_mrp'] === null) {
                    $flags[] = ['code' => 'not_viable', 'message' => 'No MRP can reach the target with these terms'];
                }
            }
        }
        $result['flags'] = $flags;

        return $result;
    }

    /**
     * Smallest whole-rupee MRP at which the channel reaches the target contribution percent of net revenue.
     *   net = buy / (1 + g);  need net x (1 - d - c - t) >= unitCost + freight + listing
     *   pct basis:   MRP >= K (1 + g) / ((1 - p)(1 - d - c - t))
     *   fixed basis: MRP >= F + K (1 + g) / (1 - d - c - t)
     * Returns null when the terms make it impossible (d + c + t at 100 percent or more, or p at 100 percent or more).
     */
    public static function minViableMrp(float $unitCost, float $gstRate, ?array $margin, float $deductionPct = 0, float $creditPct = 0, float $freightUnit = 0, float $listing = 0, float $targetPct = 0): ?int
    {
        $keep = 1 - ($deductionPct + $creditPct + $targetPct) / 100;
        if ($keep <= 0) {
            return null;
        }
        $k = ($unitCost + $freightUnit + $listing) * (1 + $gstRate / 100);
        if (! $margin) {
            $mrp = $k / $keep;
        } elseif ($margin['basis'] === 'pct_off_mrp') {
            $share = 1 - $margin['value'] / 100;
            if ($share <= 0) {
                return null;
            }
            $mrp = $k / ($share * $keep);
        } else {
            $mrp = $margin['value'] + $k / $keep;
        }

        return (int) ceil($mrp - 1e-9);
    }
}
