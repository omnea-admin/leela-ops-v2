<?php

namespace Leela\Ops\Gst;

/**
 * The GST (GSTR-1) computation, ported from leela-ops app/services/gst/compute.js and business-period.js.
 *
 * One implementation, used by the open-period report, the period lock (the snapshot is exactly lines() of the
 * orders read at lock time) and the totals stored with a lock. Pure: no database, no clock.
 *
 * Rounding matches the Node version exactly: round2(x) = Math.round((x + EPSILON) * 100) / 100, with JavaScript's
 * Math.round (half towards +infinity), not PHP's round().
 *
 * Do not change the tax behaviour without bumping FORMULA_VERSION: every snapshot line records the version that
 * produced it.
 *
 * Order shape (what a GstOrderSource returns):
 *   id (leela_orders.id), name, created_at (ISO-8601 instant), taxes_included (bool), total (the order total),
 *   place_of_supply (?string, an override such as "37 - Andhra Pradesh"), shipping_province (?string),
 *   customer: ?{id, name, gstin, default_province},
 *   lines: [{id (leela_order_lines.id), name, quantity, gross (the discounted line total), product: ?{id, title, hsn, gst_rate, gst_treatment}}]
 * gst_rate is the rate as text or number; '' or null means "not set".
 */
final class GstCalculator
{
    public const FORMULA_VERSION = 'leela-gst-v1';

    /** Leela's principal GST registration state. Change only if this is used for another registration. */
    public const SELLER_STATE_CODE = '37';

    public const TIME_ZONE = 'Asia/Kolkata';

    /** Recorded on every lock (totals.periodRule), so a snapshot says which month rule it used. */
    public const PERIOD_RULE = 'calendar-month:Asia/Kolkata';

    public const STATE_CODE_BY_PROVINCE = [
        'Jammu and Kashmir' => '01', 'Jammu & Kashmir' => '01', 'Himachal Pradesh' => '02', 'Punjab' => '03', 'Chandigarh' => '04',
        'Uttarakhand' => '05', 'Haryana' => '06', 'Delhi' => '07', 'Rajasthan' => '08', 'Uttar Pradesh' => '09', 'Bihar' => '10',
        'Sikkim' => '11', 'Arunachal Pradesh' => '12', 'Nagaland' => '13', 'Manipur' => '14', 'Mizoram' => '15', 'Tripura' => '16',
        'Meghalaya' => '17', 'Assam' => '18', 'West Bengal' => '19', 'Jharkhand' => '20', 'Odisha' => '21', 'Chhattisgarh' => '22',
        'Madhya Pradesh' => '23', 'Gujarat' => '24', 'Dadra and Nagar Haveli and Daman and Diu' => '26', 'Maharashtra' => '27',
        'Karnataka' => '29', 'Goa' => '30', 'Lakshadweep' => '31', 'Kerala' => '32', 'Tamil Nadu' => '33', 'Puducherry' => '34',
        'Andaman and Nicobar Islands' => '35', 'Telangana' => '36', 'Andhra Pradesh' => '37', 'Ladakh' => '38',
    ];

    public const STATE_NAME_BY_CODE = [
        '01' => 'Jammu & Kashmir', '02' => 'Himachal Pradesh', '03' => 'Punjab', '04' => 'Chandigarh', '05' => 'Uttarakhand',
        '06' => 'Haryana', '07' => 'Delhi', '08' => 'Rajasthan', '09' => 'Uttar Pradesh', '10' => 'Bihar', '11' => 'Sikkim',
        '12' => 'Arunachal Pradesh', '13' => 'Nagaland', '14' => 'Manipur', '15' => 'Mizoram', '16' => 'Tripura', '17' => 'Meghalaya',
        '18' => 'Assam', '19' => 'West Bengal', '20' => 'Jharkhand', '21' => 'Odisha', '22' => 'Chhattisgarh', '23' => 'Madhya Pradesh',
        '24' => 'Gujarat', '26' => 'Dadra and Nagar Haveli and Daman & Diu', '27' => 'Maharashtra', '29' => 'Karnataka', '30' => 'Goa',
        '31' => 'Lakshadweep', '32' => 'Kerala', '33' => 'Tamil Nadu', '34' => 'Puducherry', '35' => 'Andaman and Nicobar Islands',
        '36' => 'Telangana', '37' => 'Andhra Pradesh', '38' => 'Ladakh', '97' => 'Other Territory',
    ];

