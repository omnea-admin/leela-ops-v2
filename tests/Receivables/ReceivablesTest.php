<?php

namespace Leela\Ops\Tests\Receivables;

use Illuminate\Support\Str;
use Leela\Ops\People\CustomerService;
use Leela\Ops\Receivables\ReceivableService;
use Leela\Ops\Tests\DatabaseTestCase;
use Leela\Support\ConflictError;
use Leela\Support\NotFoundError;
use Leela\Support\ValidationError;

final class ReceivablesTest extends DatabaseTestCase
{
    private const ACTOR = 'user-1';

    private function service(): ReceivableService
    {
        return new ReceivableService(self::$db);
    }

    private function order(string $total = '1000', ?string $customerId = null, ?string $id = null): array
    {
        static $n = 1000;
        $n++;

        return ['order_id' => $id ?? (string) Str::uuid(), 'order_name' => "#$n", 'customer_id' => $customerId, 'total' => $total, 'created_at' => '2026-12-01T10:00:00Z'];
    }

    private function pay(array $order, string $amount, array $extra = []): array
    {
        return $this->service()->postPayment(self::ACTOR, $extra + ['order' => $order, 'amount' => $amount, 'received_at' => '2026-12-05 11:30', 'mode' => 'cash']);
    }

    public function test_a_payment_opens_the_receivable_and_the_database_keeps_the_totals(): void
    {
        $order = $this->order('1000');
        $first = $this->pay($order, '₹ 400');
        $this->assertTrue($first['created']);
        $this->assertSame(1, $first['payment']['payment_number']);
        $this->assertSame('400.00', $first['payment']['amount']);
        $this->assertSame('600.00', $first['payment']['due_after_snapshot']);
        $this->assertSame('400.00', $first['receivable']['amount_received']);
        $this->assertSame('600.00', $first['receivable']['due_amount']);
        $this->assertSame('partial', $first['receivable']['payment_status']);
        // 11:30 in Kolkata is 06:00 UTC.
        $this->assertSame('2026-12-05 06:00:00.000', $first['payment']['received_at']);

        $second = $this->service()->postPayment(self::ACTOR, ['order_id' => $order['order_id'], 'amount' => '600', 'received_at' => '2026-12-06T09:00:00Z', 'mode' => 'UPI', 'reference_utr' => 'UTR1']);
        $this->assertSame(2, $second['payment']['payment_number']);
        $this->assertSame('paid', $second['receivable']['payment_status']);
        $this->assertSame('0.00', $second['receivable']['due_amount']);
        $this->assertSame('2026-12-06 09:00:00.000', $second['receivable']['last_payment_at']);
        $this->assertSame('Paid', $second['receivable']['status_label']);
        $this->assertSame(1, self::$db->table('audit_log')->where('entity_table', 'leela_order_receivables')->where('action', 'create')->where('entity_id', $first['receivable']['id'])->count());
    }

    public function test_payment_input_is_strict(): void
    {
        $order = $this->order();
        $this->assertThrows(ValidationError::class, '/greater than zero/', fn () => $this->pay($order, '0'));
        $this->assertThrows(ValidationError::class, '/at most 2 decimals/', fn () => $this->pay($order, '10.555'));
        $this->assertThrows(ValidationError::class, '/at most 2 decimals/', fn () => $this->pay($order, '-5'));
        $this->assertThrows(ValidationError::class, '/Unknown payment mode/', fn () => $this->pay($order, '10', ['mode' => 'barter']));
        $this->assertThrows(ValidationError::class, '/received date/', fn () => $this->pay($order, '10', ['received_at' => '2026-13-45']));
        $this->assertThrows(NotFoundError::class, '/no receivable yet/', fn () => $this->service()->postPayment(self::ACTOR, ['order_id' => (string) Str::uuid(), 'amount' => '10', 'received_at' => '2026-12-05', 'mode' => 'cash']));
    }

    public function test_a_changed_order_total_is_refreshed_before_posting(): void
    {
        $order = $this->order('1000');
        $this->pay($order, '500');
        $order['total'] = '800';
        $result = $this->pay($order, '100');
        $this->assertSame('800.00', $result['receivable']['order_total']);
        $this->assertSame('200.00', $result['receivable']['due_amount']);
        $this->assertSame('200.00', $result['payment']['due_after_snapshot']);
        $this->assertSame(1, self::$db->table('audit_log')->where('entity_id', $result['receivable']['id'])->where('action', 'total_refreshed')->count());

        $order['total'] = '600';
        $refreshed = $this->service()->refreshOrderTotal('system', $order);
        $this->assertSame('paid', $refreshed['payment_status']);
        $this->assertNull($this->service()->refreshOrderTotal('system', $this->order()));
    }

