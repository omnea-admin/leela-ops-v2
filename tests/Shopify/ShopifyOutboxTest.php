<?php

namespace Leela\Ops\Tests\Shopify;

use Leela\Ops\Shopify\ShopifyOutbox;
use Leela\Ops\Tests\DatabaseTestCase;
use Leela\Support\ConcurrentEditError;
use Leela\Support\ConflictError;
use Leela\Support\ValidationError;

final class ShopifyOutboxTest extends DatabaseTestCase
{
    private const ACTOR = 'user-1';

    private function outbox(): ShopifyOutbox
    {
        return new ShopifyOutbox(self::$db);
    }

    private function op(int $target, string $key, string $kind = 'draft_order.tag'): array
    {
        return ['kind' => $kind, 'target_gid' => "gid://shopify/DraftOrder/$target", 'payload' => ['tags' => ['ops']], 'idempotency_key' => $key];
    }

    /** Claim until the row with $id comes up (other tests may leave due rows behind). */
    private function claimRow(string $id, string $worker = 'w1'): array
    {
        self::$db->table('leela_shopify_outbox')->where('id', '<>', $id)->whereIn('status', ['pending', 'failed_retryable'])
            ->update(['next_attempt_at' => '2099-01-01 00:00:00.000', 'version' => self::$db->raw('version + 1')]);
        $row = $this->outbox()->claim($worker);
        $this->assertNotNull($row);
        $this->assertSame($id, $row['id']);

        return $row;
    }

    public function test_enqueue_is_idempotent_and_one_active_write_per_target(): void
    {
        $first = $this->outbox()->enqueue(self::ACTOR, $this->op(1, 'k-1'));
        $this->assertTrue($first['created']);
        $this->assertSame('pending', $first['row']['status']);
        $this->assertSame(['tags' => ['ops']], $first['row']['payload']);

        $again = $this->outbox()->enqueue(self::ACTOR, $this->op(1, 'k-1'));
        $this->assertFalse($again['created']);
        $this->assertSame($first['row']['id'], $again['row']['id']);

        $this->assertThrows(ConflictError::class, '/different operation/', fn () => $this->outbox()->enqueue(self::ACTOR, $this->op(2, 'k-1')));
        $this->assertThrows(ConflictError::class, '/must wait/', fn () => $this->outbox()->enqueue(self::ACTOR, $this->op(1, 'k-2')));
        $this->assertTrue($this->outbox()->enqueue(self::ACTOR, $this->op(1, 'k-3', 'draft_order.note'))['created'], 'another kind on the same target is independent');
        $this->assertThrows(ValidationError::class, '/Shopify id/', fn () => $this->outbox()->enqueue(self::ACTOR, ['kind' => 'x', 'target_gid' => 'nope', 'idempotency_key' => 'k-4']));
        $this->assertMatchesRegularExpression('/leela_shopify_outbox_active_uq/', $this->failure(fn () => self::$db->table('leela_shopify_outbox')->insert([
            'id' => '00000000-0000-4000-8000-000000000001', 'kind' => 'draft_order.tag', 'target_gid' => 'gid://shopify/DraftOrder/1', 'payload' => '{}',
            'idempotency_key' => 'raw-1', 'next_attempt_at' => '2026-12-01', 'created_at' => '2026-12-01', 'created_by' => 'x', 'updated_at' => '2026-12-01',
        ])));
    }

    public function test_claim_send_succeed_and_the_finished_row_is_frozen(): void
    {
        $row = $this->outbox()->enqueue(self::ACTOR, $this->op(10, 'k-10'))['row'];
        $claimed = $this->claimRow($row['id']);
        $this->assertSame('in_flight', $claimed['status']);
        $this->assertSame(1, $claimed['attempts']);
        $this->assertSame('w1', $claimed['leased_by']);
        $this->assertNull($this->outbox()->claim('w2'), 'nothing else is due');

        $sent = $this->outbox()->markSent($claimed);
        $this->assertNotNull($sent['remote_sent_at']);
        $this->assertThrows(ConcurrentEditError::class, '/changed meanwhile/', fn () => $this->outbox()->succeed($claimed), 'a stale version loses');

        $done = $this->outbox()->succeed($sent, ['draftOrder' => ['id' => 'gid://shopify/DraftOrder/10']]);
        $this->assertSame('succeeded', $done['status']);
        $this->assertNull($done['leased_by']);
        $this->assertTrue($this->outbox()->enqueue(self::ACTOR, $this->op(10, 'k-11'))['created'], 'a finished row no longer blocks the target');

        $this->assertMatchesRegularExpression('/finished shopify outbox row/', $this->failure(fn () => self::$db->table('leela_shopify_outbox')
            ->where('id', $row['id'])->update(['last_error' => 'x', 'version' => $done['version'] + 1])));
        $this->assertMatchesRegularExpression('/never deleted/', $this->failure(fn () => self::$db->table('leela_shopify_outbox')->where('id', $row['id'])->delete()));
    }

