<?php

namespace Leela\Ops\Shopify;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Leela\Support\Clock;
use Leela\Support\ValidationError;

/**
 * Shopify webhooks: verify, store once, process once.
 *
 * Receipt: the route verifies the HMAC (verifyHmac), calls record() (one row per X-Shopify-Webhook-Id, a redelivery
 * is a duplicate) and answers 200; on a storage failure it answers 500 so Shopify redelivers.
 * Processing: process() treats the payload only as a trigger. It re-fetches the object from the Admin API and hands
 * it to ShopifyMirror, which keeps the newest version. So duplicate, late and out-of-order deliveries are harmless.
 */
final class WebhookInbox
{
    /** Topics mirrored in Phase 4a, and the object each one re-fetches. */
    public const SYNC_TOPICS = [
        'orders/create' => 'Order', 'orders/updated' => 'Order', 'orders/paid' => 'Order', 'orders/cancelled' => 'Order',
        'orders/fulfilled' => 'Order', 'orders/partially_fulfilled' => 'Order', 'orders/edited' => 'Order', 'orders/delete' => 'Order',
        'refunds/create' => 'Order',
        'draft_orders/create' => 'DraftOrder', 'draft_orders/update' => 'DraftOrder', 'draft_orders/delete' => 'DraftOrder',
    ];

    /** Stored for a person to follow up; Leela business data is never deleted automatically. */
    public const COMPLIANCE_TOPICS = ['customers/data_request', 'customers/redact', 'shop/redact'];

    public const MAX_ATTEMPTS = 8;

    public function __construct(private readonly ConnectionInterface $db, private readonly ?ShopifyMirror $mirror = null) {}

    /** Constant-time check of X-Shopify-Hmac-Sha256 against the raw request body. */
    public static function verifyHmac(string $rawBody, ?string $header, string $secret): bool
    {
        if ($header === null || $header === '' || $secret === '') {
            return false;
        }

        return hash_equals(base64_encode(hash_hmac('sha256', $rawBody, $secret, true)), trim($header));
    }

    /** "ORDERS_UPDATED" or "orders/updated" -> "orders/updated". */
    public static function normalizeTopic(string $topic): string
    {
        $text = strtolower(trim($topic));
        if (str_contains($text, '/')) {
            return $text;
        }
        foreach ([...array_keys(self::SYNC_TOPICS), ...self::COMPLIANCE_TOPICS, 'app/uninstalled', 'app/scopes_update'] as $known) {
            if (str_replace('/', '_', $known) === $text) {
                return $known;
            }
        }

        return $text;
    }

    /** The Shopify id of the object a webhook is about, or null. */
    public static function resourceGidFor(string $topic, array $payload): ?string
    {
        $topic = self::normalizeTopic($topic);
        if ($topic === 'refunds/create') {
            return Gid::from('Order', $payload['order_id'] ?? null);
        }
        if ($topic === 'customers/redact' || $topic === 'customers/data_request') {
            return Gid::from('Customer', $payload['customer']['id'] ?? null);
        }
        $type = self::SYNC_TOPICS[$topic] ?? null;
        if ($type === null) {
            return null;
        }

        return Gid::from($type, $payload['admin_graphql_api_id'] ?? null) ?? Gid::from($type, $payload['id'] ?? null);
    }