    private const NON_TAXABLE = ['exempt', 'nil-rated', 'non-gst'];

    // ------------------------------------------------------------------ numbers

    /** JavaScript Math.round: half towards +infinity. */
    public static function jsRound(float $value): float
    {
        return floor($value + 0.5);
    }

    public static function round2(mixed $value): float
    {
        return self::jsRound((((float) ($value ?: 0)) + PHP_FLOAT_EPSILON) * 100) / 100 + 0.0;
    }

    public static function toPaise(mixed $value): int
    {
        return (int) self::jsRound(((float) $value) * 100);
    }

    /** Exact decimal text of an integer paise amount ("-12.05"). */
    public static function paiseText(int $paise): string
    {
        $abs = abs($paise);

        return ($paise < 0 ? '-' : '').intdiv($abs, 100).'.'.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    // ------------------------------------------------------------------ periods (Asia/Kolkata calendar months)

    public static function isValidPeriod(mixed $period): bool
    {
        return is_string($period) && preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/', $period) === 1;
    }

    /** The GST period (YYYY-MM, Asia/Kolkata) of an instant. */
    public static function periodOf(string|\DateTimeInterface $instant): string
    {
        return self::kolkata($instant)->format('Y-m');
    }

    /** The calendar day (YYYY-MM-DD, Asia/Kolkata) of an instant: the invoice date. */
    public static function businessDayOf(string|\DateTimeInterface $instant): string
    {
        return self::kolkata($instant)->format('Y-m-d');
    }

    /** UTC instants bounding a period: start inclusive, end exclusive. */
    public static function periodBounds(string $period): array
    {
        if (! self::isValidPeriod($period)) {
            throw new \InvalidArgumentException("Invalid GST period \"$period\" (expected YYYY-MM).");
        }
        $zone = new \DateTimeZone(self::TIME_ZONE);
        $start = new \DateTimeImmutable($period.'-01 00:00:00', $zone);
        $utc = new \DateTimeZone('UTC');

        return ['start' => $start->setTimezone($utc), 'end' => $start->modify('+1 month')->setTimezone($utc)];
    }

    /** True once the whole period has passed in Asia/Kolkata (only then can it be locked). */
    public static function periodHasEnded(string $period, \DateTimeInterface $now): bool
    {
        return self::periodBounds($period)['end'] <= $now;
    }

    private static function kolkata(string|\DateTimeInterface $instant): \DateTimeImmutable
    {
        try {
            $date = is_string($instant) ? new \DateTimeImmutable($instant) : \DateTimeImmutable::createFromInterface($instant);
        } catch (\Exception $error) {
            throw new \InvalidArgumentException("Not an instant: $instant", 0, $error);
        }

        return $date->setTimezone(new \DateTimeZone(self::TIME_ZONE));
    }

    /** A UTC instant with milliseconds ("2026-11-03T10:15:00.000Z"), the form a snapshot stores and returns. */
    public static function canonicalInstant(string|\DateTimeInterface $instant): string
    {
        return self::kolkata($instant)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    // ------------------------------------------------------------------ tax of one line

    public static function normalizeTreatment(mixed $value): string
    {
        return str_replace('_', '-', strtolower(trim((string) $value)));
    }

    public static function stateCodeFromPos(mixed $value): string
    {
        return preg_match('/^(\d{2})\b/', trim((string) $value), $m) ? $m[1] : '';
    }

    /** @return array{code: string, label: string, source: string} */
    public static function placeOfSupply(array $order): array
    {
        $override = (string) ($order['place_of_supply'] ?? '');
        if (($code = self::stateCodeFromPos($override)) !== '') {
            return ['code' => $code, 'label' => $override, 'source' => 'Order override'];
        }
        foreach ([[$order['shipping_province'] ?? null, 'Shipping address'], [$order['customer']['default_province'] ?? null, 'Customer default address']] as [$province, $source]) {
            $code = self::STATE_CODE_BY_PROVINCE[(string) $province] ?? '';
            if ($code !== '') {
                return ['code' => $code, 'label' => $code.' - '.(self::STATE_NAME_BY_CODE[$code] ?? (string) $province), 'source' => $source];
            }
        }

        return ['code' => '', 'label' => '—', 'source' => 'Unknown'];
    }

    /** @return array{taxableValue: float, totalTax: float, igst: float, cgst: float, sgst: float} */
    public static function lineTax(float $gross, mixed $rate, bool $taxesIncluded, mixed $treatment, string $posCode): array
    {
        $kind = self::normalizeTreatment($treatment);
        $numericRate = self::jsNumber($rate);
        if ($kind !== 'taxable' || ! is_finite($numericRate)) {
            // exempt, nil-rated, non-gst, zero-rated, and anything unknown: no tax.
            return ['taxableValue' => self::round2($gross), 'totalTax' => 0.0, 'igst' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0];
        }
        if ($taxesIncluded && $numericRate > 0) {
            $taxable = $gross / (1 + $numericRate / 100);
            $tax = $gross - $taxable;
        } else {
            $taxable = $gross;
            $tax = ($taxable * $numericRate) / 100;
        }
        $taxable = self::round2($taxable);
        $tax = self::round2($tax);
        if ($posCode !== '' && $posCode !== self::SELLER_STATE_CODE) {
            return ['taxableValue' => $taxable, 'totalTax' => $tax, 'igst' => $tax, 'cgst' => 0.0, 'sgst' => 0.0];
        }
        $half = self::round2($tax / 2);

        return ['taxableValue' => $taxable, 'totalTax' => $tax, 'igst' => 0.0, 'cgst' => $half, 'sgst' => self::round2($tax - $half)];
    }

    /** JavaScript Number(): '' and null are 0, non-numeric text is NAN. */
    private static function jsNumber(mixed $value): float
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return 0.0;
        }
        if (is_bool($value)) {
            return $value ? 1.0 : 0.0;
        }

        return is_numeric(is_string($value) ? trim($value) : $value) ? (float) (is_string($value) ? trim($value) : $value) : NAN;
    }

