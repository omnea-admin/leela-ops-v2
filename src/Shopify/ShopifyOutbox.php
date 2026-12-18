<?php

namespace Leela\Ops\Shopify;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Leela\Support\Audit;
use Leela\Support\Clock;
use Leela\Support\ConcurrentEditError;
use Leela\Support\ConflictError;
use Leela\Support\NotFoundError;
use Leela\Support\ValidationError;

/**
 * Every write from Leela to Shopify goes through this outbox (port of leela-ops shopify/outbox.server.js).
 *
 *  1. enqueue() in the caller's transaction, so the business change and the outbox row commit together.
 *     Idempotent on idempotency_key. At most one unresolved row per (kind, target): a newer one waits.
 *  2. A worker claim()s a due row (pending / failed_retryable -> in_flight, with a lease). Zero rows = someone else.
 *  3. markSent() commits remote_sent_at just before the Shopify call.
 *  4. succeed() / fail() / needsReview() finish the attempt. Every transition is a compare-and-set on version, and
 *     the database trigger refuses any update that does not raise version by exactly 1 or touches a finished row.
 *  5. recoverExpired(): an expired lease with remote_sent_at NULL is re-queued; with remote_sent_at set the write may
 *     have happened, so it goes to needs_review (Phase 4a does not read Shopify back yet).
 *  6. needs_review is resolved only by a person (resolve()), and pending work can be cancelled (cancel()).
 *
 * Delivery is at least once for writes that are idempotent by construction, at most once then review for the rest.
 */
final class ShopifyOutbox
{
    public const UNRESOLVED = ['pending', 'in_flight', 'failed_retryable', 'needs_review'];

    public const FINISHED = ['succeeded', 'failed', 'cancelled'];

    public const LEASE_SECONDS = 120;

    public const MAX_ATTEMPTS = 8;

    public function __construct(private readonly ConnectionInterface $db) {}

    /** Seconds to wait after the Nth failed attempt: 30 s doubling, at most 1 hour. */
    public static function retryDelay(int $attempts): int
    {
        return min(3600, 30 * 2 ** max(0, $attempts - 1));
    }

