<?php

namespace Leela\Ops\Receivables;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Leela\Support\Audit;
use Leela\Support\Clock;
use Leela\Support\ConflictError;
use Leela\Support\NotFoundError;
use Leela\Support\ValidationError;
use Leela\Support\Values;

/**
 * Order receivables and inward payments. Port of leela-ops app/services/receivables.server.js.
 *
 * Financial rules (the database enforces them too, see the receivables migration):
 *  - one receivable per order. Its total is a snapshot of the order total that the caller passes in (the "order
 *    snapshot" below); amount_received / last_payment_at are maintained by the payments triggers; due_amount and
 *    payment_status are generated columns. Nothing here trusts a client-supplied balance.
 *  - every write is one transaction that locks the receivable row before reading its payments, gives the payment
 *    number MAX+1 under that lock (the unique key is the backstop) and writes its audit rows.
 *  - posted amounts and modes never change: correcting either is void + repost (both rows kept and linked);
 *    received_at, reference and notes may be corrected in place (version-checked); nothing is deleted.
 *  - a form's client_request_id makes a post idempotent: a replay returns the recorded payment, a replay with
 *    different values is refused.
 *
 * Order snapshot (from the orders module, Phase 4): order_id (leela_orders.id), order_name, customer_id (leela_customers id, or
 * null), currency (default INR), total, total_source (what the total is, default "order_total"), created_at.
 *
 * Not ported: the Shopify persistence flags, metafield projection, shadow run and cutover tooling. Times without a
 * zone are read as Asia/Kolkata wall-clock time and stored in UTC.
 */
final class ReceivableService
{
    public const MODES = ['cash', 'upi', 'bank_transfer', 'card', 'cheque', 'other'];

    public const MODE_LABELS = ['cash' => 'Cash', 'upi' => 'UPI', 'bank_transfer' => 'Bank Transfer', 'card' => 'Card', 'cheque' => 'Cheque', 'other' => 'Other'];

    public const OVERRIDES = ['refunded', 'written_off', 'disputed', 'not_tracked'];

    public const OVERRIDE_LABELS = ['refunded' => 'Refunded', 'written_off' => 'Written Off', 'disputed' => 'Disputed', 'not_tracked' => 'Not Tracked'];

    public const STATUS_LABELS = ['paid' => 'Paid', 'partial' => 'Partial', 'pending' => 'Pending'];

    private const LOCAL_ZONE = 'Asia/Kolkata';

    private const ATTEMPTS = 3;

    public function __construct(private ConnectionInterface $db) {}

    // ------------------------------------------------------------------ writes

    /**
     * Open the receivable of an order, or refresh its total snapshot when the order changed. Audited either way.
     */
    public function open(string $actor, array $order, ?string $requestId = null): array
    {
        $this->requireActor($actor);
        $o = $this->checkOrder($order);

        return $this->guard(fn () => $this->db->transaction(fn () => $this->lockReceivable($actor, $o['order_id'], $o, $requestId), self::ATTEMPTS));
    }