    // ------------------------------------------------------------------ invoice lines of a period

    /** One line per order line item, in order and line order. */
    public static function lines(iterable $orders): array
    {
        $lines = [];
        foreach ($orders as $order) {
            $gstin = trim((string) ($order['customer']['gstin'] ?? ''));
            $pos = self::placeOfSupply($order);
            $taxesIncluded = (bool) ($order['taxes_included'] ?? false);
            foreach ($order['lines'] ?? [] as $item) {
                $product = $item['product'] ?? null;
                $rawRate = $product['gst_rate'] ?? '';
                $rawRate = $rawRate === null ? '' : (is_string($rawRate) ? $rawRate : (string) $rawRate);
                $treatment = (string) ($product['gst_treatment'] ?? '');
                $gross = (float) ($item['gross'] ?? 0);
                $tax = self::lineTax($gross, $rawRate, $taxesIncluded, $treatment, $pos['code']);
                $lines[] = [
                    'orderId' => (string) $order['id'],
                    'invoiceNo' => (string) $order['name'],
                    'orderCreatedAt' => self::canonicalInstant($order['created_at']),
                    'customerId' => isset($order['customer']['id']) ? (string) $order['customer']['id'] : null,
                    'customerName' => (string) (($order['customer']['name'] ?? '') ?: 'Guest'),
                    'gstin' => $gstin,
                    'isB2B' => $gstin !== '',
                    'invoiceValue' => (float) ($order['total'] ?? 0),
                    'placeOfSupply' => $pos['label'],
                    'posCode' => $pos['code'],
                    'posSource' => $pos['source'],
                    'lineId' => (string) $item['id'],
                    'productId' => isset($product['id']) ? (string) $product['id'] : null,
                    'productTitle' => (string) (($product['title'] ?? '') ?: (($item['name'] ?? '') ?: '—')),
                    'quantity' => (float) ($item['quantity'] ?? 0),
                    'hsn' => (string) ($product['hsn'] ?? ''),
                    'gstRate' => $rawRate === '' ? '' : self::jsNumber($rawRate),
                    'gstRateRaw' => $rawRate === '' ? null : $rawRate,
                    'gstTreatment' => $treatment,
                    'taxesIncluded' => $taxesIncluded,
                    'gross' => self::round2($gross),
                    'taxableValue' => $tax['taxableValue'],
                    'igst' => $tax['igst'],
                    'cgst' => $tax['cgst'],
                    'sgst' => $tax['sgst'],
                    'totalTax' => $tax['totalTax'],
                ];
            }
        }

        return $lines;
    }