    /**
     * Store a verified webhook once.
     *
     * @param  array  $w  webhook_id, topic, payload (array), event_id?, api_version?, triggered_at?
     * @return array{event: array, duplicate: bool}
     */
    public function record(array $w): array
    {
        $webhookId = trim((string) ($w['webhook_id'] ?? ''));
        if ($webhookId === '') {
            throw new ValidationError('The webhook id (X-Shopify-Webhook-Id) is required.', 'webhook_id', 'missing_required_field');
        }
        $topic = self::normalizeTopic((string) ($w['topic'] ?? ''));
        $payload = is_array($w['payload'] ?? null) ? $w['payload'] : [];
        $inserted = $this->db->table('leela_shopify_webhook_events')->insertOrIgnore([
            'id' => (string) Str::uuid(), 'webhook_id' => $webhookId, 'event_id' => $w['event_id'] ?? null, 'topic' => $topic,
            'api_version' => $w['api_version'] ?? null, 'resource_gid' => self::resourceGidFor($topic, $payload),
            'triggered_at' => ShopifyMirror::time($w['triggered_at'] ?? null),
            'payload' => json_encode($payload === [] ? new \stdClass : $payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'received_at' => Clock::now(),
        ]);

        return ['event' => $this->event($webhookId, byWebhookId: true), 'duplicate' => $inserted === 0];
    }

    /**
     * Process one stored event. A retryable failure is recorded and re-thrown, so the job runner retries it.
     *
     * @return array{status: string, outcome?: string, reason?: string}
     */
    public function process(string $eventId, ShopifyFetcher $fetcher): array
    {
        $event = $this->event($eventId);
        if ($event === null) {
            return ['status' => 'missing'];
        }
        if (in_array($event['status'], ['processed', 'ignored'], true)) {
            return ['status' => $event['status'], 'reason' => 'already done'];
        }
        if ($event['status'] === 'failed' && $event['attempts'] >= self::MAX_ATTEMPTS) {
            return ['status' => 'failed', 'reason' => 'max attempts'];
        }
        $topic = $event['topic'];
        if (in_array($topic, self::COMPLIANCE_TOPICS, true)) {
            $this->finish($event, 'ignored', "$topic recorded for follow-up");

            return ['status' => 'ignored', 'reason' => 'follow-up'];
        }
        $gid = $event['resource_gid'];
        if (! isset(self::SYNC_TOPICS[$topic]) || ! Gid::is($gid)) {
            $this->finish($event, 'ignored', 'topic not mirrored or resource id missing');

            return ['status' => 'ignored', 'reason' => 'unsupported'];
        }
        $mirror = $this->mirror ?? new ShopifyMirror($this->db);
        $isDelete = str_ends_with($topic, '/delete');
        if (! $isDelete && $mirror->isNewerThan($gid, $event['payload']['updated_at'] ?? null)) {
            $this->finish($event, 'ignored', 'stale: the mirror already holds a newer version');

            return ['status' => 'ignored', 'reason' => 'stale'];
        }
        try {
            $node = $fetcher->fetch($gid);
            if ($node === null) {
                $mirror->tombstone($gid, 'webhook');
                $outcome = 'tombstoned';
            } else {
                $outcome = (Gid::type($gid) === 'Order' ? $mirror->applyOrder($node, 'webhook') : $mirror->applyDraftOrder($node, 'webhook'))['outcome'];
            }
        } catch (\Throwable $error) {
            $this->finish($event, 'failed', mb_substr($error->getMessage(), 0, 2000));
            $retryable = ! ($error instanceof ShopifyApiError) || $error->retryable;
            if ($retryable && $event['attempts'] + 1 < self::MAX_ATTEMPTS) {
                throw $error;
            }

            return ['status' => 'failed', 'reason' => $retryable ? 'max attempts' : 'not retryable'];
        }
        $this->finish($event, 'processed');

        return ['status' => 'processed', 'outcome' => $outcome];
    }

    /** Ids of events still to process (received, or failed with attempts left), oldest first. @return string[] */
    public function pending(int $limit = 100): array
    {
        return $this->db->table('leela_shopify_webhook_events')
            ->where(fn ($q) => $q->where('status', 'received')->orWhere(fn ($q) => $q->where('status', 'failed')->where('attempts', '<', self::MAX_ATTEMPTS)))
            ->orderBy('received_at')->orderBy('id')->limit($limit)->pluck('id')->all();
    }

    public function event(string $id, bool $byWebhookId = false): ?array
    {
        $row = $this->db->table('leela_shopify_webhook_events')->where($byWebhookId ? 'webhook_id' : 'id', $id)->first();
        if ($row === null) {
            return null;
        }
        $row = (array) $row;
        $row['payload'] = json_decode($row['payload'], true);
        $row['attempts'] = (int) $row['attempts'];

        return $row;
    }

    /** Compare-and-set on attempts: a concurrent processor that already finished this event wins. */
    private function finish(array $event, string $status, ?string $error = null): bool
    {
        return $this->db->table('leela_shopify_webhook_events')
            ->where('id', $event['id'])->where('attempts', $event['attempts'])->whereIn('status', ['received', 'failed'])
            ->update([
                'status' => $status, 'attempts' => $event['attempts'] + 1, 'last_error' => $error,
                'processed_at' => in_array($status, ['processed', 'ignored'], true) ? Clock::now() : null,
            ]) === 1;
    }
}