    /**
     * Post a payment. $values: order (an order snapshot, needed when the order has no receivable yet) or order_id,
     * amount, received_at, mode, reference_utr?, notes?, collected_by?, client_request_id?.
     *
     * @return array{payment: array, receivable: array, created: bool}
     */
    public function postPayment(string $actor, array $values, ?string $requestId = null): array
    {
        $this->requireActor($actor);
        $order = isset($values['order']) ? $this->checkOrder($values['order']) : null;
        $orderId = $order['order_id'] ?? $this->orderId($values['order_id'] ?? null);
        $amount = self::parseAmount($values['amount'] ?? null);
        $receivedAt = $this->parseInstant($values['received_at'] ?? null, 'Payment received date', 'received_at');
        $mode = $this->parseMode($values['mode'] ?? null);
        $requestKey = $this->requestKey($values['client_request_id'] ?? null);
        $utr = $this->text($values['reference_utr'] ?? null, 128, 'Reference / UTR', 'reference_utr');
        $notes = $this->text($values['notes'] ?? null, 60000, 'Notes', 'notes');
        $collectedBy = $this->text($values['collected_by'] ?? null, 191, 'Collected By', 'collected_by');

        try {
            return $this->guard(fn () => $this->db->transaction(function () use ($actor, $order, $orderId, $amount, $receivedAt, $mode, $requestKey, $utr, $notes, $collectedBy, $requestId) {
                if ($requestKey !== null && ($replay = $this->replay($requestKey, $amount, $mode, $orderId))) {
                    return $replay;
                }
                $receivable = $this->lockReceivable($actor, $orderId, $order, $requestId);
                if (! $receivable) {
                    throw new NotFoundError('This order has no receivable yet; its order total is needed to open one.');
                }
                $payment = $this->insertPayment($actor, $receivable, [
                    'received_at' => $receivedAt, 'amount' => $amount, 'payment_mode' => $mode, 'reference_utr' => $utr, 'notes' => $notes,
                    'collected_by' => $collectedBy, 'client_request_id' => $requestKey,
                ]);
                $after = $this->touch($actor, $receivable['id']);
                Audit::write($this->db, $actor, 'leela_inward_payments', $payment['id'], 'create', null, $payment, "payment {$payment['payment_number']} on {$receivable['order_name']}", $requestId);
                Audit::write($this->db, $actor, 'leela_order_receivables', $receivable['id'], 'totals', self::totalsOf($receivable), self::totalsOf($after), "payment {$payment['payment_number']} posted", $requestId);

                return ['payment' => $payment, 'receivable' => $after, 'created' => true];
            }, self::ATTEMPTS));
        } catch (ConflictError $error) {
            // Two submits of the same form at once: the loser hits the unique key; answer it as a replay.
            if ($requestKey !== null && $error->getPrevious() instanceof QueryException && ($replay = $this->replay($requestKey, $amount, $mode, $orderId))) {
                return $replay;
            }
            throw $error;
        }
    }

    /**
     * Void a payment (the legacy "delete"). Version-checked; a reason is required; nothing is deleted.
     *
     * @return array{payment: array, receivable: array}
     */
    public function voidPayment(string $actor, string $paymentId, mixed $version, string $reason, ?string $requestId = null): array
    {
        $this->requireActor($actor);
        $why = $this->reason($reason, 'A reason is required to void a payment.');

        return $this->guard(fn () => $this->db->transaction(function () use ($actor, $paymentId, $version, $why, $requestId) {
            [$payment, $receivable] = $this->lockPayment($paymentId);
            $this->checkVersion($payment, $version);
            $voided = $this->voidRow($actor, $payment, $why, $requestId);
            $after = $this->touch($actor, $receivable['id']);
            Audit::write($this->db, $actor, 'leela_order_receivables', $receivable['id'], 'totals', self::totalsOf($receivable), self::totalsOf($after), "payment {$payment['payment_number']} voided", $requestId);

            return ['payment' => $voided, 'receivable' => $after];
        }, self::ATTEMPTS));
    }