    // ------------------------------------------------------------------ report sections

    /** 4A/4B B2B rows: lines grouped per order + GSTIN + rate + place of supply. */
    public static function b2bRows(array $lines): array
    {
        $grouped = [];
        foreach ($lines as $line) {
            if (! $line['isB2B']) {
                continue;
            }
            $key = implode('|', [$line['orderId'], $line['gstin'], self::rateText($line['gstRate']), $line['posCode']]);
            $grouped[$key] ??= [
                'gstin' => $line['gstin'], 'customerName' => $line['customerName'], 'invoiceNo' => $line['invoiceNo'],
                'orderCreatedAt' => $line['orderCreatedAt'], 'invoiceValue' => $line['invoiceValue'], 'placeOfSupply' => $line['placeOfSupply'],
                'gstRate' => $line['gstRate'], 'orderId' => $line['orderId'], 'taxableValue' => 0.0, 'igst' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0,
            ];
            foreach (['taxableValue', 'igst', 'cgst', 'sgst'] as $k) {
                $grouped[$key][$k] += $line[$k];
            }
        }

        return array_values(array_map(function (array $row) {
            foreach (['taxableValue', 'igst', 'cgst', 'sgst'] as $k) {
                $row[$k] = self::round2($row[$k]);
            }

            return $row;
        }, $grouped));
    }

    /** 7 B2C (Others): unregistered, taxable lines. */
    public static function b2cOthersLines(array $lines): array
    {
        return array_values(array_filter($lines, fn ($l) => ! $l['isB2B'] && self::normalizeTreatment($l['gstTreatment']) === 'taxable'));
    }

    /** 8A-8D: nil-rated / exempt / non-GST lines. */
    public static function nilExemptLines(array $lines): array
    {
        return array_values(array_filter($lines, fn ($l) => in_array(self::normalizeTreatment($l['gstTreatment']), self::NON_TAXABLE, true)));
    }

    /** 12 HSN-wise summary rows, sorted by HSN (natural order). */
    public static function hsnSummaryRows(array $lines): array
    {
        $map = [];
        foreach ($lines as $line) {
            $hsn = $line['hsn'] !== '' ? $line['hsn'] : 'UNDEFINED';
            $key = implode('|', [$hsn, $line['gstRate'] === '' ? 'UNDEFINED' : self::rateText($line['gstRate']), self::normalizeTreatment($line['gstTreatment']) ?: 'undefined']);
            $map[$key] ??= ['hsn' => $hsn, 'gstRate' => $line['gstRate'], 'treatment' => $line['gstTreatment'] !== '' ? $line['gstTreatment'] : 'UNDEFINED',
                'quantity' => 0.0, 'taxableValue' => 0.0, 'igst' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0, 'totalValue' => 0.0];
            $map[$key]['quantity'] += $line['quantity'];
            foreach (['taxableValue', 'igst', 'cgst', 'sgst'] as $k) {
                $map[$key][$k] += $line[$k];
            }
            $map[$key]['totalValue'] += $line['gross'];
        }
        $rows = array_values($map);
        usort($rows, fn ($a, $b) => strnatcasecmp((string) $a['hsn'], (string) $b['hsn']));

        return $rows;
    }

