<?php

namespace Leela\Ops\Gst;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Leela\Support\Audit;
use Leela\Support\Clock;

/**
 * GST period lock and invoice-line snapshots. Port of leela-ops app/services/gst/periods.server.js.
 *
 *   open period   -> the report is computed live from the orders (GstOrderSource + GstCalculator).
 *   lock()        -> read the period's orders (outside any transaction), compute with the same calculator, build the
 *                    complete snapshot and totals in memory, then one transaction re-checks that the period is still
 *                    open and writes every line, the totals, the lock details and the audit row.
 *   locked period -> rendered only from leela_gst_periods + leela_gst_invoice_lines; the orders are not read.
 *   unlock()      -> GST admins only, reason required; the whole snapshot is archived in audit_log (action
 *                    "unlock") and the period is live again.
 *
 * Changes from the Node version: no Shopify rollout flag (gst.period_lock_enabled) and no staff table. Whether a
 * user may unlock is decided by the $isGstAdmin callback the host app passes in (omnea-api roles); without one,
 * nobody can unlock.
 */
final class GstPeriodService
{
    private const INSERT_CHUNK = 500;

    /** @param  (\Closure(string): bool)|null  $isGstAdmin */
    public function __construct(private ConnectionInterface $db, private ?\Closure $isGstAdmin = null) {}

    public function period(string $period): ?array
    {
        $row = $this->db->table('leela_gst_periods')->where('period', $period)->first();

        return $row ? $this->decodePeriod((array) $row) : null;
    }

    public function isGstAdmin(string $actor): bool
    {
        return trim($actor) !== '' && $this->isGstAdmin !== null && ($this->isGstAdmin)($actor) === true;
    }

    /**
     * The report of a period: the snapshot when it is locked (the orders are not read), else live.
     *
     * @return array{source: string, period: string, periodRow: ?array, lines: array, orderCount: int, integrity?: array}
     */
    public function report(string $period, GstOrderSource $orders): array
    {
        $this->assertPeriod($period);
        $row = $this->period($period);
        if ($row && $row['status'] !== 'open') {
            $lines = $this->snapshotLines($row['id']);

            return ['source' => 'snapshot', 'period' => $period, 'periodRow' => $row, 'lines' => $lines,
                'orderCount' => (int) ($row['totals']['orderCount'] ?? 0), 'integrity' => $this->verifySnapshot($row, $lines)];
        }
        [$lines, $orderCount] = $this->compute($period, $orders);

        return ['source' => 'live', 'period' => $period, 'periodRow' => $row, 'lines' => $lines, 'orderCount' => $orderCount];
    }