    /**
     * Correct a payment. A change of amount or mode voids the original and reposts the corrected payment (linked by
     * reverses_payment_id) in one transaction, and needs a reason. received_at / reference_utr / notes alone are
     * corrected in place. Keys left out of $changes are unchanged.
     *
     * @return array{payment: array, voided?: array, receivable: array, reposted: bool}
     */
    public function correctPayment(string $actor, string $paymentId, mixed $version, array $changes, string $reason = '', ?string $requestId = null): array
    {
        $this->requireActor($actor);
        $amount = Values::blank($changes['amount'] ?? null) ? null : self::parseAmount($changes['amount']);
        $mode = Values::blank($changes['mode'] ?? null) ? null : $this->parseMode($changes['mode']);
        $receivedAt = Values::blank($changes['received_at'] ?? null) ? null : $this->parseInstant($changes['received_at'], 'Payment received date', 'received_at');
        $utrGiven = array_key_exists('reference_utr', $changes);
        $utr = $this->text($changes['reference_utr'] ?? null, 128, 'Reference / UTR', 'reference_utr');
        $notesGiven = array_key_exists('notes', $changes);
        $notes = $this->text($changes['notes'] ?? null, 60000, 'Notes', 'notes');

        return $this->guard(fn () => $this->db->transaction(function () use ($actor, $paymentId, $version, $amount, $mode, $receivedAt, $utrGiven, $utr, $notesGiven, $notes, $reason, $requestId) {
            [$payment, $receivable] = $this->lockPayment($paymentId);
            $this->checkVersion($payment, $version);
            // Forms carry minutes only: the same minute is "unchanged", so a re-save never shifts the stored seconds.
            if ($receivedAt !== null && substr($receivedAt, 0, 16) === substr($payment['received_at'], 0, 16)) {
                $receivedAt = null;
            }
            $financial = ($amount !== null && $amount !== $payment['amount']) || ($mode !== null && $mode !== $payment['payment_mode']);
            if ($financial) {
                $why = $this->reason($reason, "A reason is required to correct a payment's amount or mode (void + repost).");
                $voided = $this->voidRow($actor, $payment, "correction: $why", $requestId);
                $mid = $this->receivableById($receivable['id']);
                $reposted = $this->insertPayment($actor, $mid, [
                    'received_at' => $receivedAt ?? $payment['received_at'], 'amount' => $amount ?? $payment['amount'],
                    'payment_mode' => $mode ?? $payment['payment_mode'], 'reference_utr' => $utrGiven ? $utr : $payment['reference_utr'],
                    'notes' => $notesGiven ? $notes : $payment['notes'], 'collected_by' => $payment['collected_by'],
                    'reverses_payment_id' => $payment['id'], 'legacy_customer_name' => $payment['legacy_customer_name'], 'legacy_phone' => $payment['legacy_phone'],
                ]);
                $after = $this->touch($actor, $receivable['id']);
                Audit::write($this->db, $actor, 'leela_inward_payments', $reposted['id'], 'create', null, $reposted, "correction of payment {$payment['payment_number']}: $why", $requestId);
                Audit::write($this->db, $actor, 'leela_order_receivables', $receivable['id'], 'totals', self::totalsOf($receivable), self::totalsOf($after), "payment {$payment['payment_number']} corrected as {$reposted['payment_number']}", $requestId);

                return ['payment' => $reposted, 'voided' => $voided, 'receivable' => $after, 'reposted' => true];
            }
            $data = [];
            if ($receivedAt !== null && $receivedAt !== $payment['received_at']) {
                $data['received_at'] = $receivedAt;
            }
            if ($utrGiven && $utr !== $payment['reference_utr']) {
                $data['reference_utr'] = $utr;
            }
            if ($notesGiven && $notes !== $payment['notes']) {
                $data['notes'] = $notes;
            }
            if ($data === []) {
                return ['payment' => $payment, 'receivable' => $receivable, 'reposted' => false];
            }
            $this->casPayment($actor, $payment, $data);
            $updated = $this->paymentById($payment['id']);
            $after = $this->touch($actor, $receivable['id']);
            Audit::write($this->db, $actor, 'leela_inward_payments', $payment['id'], 'update', $payment, $updated, trim($reason) !== '' ? trim($reason) : null, $requestId);

            return ['payment' => $updated, 'receivable' => $after, 'reposted' => false];
        }, self::ATTEMPTS));
    }

    /**
     * Set a manual status (the legacy "Refunded" choice), or clear it with null. Opens the receivable from $order
     * when needed. Version-checked when $version is given.
     */
    public function setOverride(string $actor, string $orderId, ?string $override, mixed $version = null, ?string $reason = null, ?array $order = null, ?string $requestId = null): array
    {
        $this->requireActor($actor);
        $value = Values::blank($override) ? null : Values::enumKey($override);
        if ($value !== null && ! in_array($value, self::OVERRIDES, true)) {
            throw new ValidationError("Unknown status override \"$override\".", 'status_override', 'unknown_override');
        }
        $o = $order !== null ? $this->checkOrder($order) : null;
        $ref = $this->orderId($o['order_id'] ?? $orderId);

        return $this->guard(fn () => $this->db->transaction(function () use ($actor, $ref, $o, $value, $version, $reason, $requestId) {
            $before = $this->lockReceivable($actor, $ref, $o, $requestId);
            if (! $before) {
                throw new NotFoundError('This order has no receivable yet; its order total is needed to open one.');
            }
            if (! Values::blank($version) && (int) $version !== (int) $before['version']) {
                throw new ConflictError("This order's payment status was changed by someone else. Reload and try again.", reason: 'stale_version');
            }
            if ($before['status_override'] === $value) {
                return $before;
            }
            $this->db->table('leela_order_receivables')->where('id', $before['id'])
                ->update(['status_override' => $value, 'updated_by' => $actor, 'updated_at' => Clock::now(), 'version' => $before['version'] + 1]);
            $after = $this->receivableById($before['id']);
            Audit::write($this->db, $actor, 'leela_order_receivables', $before['id'], 'status_change', ['status_override' => $before['status_override']], ['status_override' => $value], $reason, $requestId);

            return $after;
        }, self::ATTEMPTS));
    }