    // ------------------------------------------------------------------ period totals

    /**
     * The totals a locked period stores. Always derived from the exact lines being snapshotted. Money is exact
     * decimal text.
     */
    public static function periodTotals(array $lines, int $orderCount, string $formulaVersion = self::FORMULA_VERSION): array
    {
        if ($orderCount < 0) {
            throw new \InvalidArgumentException('orderCount must be 0 or more.');
        }
        $b2b = self::b2bRows($lines);
        $b2c = self::b2cOthersLines($lines);
        $nil = self::nilExemptLines($lines);

        return [
            'formulaVersion' => $formulaVersion,
            'orderCount' => $orderCount,
            'invoiceCount' => count(array_unique(array_column($lines, 'orderId'))),
            'lineCount' => count($lines),
            'b2bLineCount' => count(array_filter($lines, fn ($l) => $l['isB2B'])),
            'b2cLineCount' => count(array_filter($lines, fn ($l) => ! $l['isB2B'])),
            'overall' => [
                'gross' => self::sumText($lines, 'gross'), 'taxableValue' => self::sumText($lines, 'taxableValue'), 'igst' => self::sumText($lines, 'igst'),
                'cgst' => self::sumText($lines, 'cgst'), 'sgst' => self::sumText($lines, 'sgst'), 'totalTax' => self::sumText($lines, 'totalTax'),
            ],
            'sections' => [
                'b2b' => ['rows' => count($b2b)] + self::cardTotals($b2b),
                'b2cOthers' => ['rows' => count($b2c)] + self::cardTotals($b2c),
                'nilExempt' => ['rows' => count($nil), 'supplyValue' => self::sumText($nil, 'gross')],
                'hsnSummary' => array_map(fn ($row) => [
                    'hsn' => $row['hsn'], 'gstRate' => self::rateText($row['gstRate']), 'treatment' => $row['treatment'],
                    'quantity' => self::plainNumber($row['quantity']),
                    'totalValue' => self::paiseText(self::toPaise(self::round2($row['totalValue']))),
                    'taxableValue' => self::paiseText(self::toPaise(self::round2($row['taxableValue']))),
                    'igst' => self::paiseText(self::toPaise(self::round2($row['igst']))),
                    'cgst' => self::paiseText(self::toPaise(self::round2($row['cgst']))),
                    'sgst' => self::paiseText(self::toPaise(self::round2($row['sgst']))),
                ], self::hsnSummaryRows($lines)),
            ],
        ];
    }

    private static function sumText(array $items, string $key): string
    {
        return self::paiseText(array_sum(array_map(fn ($i) => self::toPaise($i[$key]), $items)));
    }

    private static function cardTotals(array $items): array
    {
        return [
            'invoices' => count(array_unique(array_column($items, 'orderId'))),
            'taxableValue' => self::sumText($items, 'taxableValue'), 'igst' => self::sumText($items, 'igst'),
            'cgst' => self::sumText($items, 'cgst'), 'sgst' => self::sumText($items, 'sgst'),
        ];
    }

    /** A rate as JavaScript String() would print it ('' when not set). */
    public static function rateText(mixed $rate): string
    {
        if ($rate === '') {
            return '';
        }
        if (is_float($rate) && is_nan($rate)) {
            return 'NaN';
        }

        return (string) self::plainNumber($rate);
    }

    private static function plainNumber(mixed $n): int|float
    {
        $f = (float) $n;

        return floor($f) === $f && abs($f) < 1e15 ? (int) $f : $f;
    }
}