    public function test_the_version_must_rise_by_one_and_the_operation_cannot_change(): void
    {
        $row = $this->outbox()->enqueue(self::ACTOR, $this->op(20, 'k-20'))['row'];
        $table = fn () => self::$db->table('leela_shopify_outbox')->where('id', $row['id']);
        $this->assertMatchesRegularExpression('/raise version by exactly 1/', $this->failure(fn () => $table()->update(['last_error' => 'x'])));
        $this->assertMatchesRegularExpression('/operation of a shopify outbox row/', $this->failure(fn () => $table()->update(['payload' => '{"x":1}', 'version' => 2])));
    }

    public function test_failures_retry_with_backoff_then_fail_or_go_to_review(): void
    {
        $row = $this->outbox()->enqueue(self::ACTOR, $this->op(30, 'k-30'))['row'];
        $claimed = $this->claimRow($row['id']);
        $retry = $this->outbox()->fail($claimed, 'HTTP 503', retryable: true);
        $this->assertSame('failed_retryable', $retry['status']);
        $this->assertGreaterThan(gmdate('Y-m-d H:i:s'), $retry['next_attempt_at'], 'it waits before the next attempt');
        $this->assertNull($this->outbox()->claim('w1'), 'not due yet');

        self::$db->table('leela_shopify_outbox')->where('id', $row['id'])->update(['next_attempt_at' => '2000-01-01', 'version' => $retry['version'] + 1]);
        $claimed = $this->claimRow($row['id']);
        $this->assertSame(2, $claimed['attempts']);
        $this->assertSame('failed', $this->outbox()->fail($claimed, 'HTTP 422', retryable: false)['status']);

        // Sent, then failed: a non-idempotent write is not retried blindly.
        $row = $this->outbox()->enqueue(self::ACTOR, $this->op(31, 'k-31'))['row'];
        $sent = $this->outbox()->markSent($this->claimRow($row['id']));
        $review = $this->outbox()->fail($sent, 'timeout', retryable: true);
        $this->assertSame('needs_review', $review['status']);
        $this->assertStringContainsString('may already have reached Shopify', $review['last_error']);
        $this->assertSame([$row['id']], array_values(array_filter(array_column($this->outbox()->reviewQueue(), 'id'), fn ($id) => $id === $row['id'])));

        $this->assertThrows(ValidationError::class, '/succeeded or cancelled/', fn () => $this->outbox()->resolve(self::ACTOR, $row['id'], $review['version'], 'pending', 'x'));
        $resolved = $this->outbox()->resolve(self::ACTOR, $row['id'], $review['version'], 'succeeded', 'Checked Shopify: the tag is there.');
        $this->assertSame('succeeded', $resolved['status']);
        $this->assertSame(self::ACTOR, $resolved['resolved_by']);
        $this->assertSame(1, self::$db->table('audit_log')->where('entity_id', $row['id'])->where('action', 'resolve')->count());
    }

    public function test_expired_leases_are_recovered_and_pending_work_can_be_cancelled(): void
    {
        $never = $this->outbox()->enqueue(self::ACTOR, $this->op(40, 'k-40'))['row'];
        $claimed = $this->claimRow($never['id']);
        self::$db->table('leela_shopify_outbox')->where('id', $never['id'])->update(['lease_until' => '2000-01-01', 'version' => $claimed['version'] + 1]);

        $maybe = $this->outbox()->enqueue(self::ACTOR, $this->op(41, 'k-41'))['row'];
        $sent = $this->outbox()->markSent($this->claimRow($maybe['id']));
        self::$db->table('leela_shopify_outbox')->where('id', $maybe['id'])->update(['lease_until' => '2000-01-01', 'version' => $sent['version'] + 1]);

        $this->assertSame(2, $this->outbox()->recoverExpired());
        $this->assertSame('pending', $this->outbox()->row($never['id'])['status'], 'never sent: simply re-queued');
        $this->assertSame('needs_review', $this->outbox()->row($maybe['id'])['status'], 'maybe sent: a person checks');

        $pending = $this->outbox()->row($never['id']);
        $this->assertThrows(ValidationError::class, '/Say why/', fn () => $this->outbox()->cancel(self::ACTOR, $never['id'], $pending['version'], ' '));
        $cancelled = $this->outbox()->cancel(self::ACTOR, $never['id'], $pending['version'], 'Draft was deleted.');
        $this->assertSame('cancelled', $cancelled['status']);
        $this->assertThrows(ConflictError::class, '/cannot be changed now/', fn () => $this->outbox()->cancel(self::ACTOR, $never['id'], $cancelled['version'], 'again'));
    }
}