    /**
     * Refresh an existing receivable's total from the order (order edits, refunds): an explicit, audited event,
     * never a silent change of basis. No receivable: nothing happens (null).
     */
    public function refreshOrderTotal(string $actor, array $order, ?string $requestId = null): ?array
    {
        $this->requireActor($actor);
        $o = $this->checkOrder($order);

        return $this->guard(fn () => $this->db->transaction(function () use ($actor, $o, $requestId) {
            $before = $this->lockedByOrder($o['order_id']);

            return $before ? $this->refreshSnapshot($actor, $before, $o, $requestId, "order {$o['total_source']} changed") : null;
        }, self::ATTEMPTS));
    }

    // ------------------------------------------------------------------ reads

    public function receivable(string $orderId): ?array
    {
        $row = $this->db->table('leela_order_receivables')->where('order_id', $orderId)->first();

        return $row ? $this->withLabels((array) $row) : null;
    }

    /** Receivable facts for a page of orders, keyed by order_id. Two queries. */
    public function forOrders(array $orderIds): array
    {
        $refs = array_values(array_unique(array_filter(array_map('strval', $orderIds), fn ($r) => trim($r) !== '')));
        if ($refs === []) {
            return [];
        }
        $rows = $this->db->table('leela_order_receivables')->whereIn('order_id', $refs)->get()->map(fn ($r) => (array) $r)->all();
        $stats = [];
        if ($rows !== []) {
            foreach ($this->db->table('leela_inward_payments')->whereIn('receivable_id', array_column($rows, 'id'))->whereNull('voided_at')
                ->groupBy('receivable_id')->get(['receivable_id', $this->db->raw('COUNT(*) AS live'), $this->db->raw('MAX(payment_number) AS last_number')]) as $s) {
                $stats[$s->receivable_id] = $s;
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $out[$r['order_id']] = $this->withLabels($r) + [
                'payment_count' => (int) ($stats[$r['id']]->live ?? 0), 'last_payment_number' => (int) ($stats[$r['id']]->last_number ?? 0),
            ];
        }

        return $out;
    }

    /** The payments of one order, newest number first; voided ones included unless asked otherwise. */
    public function payments(string $orderId, bool $includeVoided = true): array
    {
        $query = $this->db->table('leela_inward_payments')->where('order_id', $orderId);
        if (! $includeVoided) {
            $query->whereNull('voided_at');
        }

        return $query->orderByDesc('payment_number')->get()->map(fn ($r) => $this->paymentRow((array) $r))->all();
    }

    /**
     * All inward payments, newest received first, one page at a time. Filters: order_name ("#1234" or "1234"),
     * mode, from / to (received_at), include_voided. $cursor is the next_cursor of the previous page.
     *
     * @return array{rows: array, has_next_page: bool, next_cursor: ?array}
     */
    public function listPayments(array $filters = [], ?array $cursor = null, int $take = 20): array
    {
        $limit = min(max($take, 1), 200);
        $query = $this->db->table('leela_inward_payments as p')->join('leela_order_receivables as r', 'r.id', '=', 'p.receivable_id')
            ->select(['p.*', 'r.order_name', 'r.customer_id', 'r.payment_status', 'r.status_override']);
        if (empty($filters['include_voided'])) {
            $query->whereNull('p.voided_at');
        }
        if (! Values::blank($filters['order_name'] ?? null)) {
            $bare = ltrim(trim((string) $filters['order_name']), '#');
            $query->whereIn('r.order_name', ["#$bare", $bare]);
        }
        if (! Values::blank($filters['mode'] ?? null)) {
            $query->where('p.payment_mode', $this->parseMode($filters['mode']));
        }
        if (! Values::blank($filters['from'] ?? null)) {
            $query->where('p.received_at', '>=', $this->parseInstant($filters['from'], 'From', 'from'));
        }
        if (! Values::blank($filters['to'] ?? null)) {
            $query->where('p.received_at', '<=', $this->parseInstant($filters['to'], 'To', 'to'));
        }
        if (isset($cursor['received_at'], $cursor['id'])) {
            $query->where(fn ($q) => $q->where('p.received_at', '<', $cursor['received_at'])
                ->orWhere(fn ($q2) => $q2->where('p.received_at', '=', $cursor['received_at'])->where('p.id', '<', $cursor['id'])));
        }
        $rows = $query->orderByDesc('p.received_at')->orderByDesc('p.id')->limit($limit + 1)->get()->map(function ($r) {
            $row = $this->paymentRow((array) $r);
            $row['status_label'] = $row['voided_at'] !== null ? 'Voided' : self::statusLabel($row);

            return $row;
        })->all();
        $more = count($rows) > $limit;
        $page = array_slice($rows, 0, $limit);
        $last = end($page);

        return ['rows' => $page, 'has_next_page' => $more, 'next_cursor' => $more && $last ? ['received_at' => $last['received_at'], 'id' => $last['id']] : null];
    }

    /** Customer summaries (the view), keyed by customer id: total_amount_due, last_payment_at, open_orders. */
    public function customerSummaries(array $customerIds): array
    {
        $ids = array_values(array_unique(array_filter($customerIds, fn ($id) => Values::isUuid($id))));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->db->table('leela_customer_receivable_summary')->whereIn('customer_id', $ids)->get() as $r) {
            $out[$r->customer_id] = ['total_amount_due' => $r->total_amount_due, 'last_payment_at' => $r->last_payment_at, 'open_orders' => (int) $r->open_orders];
        }

        return $out;
    }