    /**
     * @param  array  $op  kind, target_gid, payload (array), idempotency_key, expected_state?, next_attempt_at?
     * @return array{row: array, created: bool}
     */
    public function enqueue(string $actor, array $op): array
    {
        $kind = (string) ($op['kind'] ?? '');
        $target = (string) ($op['target_gid'] ?? '');
        $key = trim((string) ($op['idempotency_key'] ?? ''));
        if (! preg_match('/^[a-z][a-z0-9_.]*$/', $kind)) {
            throw new ValidationError('The outbox kind must be lower-case words joined by dots or underscores.', 'kind', 'invalid');
        }
        if (! Gid::is($target)) {
            throw new ValidationError('The target must be a Shopify id.', 'target_gid', 'invalid_gid');
        }
        if ($key === '') {
            throw new ValidationError('An idempotency key is required.', 'idempotency_key', 'missing_required_field');
        }

        return $this->db->transaction(function () use ($actor, $op, $kind, $target, $key) {
            $existing = $this->db->table('leela_shopify_outbox')->where('idempotency_key', $key)->first();
            if ($existing !== null) {
                $existing = $this->decode((array) $existing);
                if ($existing['kind'] !== $kind || $existing['target_gid'] !== $target) {
                    throw new ConflictError('This idempotency key was already used for a different operation.', 'idempotency_key', 'key_reused');
                }

                return ['row' => $existing, 'created' => false];
            }
            $active = $this->db->table('leela_shopify_outbox')->where('kind', $kind)->where('target_gid', $target)->whereIn('status', self::UNRESOLVED)->first(['id', 'status']);
            if ($active !== null) {
                throw new ConflictError("An unresolved $kind write ({$active->status}) already exists for this Shopify object; the new one must wait.", 'target_gid', 'active_operation');
            }
            $now = Clock::now();
            $id = (string) Str::uuid();
            try {
                $this->db->table('leela_shopify_outbox')->insert([
                    'id' => $id, 'kind' => $kind, 'target_gid' => $target, 'idempotency_key' => $key,
                    'payload' => json_encode($op['payload'] ?? new \stdClass, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'expected_state' => isset($op['expected_state']) ? json_encode($op['expected_state'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null,
                    'next_attempt_at' => $op['next_attempt_at'] ?? $now, 'created_at' => $now, 'created_by' => $actor, 'updated_at' => $now,
                ]);
            } catch (\Illuminate\Database\QueryException $error) {
                if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
                    throw new ConflictError('Another write for this Shopify object was queued at the same moment; try again.', 'target_gid', 'concurrent', $error);
                }
                throw $error;
            }
            $row = $this->row($id);
            Audit::write($this->db, $actor, 'leela_shopify_outbox', $id, 'create', null, $row);

            return ['row' => $row, 'created' => true];
        });
    }

    /** Claim the next due row for $worker, or null when nothing is due. */
    public function claim(string $worker, int $leaseSeconds = self::LEASE_SECONDS): ?array
    {
        return $this->db->transaction(function () use ($worker, $leaseSeconds) {
            $row = $this->db->selectOne(
                "SELECT id, version FROM leela_shopify_outbox WHERE status IN ('pending','failed_retryable') AND next_attempt_at <= ?
                 ORDER BY next_attempt_at, created_at LIMIT 1 FOR UPDATE SKIP LOCKED",
                [Clock::now()],
            );
            if ($row === null) {
                return null;
            }

            return $this->transition($row->id, (int) $row->version, [
                'status' => 'in_flight', 'leased_by' => $worker, 'lease_until' => self::later($leaseSeconds),
                'attempts' => $this->db->raw('attempts + 1'), 'remote_sent_at' => null,
            ], ['pending', 'failed_retryable']);
        });
    }

    /** Commit, before calling Shopify, that the write is about to be sent. Refused when the lease is lost. */
    public function markSent(array $row): array
    {
        return $this->transition($row['id'], $row['version'], ['remote_sent_at' => Clock::now()], ['in_flight'], $row['leased_by'], liveLease: true);
    }

    public function succeed(array $row, ?array $result = null, ?array $observedState = null): array
    {
        return $this->transition($row['id'], $row['version'], [
            'status' => 'succeeded', 'leased_by' => null, 'lease_until' => null, 'last_error' => null,
            'result' => $result === null ? null : json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'observed_state' => $observedState === null ? null : json_encode($observedState, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ], ['in_flight'], $row['leased_by']);
    }

    /**
     * A failed attempt. Retryable failures wait (retryDelay) until MAX_ATTEMPTS, then fail for good.
     * A failure after remote_sent_at of a write that is not idempotent goes to needs_review instead of a blind retry.
     */
    public function fail(array $row, string $error, bool $retryable, bool $idempotent = false): array
    {
        $error = mb_substr($error, 0, 2000);
        if ($row['remote_sent_at'] !== null && ! $idempotent) {
            return $this->needsReview($row, "The write may already have reached Shopify: $error");
        }
        $retry = $retryable && $row['attempts'] < self::MAX_ATTEMPTS;

        return $this->transition($row['id'], $row['version'], [
            'status' => $retry ? 'failed_retryable' : 'failed', 'leased_by' => null, 'lease_until' => null, 'last_error' => $error,
            'next_attempt_at' => $retry ? self::later(self::retryDelay($row['attempts'])) : $row['next_attempt_at'],
        ], ['in_flight'], $row['leased_by']);
    }

    public function needsReview(array $row, string $reason): array
    {
        return $this->transition($row['id'], $row['version'], [
            'status' => 'needs_review', 'leased_by' => null, 'lease_until' => null, 'last_error' => mb_substr($reason, 0, 2000),
        ], ['pending', 'in_flight', 'failed_retryable']);
    }

    /** In-flight rows whose lease ran out: re-queue (never sent) or review (maybe sent). @return int rows recovered */
    public function recoverExpired(): int
    {
        $count = 0;
        $expired = $this->db->table('leela_shopify_outbox')->where('status', 'in_flight')->where('lease_until', '<', Clock::now())->pluck('id');
        foreach ($expired as $id) {
            $row = $this->row($id);
            try {
                if ($row['remote_sent_at'] === null) {
                    $this->transition($id, $row['version'], ['status' => 'pending', 'leased_by' => null, 'lease_until' => null, 'next_attempt_at' => Clock::now()], ['in_flight']);
                } else {
                    $this->needsReview($row, 'The worker stopped after sending the write to Shopify; check Shopify before resolving.');
                }
                $count++;
            } catch (ConcurrentEditError) {
                // the worker finished it meanwhile
            }
        }

        return $count;
    }

    /** A person resolves a row under review: succeeded (it did happen) or cancelled (it must not happen). */
    public function resolve(string $actor, string $id, int $version, string $status, string $resolution, ?string $requestId = null): array
    {
        if (! in_array($status, ['succeeded', 'cancelled'], true)) {
            throw new ValidationError('Resolve as succeeded or cancelled.', 'status', 'invalid');
        }

        return $this->byPerson($actor, $id, $version, ['needs_review'], $status, $resolution, $requestId);
    }

    /** Cancel a write that has not been sent (pending, failed_retryable) or is under review. */
    public function cancel(string $actor, string $id, int $version, string $reason, ?string $requestId = null): array
    {
        return $this->byPerson($actor, $id, $version, ['pending', 'failed_retryable', 'needs_review'], 'cancelled', $reason, $requestId);
    }

    public function row(string $id): ?array
    {
        $row = $this->db->table('leela_shopify_outbox')->where('id', $id)->first();

        return $row ? $this->decode((array) $row) : null;
    }

    /** @return array<int, array> rows a person has to look at, oldest first */
    public function reviewQueue(): array
    {
        return $this->db->table('leela_shopify_outbox')->where('status', 'needs_review')->orderBy('updated_at')->get()
            ->map(fn ($r) => $this->decode((array) $r))->all();
    }

    private function byPerson(string $actor, string $id, int $version, array $from, string $status, string $resolution, ?string $requestId): array
    {
        $resolution = trim($resolution);
        if ($resolution === '') {
            throw new ValidationError('Say why.', 'resolution', 'missing_required_field');
        }

        return $this->db->transaction(function () use ($actor, $id, $version, $from, $status, $resolution, $requestId) {
            $before = $this->row($id) ?? throw new NotFoundError('This outbox row does not exist.');
            if (! in_array($before['status'], $from, true)) {
                throw new ConflictError("This write is {$before['status']} and cannot be changed now.", 'status', 'wrong_status');
            }
            $after = $this->transition($id, $version, [
                'status' => $status, 'resolved_by' => $actor, 'resolved_at' => Clock::now(), 'resolution' => mb_substr($resolution, 0, 2000),
                'leased_by' => null, 'lease_until' => null,
            ], $from);
            Audit::write($this->db, $actor, 'leela_shopify_outbox', $id, $status === 'cancelled' ? 'cancel' : 'resolve', $before, $after, $resolution, $requestId);

            return $after;
        });
    }

    /** Compare-and-set on version (and status, lease owner, live lease). Throws ConcurrentEditError when it lost. */
    private function transition(string $id, int $version, array $data, array $from, ?string $owner = null, bool $liveLease = false): array
    {
        $query = $this->db->table('leela_shopify_outbox')->where('id', $id)->where('version', $version)->whereIn('status', $from);
        if ($owner !== null) {
            $query->where('leased_by', $owner);
        }
        if ($liveLease) {
            $query->where('lease_until', '>', Clock::now());
        }
        $changed = $query->update($data + ['version' => $version + 1, 'updated_at' => Clock::now()]);
        if ($changed !== 1) {
            throw new ConcurrentEditError('This outbox row changed meanwhile (or the lease was lost); the newer state wins.');
        }

        return $this->row($id);
    }

    private static function later(int $seconds): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify("+$seconds seconds")->format('Y-m-d H:i:s.v');
    }

    private function decode(array $row): array
    {
        foreach (['payload', 'expected_state', 'observed_state', 'result'] as $column) {
            $row[$column] = $row[$column] === null ? null : json_decode($row[$column], true);
        }
        $row['attempts'] = (int) $row['attempts'];
        $row['version'] = (int) $row['version'];

        return $row;
    }
}