    public function test_a_form_replay_returns_the_recorded_payment(): void
    {
        $order = $this->order();
        $key = (string) Str::uuid();
        $first = $this->pay($order, '100', ['client_request_id' => $key]);
        $again = $this->pay($order, '100', ['client_request_id' => strtoupper($key)]);
        $this->assertFalse($again['created']);
        $this->assertSame($first['payment']['id'], $again['payment']['id']);
        $this->assertSame(1, self::$db->table('leela_inward_payments')->where('order_id', $order['order_id'])->count());
        $this->assertThrows(ConflictError::class, '/different values/', fn () => $this->pay($order, '200', ['client_request_id' => $key]));
    }

    public function test_a_live_utr_is_unique_per_mode(): void
    {
        $a = $this->order();
        $b = $this->order();
        $first = $this->pay($a, '100', ['mode' => 'upi', 'reference_utr' => 'UTR-DUP']);
        $this->assertThrows(ConflictError::class, '/UTR/', fn () => $this->pay($b, '100', ['mode' => 'upi', 'reference_utr' => 'UTR-DUP']));
        // Another mode, or cash, may repeat it.
        $this->pay($b, '100', ['mode' => 'cheque', 'reference_utr' => 'UTR-DUP']);
        // Once the first is voided its UTR is free again.
        $this->service()->voidPayment(self::ACTOR, $first['payment']['id'], 1, 'wrong order');
        $this->pay($b, '50', ['mode' => 'upi', 'reference_utr' => 'UTR-DUP']);
        $this->assertSame(2, self::$db->table('leela_inward_payments')->where('order_id', $b['order_id'])->whereNull('voided_at')->count());
    }

    public function test_voiding_needs_a_reason_and_the_current_version(): void
    {
        $order = $this->order('1000');
        $posted = $this->pay($order, '300');
        $id = $posted['payment']['id'];
        $this->assertThrows(ValidationError::class, '/reason is required/', fn () => $this->service()->voidPayment(self::ACTOR, $id, 1, ' '));
        $this->assertThrows(ConflictError::class, '/changed by someone else/', fn () => $this->service()->voidPayment(self::ACTOR, $id, 7, 'typo'));
        $voided = $this->service()->voidPayment('user-2', $id, 1, 'typo');
        $this->assertSame('user-2', $voided['payment']['voided_by']);
        $this->assertSame('0.00', $voided['receivable']['amount_received']);
        $this->assertSame('pending', $voided['receivable']['payment_status']);
        $this->assertNull($voided['receivable']['last_payment_at']);
        $this->assertThrows(ConflictError::class, '/voided/', fn () => $this->service()->voidPayment(self::ACTOR, $id, 2, 'again'));
    }

    public function test_correcting_the_amount_voids_and_reposts(): void
    {
        $order = $this->order('1000');
        $posted = $this->pay($order, '300', ['mode' => 'upi', 'reference_utr' => 'UTR-C1']);
        $this->assertThrows(ValidationError::class, '/reason is required/', fn () => $this->service()->correctPayment(self::ACTOR, $posted['payment']['id'], 1, ['amount' => '350']));
        $result = $this->service()->correctPayment(self::ACTOR, $posted['payment']['id'], 1, ['amount' => '350'], 'customer paid 350');
        $this->assertTrue($result['reposted']);
        $this->assertSame('correction: customer paid 350', $result['voided']['void_reason']);
        $this->assertSame($posted['payment']['id'], $result['payment']['reverses_payment_id']);
        $this->assertSame(2, $result['payment']['payment_number']);
        $this->assertSame('UTR-C1', $result['payment']['reference_utr']);
        $this->assertSame('350.00', $result['receivable']['amount_received']);
        $this->assertSame('650.00', $result['payment']['due_after_snapshot']);
    }

    public function test_correcting_the_date_or_notes_edits_in_place(): void
    {
        $order = $this->order('1000');
        $posted = $this->pay($order, '300');
        $same = $this->service()->correctPayment(self::ACTOR, $posted['payment']['id'], 1, ['received_at' => '2026-12-05 11:30', 'amount' => '300']);
        $this->assertFalse($same['reposted']);
        $this->assertSame(1, $same['payment']['version']);
        $edited = $this->service()->correctPayment(self::ACTOR, $posted['payment']['id'], 1, ['received_at' => '2026-12-04 10:00', 'notes' => 'paid at the shop']);
        $this->assertFalse($edited['reposted']);
        $this->assertSame(2, $edited['payment']['version']);
        $this->assertSame('2026-12-04 04:30:00.000', $edited['payment']['received_at']);
        $this->assertSame('paid at the shop', $edited['payment']['notes']);
        $this->assertSame('2026-12-04 04:30:00.000', $edited['receivable']['last_payment_at']);
    }