    /** The label the screens show: the manual status when set, else Paid / Partial / Pending. */
    public static function statusLabel(array $receivable): string
    {
        $override = $receivable['status_override'] ?? null;

        return $override ? self::OVERRIDE_LABELS[$override] : (self::STATUS_LABELS[$receivable['payment_status'] ?? 'pending'] ?? 'Pending');
    }

    /** Strict money input: more than zero, at most 2 decimals; tolerates ₹ / Rs / INR, commas and spaces. */
    public static function parseAmount(mixed $value): string
    {
        $cleaned = preg_replace('/[,\s]/u', '', preg_replace('/^(₹|rs\.?|inr)\s*/iu', '', trim((string) $value)));
        if (! preg_match('/^\d+(\.\d{1,2})?$/', $cleaned)) {
            throw new ValidationError('Amount must be a number greater than zero with at most 2 decimals.', 'amount', 'invalid_number');
        }
        $paise = self::paise($cleaned);
        if ($paise <= 0 || $paise >= 1_000_000_000_000) {
            throw new ValidationError('Amount must be greater than zero.', 'amount', 'invalid_number');
        }

        return self::money($paise);
    }

    // ------------------------------------------------------------------ internals

    /** Lock the receivable of an order, opening it from $order when missing and refreshing a stale total. */
    private function lockReceivable(string $actor, string $orderId, ?array $order, ?string $requestId): ?array
    {
        if ($order !== null) {
            $now = Clock::now();
            $id = (string) Str::uuid();
            $inserted = $this->db->affectingStatement(
                'INSERT IGNORE INTO leela_order_receivables (id, order_id, order_name, customer_id, currency, order_total, order_total_source, order_total_refreshed_at,
                   order_created_at, created_at, created_by, updated_at, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $order['order_id'], $order['order_name'], $order['customer_id'], $order['currency'], $order['total'], $order['total_source'], $now,
                    $order['created_at'], $now, $actor, $now, $actor]
            );
            if ($inserted === 1) {
                Audit::write($this->db, $actor, 'leela_order_receivables', $id, 'create', null, $this->receivableById($id), "opened from the order total ({$order['total_source']})", $requestId);
            }
        }
        $current = $this->lockedByOrder($orderId);
        if (! $current) {
            return null;
        }