    /** What the GST screen needs to show the period's state and the actions this user may take. */
    public function screenState(string $period, string $actor, ?\DateTimeImmutable $now = null): array
    {
        $this->assertPeriod($period);
        $row = $this->period($period);
        $status = $row['status'] ?? 'open';
        $ended = GstCalculator::periodHasEnded($period, $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')));

        return [
            'period' => $period, 'status' => $status, 'lockedAt' => $row['locked_at'] ?? null, 'lockedBy' => $row['locked_by'] ?? null,
            'formulaVersion' => $row['totals']['formulaVersion'] ?? null,
            'periodRule' => $row && $status !== 'open' ? ($row['totals']['periodRule'] ?? GstCalculator::PERIOD_RULE) : GstCalculator::PERIOD_RULE,
            'lineCount' => $row['totals']['lineCount'] ?? null, 'periodEnded' => $ended,
            'canLock' => $status === 'open' && $ended && trim($actor) !== '',
            'canUnlock' => $status === 'locked' && $this->isGstAdmin($actor),
        ];
    }

    /**
     * Lock a period: snapshot the live computation. Idempotent: a locked period is returned unchanged
     * (status already_locked), never rebuilt. $expectedHash is the hash of the report the user reviewed: the lock
     * freezes exactly that, or nothing.
     *
     * @return array{status: string, period: array, lineCount?: int}
     */
    public function lock(string $actor, string $period, GstOrderSource $orders, ?string $expectedHash = null, ?string $note = null, ?string $requestId = null, ?\DateTimeImmutable $now = null): array
    {
        $this->assertPeriod($period);
        if (trim($actor) === '') {
            throw new GstPeriodError('Locking needs a signed-in user.', 'gst_period_actor');
        }
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        if (! GstCalculator::periodHasEnded($period, $now)) {
            throw new GstPeriodError("$period has not ended yet. A period can be locked only after its last day, so that no later order is left out of the frozen report.", 'gst_period_not_ended');
        }
        $existing = $this->period($period);
        if ($existing && $existing['status'] !== 'open') {
            return ['status' => 'already_locked', 'period' => $existing];
        }

        // 1. Read the orders, never inside a database transaction. 2. Compute the complete snapshot in memory.
        try {
            [$lines, $orderCount] = $this->compute($period, $orders);
        } catch (GstPeriodError $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new GstPeriodError("Could not read or compute $period ({$error->getMessage()}). Nothing was locked; the period is still open.", 'gst_period_compute', $error);
        }
        $computedAt = Clock::now();
        $hash = self::snapshotHash($lines);
        if ($expectedHash !== null && $expectedHash !== $hash) {
            throw new GstPeriodError("The orders of $period changed since this page was loaded. Nothing was locked; review the refreshed report and lock again.", 'gst_period_changed');
        }
        $totals = GstCalculator::periodTotals($lines, $orderCount) + ['periodRule' => GstCalculator::PERIOD_RULE, 'snapshotSha256' => $hash, 'computedAt' => $computedAt];
        $rows = [];
        foreach ($lines as $position => $line) {
            $rows[] = $this->toSnapshotRow($line, $position, $computedAt);
        }

        // 3. One transaction: re-check, write everything, audit.
        return $this->databaseStep("$period could not be locked", 'Nothing was locked; the period is still open.', fn () => $this->db->transaction(function () use ($actor, $period, $rows, $totals, $note, $requestId) {
            $now = Clock::now();
            $this->db->statement("INSERT IGNORE INTO leela_gst_periods (id, period, status, created_at, updated_at) VALUES (?, ?, 'open', ?, ?)", [(string) Str::uuid(), $period, $now, $now]);
            $current = (array) $this->db->table('leela_gst_periods')->where('period', $period)->lockForUpdate()->first();
            if ($current['status'] !== 'open') {
                return ['status' => 'already_locked', 'period' => $this->period($period)];
            }
            $stray = $this->db->table('leela_gst_invoice_lines')->where('period_id', $current['id'])->count();
            if ($stray > 0) {
                throw new GstPeriodError("GST period $period is open but holds $stray snapshot lines; refusing to lock over them.", 'gst_period_stray_lines');
            }
            foreach (array_chunk($rows, self::INSERT_CHUNK) as $chunk) {
                $this->db->table('leela_gst_invoice_lines')->insert(array_map(fn ($r) => $r + ['id' => (string) Str::uuid(), 'period_id' => $current['id']], $chunk));
            }
            $this->db->table('leela_gst_periods')->where('id', $current['id'])->update([
                'status' => 'locked', 'locked_at' => $now, 'locked_by' => $actor, 'updated_at' => $now,
                'totals' => json_encode($totals, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            ]);
            Audit::write($this->db, $actor, 'leela_gst_periods', $current['id'], 'lock', ['period' => $period, 'status' => 'open'], [
                'period' => $period, 'status' => 'locked', 'locked_at' => $now, 'locked_by' => $actor, 'formulaVersion' => $totals['formulaVersion'],
                'periodRule' => $totals['periodRule'], 'orderCount' => $totals['orderCount'], 'lineCount' => $totals['lineCount'],
                'overall' => $totals['overall'], 'snapshotSha256' => $totals['snapshotSha256'],
            ], $note, $requestId);

            return ['status' => 'locked', 'period' => $this->period($period), 'lineCount' => count($rows)];
        }));
    }

    /**
     * Unlock a locked period (GST admins only; reason required). The complete snapshot is archived in the audit_log
     * row of the unlock, then the lines are removed and the period is open (rendered live) again.
     * $expectedLockedAt is the lock time the user saw: a period locked again since then is refused.
     *
     * @return array{status: string, period: ?array, archivedLines?: int}
     */
    public function unlock(string $actor, string $period, string $reason, ?string $expectedLockedAt = null, ?string $requestId = null): array
    {
        $this->assertPeriod($period);
        if (! $this->isGstAdmin($actor)) {
            throw new GstPeriodError('Only a GST admin can unlock a period.', 'gst_period_forbidden');
        }
        $why = trim($reason);
        if (mb_strlen($why) < 5) {
            throw new GstPeriodError('Give a reason for unlocking (it is kept in the audit log).', 'gst_period_reason');
        }

        return $this->databaseStep("$period could not be unlocked", 'Nothing was changed; the period is still locked.', fn () => $this->db->transaction(function () use ($actor, $period, $why, $expectedLockedAt, $requestId) {
            $row = $this->db->table('leela_gst_periods')->where('period', $period)->lockForUpdate()->first();
            if (! $row || $row->status === 'open') {
                return ['status' => 'already_open', 'period' => $row ? $this->period($period) : null];
            }
            if ($row->status !== 'locked') {
                throw new GstPeriodError("$period is {$row->status}; that state is reserved and cannot be unlocked here.", 'gst_period_reserved');
            }
            if ($expectedLockedAt !== null && ! $this->sameInstant($expectedLockedAt, $row->locked_at)) {
                throw new GstPeriodError("$period was locked again since this page was loaded. Reload and try again.", 'gst_period_stale');
            }
            $before = $this->decodePeriod((array) $row);
            $lines = $this->db->table('leela_gst_invoice_lines')->where('period_id', $row->id)->orderBy('line_position')->get()->map(fn ($r) => (array) $r)->all();
            Audit::write($this->db, $actor, 'leela_gst_periods', $row->id, 'unlock', [
                'period' => $period, 'status' => $row->status, 'locked_at' => $row->locked_at, 'locked_by' => $row->locked_by,
                'totals' => $before['totals'], 'lines' => $lines,
            ], ['period' => $period, 'status' => 'open'], $why, $requestId);
            $this->db->table('leela_gst_periods')->where('id', $row->id)->update(['status' => 'open', 'locked_at' => null, 'locked_by' => null, 'totals' => null, 'updated_at' => Clock::now()]);
            $this->db->table('leela_gst_invoice_lines')->where('period_id', $row->id)->delete();

            return ['status' => 'unlocked', 'period' => $this->period($period), 'archivedLines' => count($lines)];
        }));
    }

    /** Earlier snapshots of a period, rebuilt from the unlock audit rows (newest first). */
    public function archivedSnapshots(string $period): array
    {
        $row = $this->period($period);
        if (! $row) {
            return [];
        }

        return $this->db->table('audit_log')->where('entity_table', 'leela_gst_periods')->where('entity_id', $row['id'])->where('action', 'unlock')
            ->orderByDesc('id')->get()->map(function ($a) {
                $before = json_decode((string) $a->before, true) ?: [];

                return [
                    'unlockedAt' => $a->at, 'unlockedBy' => $a->actor, 'reason' => $a->note, 'lockedAt' => $before['locked_at'] ?? null,
                    'lockedBy' => $before['locked_by'] ?? null, 'totals' => $before['totals'] ?? null,
                    'lines' => array_map(fn ($r) => $this->fromSnapshotRow($r), $before['lines'] ?? []),
                ];
            })->all();
    }

    /**
     * The live computation now against the locked snapshot. Differences after a lock mean the orders changed since
     * (expected over time); at lock time there are none. Read-only.
     */
    public function compareLiveWithSnapshot(string $period, GstOrderSource $orders): array
    {
        $this->assertPeriod($period);
        $row = $this->period($period);
        if (! $row || $row['status'] === 'open') {
            throw new GstPeriodError("$period is not locked; there is no snapshot to compare.", 'gst_period_open');
        }
        $snapshot = $this->snapshotLines($row['id']);
        [$live, $orderCount] = $this->compute($period, $orders);
        $snapshotByRef = [];
        foreach ($snapshot as $line) {
            $snapshotByRef[$line['lineId']] = $line;
        }
        $changed = $added = [];
        foreach ($live as $line) {
            $old = $snapshotByRef[$line['lineId']] ?? null;
            unset($snapshotByRef[$line['lineId']]);
            if ($old === null) {
                $added[] = $line['lineId'];
            } elseif (self::canonical(self::canonicalLine($old)) !== self::canonical(self::canonicalLine($line))) {
                $changed[] = $line['lineId'];
            }
        }
        $liveTotals = GstCalculator::periodTotals($live, $orderCount, (string) ($row['totals']['formulaVersion'] ?? GstCalculator::FORMULA_VERSION));
        $totalDifferences = array_values(array_filter(array_keys($liveTotals), fn ($k) => self::canonical($liveTotals[$k]) !== self::canonical($row['totals'][$k] ?? null)));
        $removed = array_keys($snapshotByRef);

        return [
            'period' => $period, 'equal' => ! $changed && ! $added && ! $removed && ! $totalDifferences,
            'lines' => ['changed' => $changed, 'added' => $added, 'removed' => $removed], 'totalDifferences' => $totalDifferences,
            'liveTotals' => $liveTotals, 'storedTotals' => $row['totals'], 'integrity' => $this->verifySnapshot($row, $snapshot),
        ];
    }

    /** Check a stored snapshot against its totals and hash (the database refuses changes; this proves it). */
    public function verifySnapshot(array $periodRow, array $lines): array
    {
        $stored = $periodRow['totals'] ?? [];
        $problems = [];
        $recomputed = GstCalculator::periodTotals($lines, (int) ($stored['orderCount'] ?? 0), (string) ($stored['formulaVersion'] ?? GstCalculator::FORMULA_VERSION));
        foreach ($recomputed as $key => $value) {
            if (self::canonical($value) !== self::canonical($stored[$key] ?? null)) {
                $problems[] = "totals.$key differs from the snapshot lines";
            }
        }
        if (($stored['snapshotSha256'] ?? null) !== self::snapshotHash($lines)) {
            $problems[] = 'the snapshot hash differs from the stored lines';
        }

        return ['ok' => $problems === [], 'problems' => $problems];
    }

    /** SHA-256 of the canonical lines (order-sensitive): identifies exactly what was locked. */
    public static function snapshotHash(array $lines): string
    {
        return hash('sha256', self::canonical(array_map(fn ($l) => self::canonicalLine($l), array_values($lines))));
    }

    // ------------------------------------------------------------------ internals

    /** @return array{0: array, 1: int} the lines and the order count */
    private function compute(string $period, GstOrderSource $source): array
    {
        $bounds = GstCalculator::periodBounds($period);
        $orders = [];
        foreach ($source->ordersCreatedBetween($bounds['start'], $bounds['end']) as $order) {
            $orders[] = $order;
        }

        return [GstCalculator::lines($orders), count($orders)];
    }

    private function snapshotLines(string $periodId): array
    {
        return $this->db->table('leela_gst_invoice_lines')->where('period_id', $periodId)->orderBy('line_position')->get()
            ->map(fn ($r) => $this->fromSnapshotRow((array) $r))->all();
    }

    private function toSnapshotRow(array $line, int $position, string $computedAt): array
    {
        $raw = $line['gstRateRaw'];
        $rate = $raw !== null && preg_match('/^\s*\d{1,3}(\.\d{1,2})?\s*$/', $raw) && (float) $raw < 1000 ? number_format((float) $raw, 2, '.', '') : null;
        $created = new \DateTimeImmutable($line['orderCreatedAt']);

        return [
            'line_position' => $position, 'order_id' => $line['orderId'], 'order_name' => $line['invoiceNo'],
            'order_created_at' => $created->format('Y-m-d H:i:s.v'), 'invoice_date' => GstCalculator::businessDayOf($created),
            'line_id' => $line['lineId'], 'product_id' => $line['productId'], 'product_title' => $line['productTitle'],
            'customer_id' => $line['customerId'], 'customer_name' => $line['customerName'],
            'customer_gstin' => $line['gstin'] !== '' ? $line['gstin'] : null, 'is_b2b' => $line['isB2B'] ? 1 : 0,
            'hsn' => $line['hsn'] !== '' ? $line['hsn'] : null, 'gst_rate' => $rate, 'gst_rate_raw' => $raw,
            'gst_treatment' => $line['gstTreatment'] !== '' ? $line['gstTreatment'] : null,
            'pos_code' => $line['posCode'] !== '' ? $line['posCode'] : null, 'pos_label' => $line['placeOfSupply'], 'pos_source' => $line['posSource'],
            'taxes_included' => $line['taxesIncluded'] ? 1 : 0, 'quantity' => self::decimal($line['quantity'], 3),
            'invoice_value' => self::decimal($line['invoiceValue'], 3), 'gross' => self::decimal($line['gross'], 2),
            'taxable_value' => self::decimal($line['taxableValue'], 2), 'igst' => self::decimal($line['igst'], 2),
            'cgst' => self::decimal($line['cgst'], 2), 'sgst' => self::decimal($line['sgst'], 2), 'total_tax' => self::decimal($line['totalTax'], 2),
            'formula_version' => GstCalculator::FORMULA_VERSION, 'computed_at' => $computedAt,
        ];
    }

    /** A snapshot row back in the calculator's line shape (identical values to what was locked). */
    private function fromSnapshotRow(array $row): array
    {
        $raw = $row['gst_rate_raw'];
        $rate = '';
        if ($raw !== null) {
            $rate = is_numeric(trim($raw)) ? (float) trim($raw) : NAN;
        }

        return [
            'orderId' => $row['order_id'], 'invoiceNo' => $row['order_name'],
            'orderCreatedAt' => GstCalculator::canonicalInstant(new \DateTimeImmutable($row['order_created_at'], new \DateTimeZone('UTC'))),
            'customerId' => $row['customer_id'], 'customerName' => $row['customer_name'], 'gstin' => (string) $row['customer_gstin'],
            'isB2B' => (bool) $row['is_b2b'], 'invoiceValue' => (float) $row['invoice_value'], 'placeOfSupply' => $row['pos_label'],
            'posCode' => (string) $row['pos_code'], 'posSource' => $row['pos_source'], 'lineId' => $row['line_id'],
            'productId' => $row['product_id'], 'productTitle' => $row['product_title'], 'quantity' => (float) $row['quantity'],
            'hsn' => (string) $row['hsn'], 'gstRate' => $rate, 'gstRateRaw' => $raw, 'gstTreatment' => (string) $row['gst_treatment'],
            'taxesIncluded' => (bool) $row['taxes_included'], 'gross' => (float) $row['gross'], 'taxableValue' => (float) $row['taxable_value'],
            'igst' => (float) $row['igst'], 'cgst' => (float) $row['cgst'], 'sgst' => (float) $row['sgst'], 'totalTax' => (float) $row['total_tax'],
        ];
    }

    private static function canonicalLine(array $line): array
    {
        $line['gstRate'] = GstCalculator::rateText($line['gstRate']);
        foreach (['invoiceValue', 'quantity', 'gross', 'taxableValue', 'igst', 'cgst', 'sgst', 'totalTax'] as $k) {
            $line[$k] = self::decimal($line[$k], $k === 'quantity' || $k === 'invoiceValue' ? 3 : 2);
        }

        return $line;
    }

    /** JSON with sorted keys and plain numbers, for comparisons and hashes. */
    private static function canonical(mixed $value): string
    {
        $sort = function (mixed $v) use (&$sort) {
            if (! is_array($v)) {
                return is_float($v) && floor($v) === $v && abs($v) < 1e15 ? (int) $v : $v;
            }
            if (! array_is_list($v)) {
                ksort($v);
            }

            return array_map($sort, $v);
        };

        return json_encode($sort($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function decimal(mixed $value, int $scale): string
    {
        return number_format((float) $value, $scale, '.', '');
    }

    private function decodePeriod(array $row): array
    {
        $row['totals'] = $row['totals'] === null ? null : json_decode((string) $row['totals'], true, 512, JSON_THROW_ON_ERROR);

        return $row;
    }

    private function sameInstant(string $a, ?string $b): bool
    {
        try {
            $utc = new \DateTimeZone('UTC');

            return $b !== null && (new \DateTimeImmutable($a, $utc))->format('Y-m-d H:i:s.v') === (new \DateTimeImmutable($b, $utc))->format('Y-m-d H:i:s.v');
        } catch (\Exception) {
            return false;
        }
    }

    private function assertPeriod(string $period): void
    {
        if (! GstCalculator::isValidPeriod($period)) {
            throw new GstPeriodError("\"$period\" is not a GST period (expected YYYY-MM).", 'gst_period_invalid');
        }
    }

    /** Any database failure inside a lock or unlock rolled everything back: say so on the screen. */
    private function databaseStep(string $what, string $outcome, callable $work): array
    {
        try {
            return $work();
        } catch (GstPeriodError $error) {
            throw $error;
        } catch (\Throwable $error) {
            $lines = array_values(array_filter(explode("\n", $error->getMessage())));
            throw new GstPeriodError("$what (".end($lines)."). $outcome", 'gst_period_database', $error);
        }
    }
}