    public function test_status_override_and_customer_summary(): void
    {
        $customer = (new CustomerService(self::$db))->create(self::ACTOR, ['display_name' => 'Summary Stores', 'customer_type' => 'kiranam'])['record'];
        $a = $this->order('1000', $customer['id']);
        $b = $this->order('500', $customer['id']);
        $this->pay($a, '400');
        $this->service()->open(self::ACTOR, $b);
        $summary = $this->service()->customerSummaries([$customer['id']])[$customer['id']];
        $this->assertSame('1100.00', $summary['total_amount_due']);
        $this->assertSame(2, $summary['open_orders']);

        $receivable = $this->service()->receivable($b['order_id']);
        $this->assertThrows(ValidationError::class, '/Unknown status override/', fn () => $this->service()->setOverride(self::ACTOR, $b['order_id'], 'lost'));
        $this->assertThrows(ConflictError::class, '/changed by someone else/', fn () => $this->service()->setOverride(self::ACTOR, $b['order_id'], 'not_tracked', $receivable['version'] + 5));
        $after = $this->service()->setOverride(self::ACTOR, $b['order_id'], 'Not Tracked', $receivable['version'], 'sample order');
        $this->assertSame('not_tracked', $after['status_override']);
        $this->assertSame('Not Tracked', $after['status_label']);
        $summary = $this->service()->customerSummaries([$customer['id']])[$customer['id']];
        $this->assertSame('600.00', $summary['total_amount_due']);
        $this->assertSame(1, $summary['open_orders']);
    }

    public function test_reads_for_screens(): void
    {
        $order = $this->order('900');
        $this->pay($order, '100', ['received_at' => '2026-11-01 10:00']);
        $this->pay($order, '200', ['received_at' => '2026-11-02 10:00']);
        $facts = $this->service()->forOrders([$order['order_id'], (string) Str::uuid()]);
        $this->assertCount(1, $facts);
        $this->assertSame(2, $facts[$order['order_id']]['payment_count']);
        $this->assertSame(2, $facts[$order['order_id']]['last_payment_number']);
        $this->assertSame([2, 1], array_column($this->service()->payments($order['order_id']), 'payment_number'));

        $page = $this->service()->listPayments(['order_name' => ltrim($order['order_name'], '#')], null, 1);
        $this->assertCount(1, $page['rows']);
        $this->assertTrue($page['has_next_page']);
        $this->assertSame('200.00', $page['rows'][0]['amount']);
        $next = $this->service()->listPayments(['order_name' => $order['order_name']], $page['next_cursor'], 1);
        $this->assertSame('100.00', $next['rows'][0]['amount']);
        $this->assertFalse($next['has_next_page']);
    }

    public function test_the_database_guards_the_ledger(): void
    {
        $order = $this->order('1000');
        $posted = $this->pay($order, '100');
        $pid = $posted['payment']['id'];
        $rid = $posted['receivable']['id'];
        $this->assertStringContainsString('never deleted', $this->failure(fn () => self::$db->statement("DELETE FROM leela_inward_payments WHERE id = '$pid'")));
        $this->assertStringContainsString('immutable', $this->failure(fn () => self::$db->statement("UPDATE leela_inward_payments SET amount = 5 WHERE id = '$pid'")));
        $this->assertStringContainsString('never deleted', $this->failure(fn () => self::$db->statement("DELETE FROM leela_order_receivables WHERE id = '$rid'")));
        $this->assertStringContainsString('maintained from inward payments', $this->failure(fn () => self::$db->statement("UPDATE leela_order_receivables SET amount_received = 1000 WHERE id = '$rid'")));
        // The flag the payments triggers set is consumed by one row update, so it cannot be left behind.
        self::$db->statement("UPDATE leela_inward_payments SET notes = 'x' WHERE id = '$pid'");
        $this->assertStringContainsString('maintained from inward payments', $this->failure(fn () => self::$db->statement("UPDATE leela_order_receivables SET last_payment_at = NULL WHERE id = '$rid'")));
        // A voided payment is frozen.
        self::$db->statement("UPDATE leela_inward_payments SET voided_at = NOW(3), voided_by = 'x', void_reason = 'y' WHERE id = '$pid'");
        $this->assertStringContainsString('immutable', $this->failure(fn () => self::$db->statement("UPDATE leela_inward_payments SET notes = 'z' WHERE id = '$pid'")));
        $this->assertSame('0.00', $this->service()->receivable($order['order_id'])['amount_received']);
    }
}