        // The caller passed the current order: a snapshot that no longer matches it (a missed edit or refund) is
        // refreshed first, as an audited event, so a payment is never posted against a stale total.
        return $order !== null ? $this->refreshSnapshot($actor, $current, $order, $requestId, 'order total differed at posting time') : $current;
    }

    private function lockedByOrder(string $orderId): ?array
    {
        $row = $this->db->table('leela_order_receivables')->where('order_id', $orderId)->lockForUpdate()->first();

        return $row ? $this->withLabels((array) $row) : null;
    }

    private function refreshSnapshot(string $actor, array $before, array $o, ?string $requestId, string $note): array
    {
        $changes = [];
        if ($before['order_total'] !== $o['total']) {
            $changes['order_total'] = $o['total'];
        }
        if ($before['order_name'] !== $o['order_name']) {
            $changes['order_name'] = $o['order_name'];
        }
        if ($before['customer_id'] !== $o['customer_id']) {
            $changes['customer_id'] = $o['customer_id'];
        }
        if ($changes === []) {
            return $before;
        }
        $this->db->table('leela_order_receivables')->where('id', $before['id'])->update($changes + [
            'order_total_source' => $o['total_source'], 'order_total_refreshed_at' => Clock::now(), 'updated_by' => $actor, 'updated_at' => Clock::now(),
            'version' => $before['version'] + 1,
        ]);
        $after = $this->receivableById($before['id']);
        $pick = fn ($r) => ['order_total' => $r['order_total'], 'order_name' => $r['order_name'], 'customer_id' => $r['customer_id']] + self::totalsOf($r);
        Audit::write($this->db, $actor, 'leela_order_receivables', $before['id'], 'total_refreshed', $pick($before), $pick($after), $note, $requestId);

        return $after;
    }

    private function insertPayment(string $actor, array $receivable, array $values): array
    {
        $number = (int) $this->db->table('leela_inward_payments')->where('receivable_id', $receivable['id'])->max('payment_number') + 1;
        $dueAfter = max(self::paise($receivable['order_total']) - self::paise($receivable['amount_received']) - self::paise($values['amount']), 0);
        $id = (string) Str::uuid();
        $now = Clock::now();
        $this->db->table('leela_inward_payments')->insert($values + [
            'id' => $id, 'receivable_id' => $receivable['id'], 'order_id' => $receivable['order_id'], 'payment_number' => $number,
            'due_after_snapshot' => self::money($dueAfter), 'created_at' => $now, 'created_by' => $actor, 'updated_at' => $now, 'updated_by' => $actor,
        ]);

        return $this->paymentById($id);
    }

    private function voidRow(string $actor, array $payment, string $reason, ?string $requestId): array
    {
        $this->casPayment($actor, $payment, ['voided_at' => Clock::now(), 'voided_by' => $actor, 'void_reason' => mb_substr($reason, 0, 500)]);
        $after = $this->paymentById($payment['id']);
        Audit::write($this->db, $actor, 'leela_inward_payments', $payment['id'], 'void', $payment, $after, $reason, $requestId);

        return $after;
    }

    private function casPayment(string $actor, array $payment, array $data): void
    {
        $count = $this->db->table('leela_inward_payments')->where('id', $payment['id'])->where('version', $payment['version'])->whereNull('voided_at')
            ->update($data + ['updated_by' => $actor, 'updated_at' => Clock::now(), 'version' => $payment['version'] + 1]);
        if ($count !== 1) {
            throw new ConflictError('This payment was changed by someone else. Reload and try again.', reason: 'stale_version');
        }
    }

    /** After a payment write the triggers have recomputed the totals: bump the receivable's version and reload it. */
    private function touch(string $actor, string $receivableId): array
    {
        $this->db->table('leela_order_receivables')->where('id', $receivableId)
            ->update(['updated_by' => $actor, 'updated_at' => Clock::now(), 'version' => $this->db->raw('version + 1')]);

        return $this->receivableById($receivableId);
    }

    /** @return array{0: array, 1: array} the payment and its receivable, the receivable row locked */
    private function lockPayment(string $paymentId): array
    {
        $payment = Values::isUuid($paymentId) ? $this->db->table('leela_inward_payments')->where('id', $paymentId)->first() : null;
        if (! $payment) {
            throw new NotFoundError('This payment no longer exists.');
        }
        $this->db->table('leela_order_receivables')->where('id', $payment->receivable_id)->lockForUpdate()->first();

        return [$this->paymentById($paymentId), $this->receivableById($payment->receivable_id)];
    }

    private function checkVersion(array $payment, mixed $version): void
    {
        if (Values::blank($version) || ! preg_match('/^\d+$/', (string) $version)) {
            throw new ValidationError('This payment is out of date (no version). Reload and try again.', 'version', 'missing_version');
        }
        if ($payment['voided_at'] !== null) {
            throw new ConflictError('This payment was voided; reload.', reason: 'already_voided');
        }
        if ((int) $payment['version'] !== (int) $version) {
            throw new ConflictError('This payment was changed by someone else. Reload and try again.', reason: 'stale_version');
        }
    }

    private function replay(string $requestKey, string $amount, string $mode, ?string $orderId): ?array
    {
        $row = $this->db->table('leela_inward_payments')->where('client_request_id', $requestKey)->first();
        if (! $row) {
            return null;
        }
        if ($row->amount !== $amount || $row->payment_mode !== $mode || ($orderId !== null && $row->order_id !== $orderId)) {
            throw new ConflictError('This form was already submitted with different values; reload before posting again.', reason: 'replay_mismatch');
        }

        return ['payment' => $this->paymentRow((array) $row), 'receivable' => $this->receivableById($row->receivable_id), 'created' => false];
    }

    private function receivableById(string $id): array
    {
        return $this->withLabels((array) $this->db->table('leela_order_receivables')->where('id', $id)->first());
    }

    private function paymentById(string $id): array
    {
        return $this->paymentRow((array) $this->db->table('leela_inward_payments')->where('id', $id)->first());
    }

    private function paymentRow(array $row): array
    {
        unset($row['utr_key']);
        $row['version'] = (int) $row['version'];
        $row['payment_number'] = (int) $row['payment_number'];
        $row['mode_label'] = self::MODE_LABELS[$row['payment_mode']] ?? $row['payment_mode'];

        return $row;
    }

    private function withLabels(array $row): array
    {
        $row['version'] = (int) $row['version'];
        $row['status_label'] = self::statusLabel($row);

        return $row;
    }

    private static function totalsOf(array $r): array
    {
        return ['amount_received' => $r['amount_received'], 'due_amount' => $r['due_amount'], 'payment_status' => $r['payment_status'], 'last_payment_at' => $r['last_payment_at']];
    }

    /** A validated order snapshot. */
    private function checkOrder(mixed $order): array
    {
        if (! is_array($order)) {
            throw new ValidationError('The order is missing.', 'order', 'missing_required_field');
        }
        $ref = $this->orderId($order['order_id'] ?? null);
        $name = Values::spaced($order['order_name'] ?? null) ?? $ref;
        if (mb_strlen($name) > 64) {
            throw new ValidationError('Order name must be at most 64 characters.', 'order_name', 'too_long');
        }
        $total = Values::decimal($order['total'] ?? null, 2, 12);
        if (! $total['ok'] || $total['value'] === null || (float) $total['value'] < 0) {
            throw new ValidationError("The order total for $name is unknown.", 'total', 'invalid_number');
        }
        $customer = Values::text($order['customer_id'] ?? null);
        if ($customer !== null && ! Values::isUuid($customer)) {
            throw new ValidationError('Customer is not a valid id.', 'customer_id', 'invalid_id');
        }
        $currency = strtoupper((string) ($order['currency'] ?? 'INR'));

        return [
            'order_id' => $ref, 'order_name' => $name, 'customer_id' => $customer ? strtolower($customer) : null,
            'currency' => preg_match('/^[A-Z]{3}$/', $currency) ? $currency : 'INR', 'total' => self::money(self::paise($total['value'])),
            'total_source' => mb_substr(Values::spaced($order['total_source'] ?? null) ?? 'order_total', 0, 64),
            'created_at' => Values::blank($order['created_at'] ?? null) ? null : $this->parseInstant($order['created_at'], 'Order date', 'created_at'),
        ];
    }

    private function orderId(mixed $value): string
    {
        $id = Values::text($value);
        if ($id === null) {
            throw new ValidationError('The order is missing.', 'order_id', 'missing_required_field');
        }
        if (! Values::isUuid($id)) {
            throw new ValidationError('Order is not a valid id.', 'order_id', 'invalid_id');
        }

        return strtolower($id);
    }

    private function parseMode(mixed $value): string
    {
        $key = trim((string) $value);
        if (in_array($key, self::MODES, true)) {
            return $key;
        }
        foreach (self::MODE_LABELS as $mode => $label) {
            if (strcasecmp($label, $key) === 0) {
                return $mode;
            }
        }
        throw new ValidationError("Unknown payment mode \"$key\".", 'payment_mode', 'unknown_mode');
    }

    /** An instant as stored (UTC, milliseconds). Text without a zone is Asia/Kolkata wall-clock time. */
    private function parseInstant(mixed $value, string $label, string $field): string
    {
        if ($value instanceof \DateTimeInterface) {
            $date = \DateTimeImmutable::createFromInterface($value);
        } else {
            $text = trim((string) $value);
            if ($text === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?)?(Z|[+-]\d{2}:?\d{2})?$/', $text)) {
                throw new ValidationError("$label is missing or invalid.", $field, 'invalid_date');
            }
            try {
                $date = new \DateTimeImmutable($text, new \DateTimeZone(self::LOCAL_ZONE));
            } catch (\Exception) {
                throw new ValidationError("$label is missing or invalid.", $field, 'invalid_date');
            }
            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                throw new ValidationError("$label is missing or invalid.", $field, 'invalid_date');
            }
        }

        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }

    private function requestKey(mixed $value): ?string
    {
        if (Values::blank($value)) {
            return null;
        }
        if (! Values::isUuid((string) $value)) {
            throw new ValidationError('client_request_id must be a UUID.', 'client_request_id', 'invalid_id');
        }

        return strtolower((string) $value);
    }

    private function reason(string $reason, string $message): string
    {
        $why = trim($reason);
        if ($why === '') {
            throw new ValidationError($message, 'reason', 'missing_required_field');
        }
        if (mb_strlen($why) > 480) {
            throw new ValidationError('The reason must be at most 480 characters.', 'reason', 'too_long');
        }

        return $why;
    }

    private function text(mixed $value, int $max, string $label, string $field): ?string
    {
        $text = Values::text($value);
        if ($text !== null && mb_strlen($text) > $max) {
            throw new ValidationError("$label must be at most $max characters.", $field, 'too_long');
        }

        return $text;
    }

    private function requireActor(string $actor): void
    {
        if (trim($actor) === '') {
            throw new \InvalidArgumentException('actor is required.');
        }
    }

    private static function paise(mixed $amount): int
    {
        $text = trim((string) $amount);
        $negative = str_starts_with($text, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($text, '-'), 2), 2, '');
        $paise = (int) $whole * 100 + (int) str_pad(substr($fraction, 0, 2), 2, '0');

        return $negative ? -$paise : $paise;
    }

    private static function money(int $paise): string
    {
        return ($paise < 0 ? '-' : '').intdiv(abs($paise), 100).'.'.str_pad((string) (abs($paise) % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Translate database refusals into service errors. */
    private function guard(callable $work): mixed
    {
        try {
            return $work();
        } catch (QueryException $error) {
            $code = (int) ($error->errorInfo[1] ?? 0);
            $message = (string) ($error->errorInfo[2] ?? $error->getMessage());
            if ($code === 1062) {
                if (str_contains($message, 'utr_uq')) {
                    throw new ConflictError('This UTR / reference is already recorded on another payment (same mode).', 'reference_utr', 'duplicate', previous: $error);
                }
                throw new ConflictError('This payment was recorded at the same time by another request; reload and check before posting again.', reason: 'duplicate', previous: $error);
            }
            if (in_array($code, [1451, 1452], true)) {
                throw new ValidationError('A record this entry refers to does not exist.', reason: 'foreign_key', previous: $error);
            }
            if (in_array($code, [1264, 1406, 1690], true)) {
                throw new ValidationError('A value is too large or too long.', reason: 'out_of_range', previous: $error);
            }
            if ($code === 1644) {
                throw new ConflictError($message, reason: 'refused', previous: $error);
            }
            if ($code === 3819) {
                throw new ValidationError("Invalid entry: $message.", reason: 'check_violation', previous: $error);
            }
            throw $error;
        }
    }
}
