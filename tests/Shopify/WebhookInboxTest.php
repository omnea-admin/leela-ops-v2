<?php

namespace Leela\Ops\Tests\Shopify;

use Leela\Ops\Shopify\ShopifyApiError;
use Leela\Ops\Shopify\ShopifyMirror;
use Leela\Ops\Shopify\WebhookInbox;
use Leela\Ops\Tests\DatabaseTestCase;
use Leela\Support\ValidationError;

final class WebhookInboxTest extends DatabaseTestCase
{
    private function inbox(): WebhookInbox
    {
        return new WebhookInbox(self::$db);
    }

    private function hook(string $topic, array $payload, ?string $id = null): array
    {
        return $this->inbox()->record(['webhook_id' => $id ?? bin2hex(random_bytes(8)), 'topic' => $topic, 'payload' => $payload,
            'triggered_at' => '2026-12-01T06:00:00Z', 'api_version' => '2025-10']);
    }

    public function test_a_webhook_is_stored_once(): void
    {
        $first = $this->hook('ORDERS_CREATE', ['id' => 2001, 'updated_at' => '2026-12-01T06:00:00Z'], 'wh-dup-1');
        $this->assertFalse($first['duplicate']);
        $this->assertSame('orders/create', $first['event']['topic']);
        $this->assertSame('gid://shopify/Order/2001', $first['event']['resource_gid']);
        $this->assertSame('received', $first['event']['status']);

        $again = $this->hook('orders/create', ['id' => 2001], 'wh-dup-1');
        $this->assertTrue($again['duplicate']);
        $this->assertSame($first['event']['id'], $again['event']['id']);
        $this->assertSame(1, self::$db->table('leela_shopify_webhook_events')->where('webhook_id', 'wh-dup-1')->count());
        $this->assertContains($first['event']['id'], $this->inbox()->pending());

        $this->assertThrows(ValidationError::class, '/webhook id/', fn () => $this->inbox()->record(['webhook_id' => ' ', 'topic' => 'orders/create']));
    }

    public function test_processing_refetches_and_mirrors(): void
    {
        $shopify = new ShopifyNodes;
        $shopify->objects['gid://shopify/Order/2002'] = ShopifyNodes::order(2002, '2026-12-01T06:00:00Z', [[null, 1, '10']]);
        $event = $this->hook('orders/create', ['id' => 2002, 'updated_at' => '2026-12-01T06:00:00Z', 'total_price' => '0.01'])['event'];

        $result = $this->inbox()->process($event['id'], $shopify);
        $this->assertSame(['status' => 'processed', 'outcome' => 'created'], $result);
        $this->assertSame('105.00', (new ShopifyMirror(self::$db))->order('gid://shopify/Order/2002')['total_price'], 'the fetched object wins over the payload');
        $this->assertSame('processed', $this->inbox()->event($event['id'])['status']);
        $this->assertNotContains($event['id'], $this->inbox()->pending());

        $this->assertSame('processed', $this->inbox()->process($event['id'], $shopify)['status']);
        $this->assertSame(1, $shopify->calls, 'a processed event is never processed again');
    }

    public function test_stale_deleted_and_unsupported_events(): void
    {
        $shopify = new ShopifyNodes;
        $shopify->objects['gid://shopify/Order/2003'] = ShopifyNodes::order(2003, '2026-12-01T08:00:00Z');
        $this->inbox()->process($this->hook('orders/updated', ['id' => 2003])['event']['id'], $shopify);

        $late = $this->hook('orders/updated', ['id' => 2003, 'updated_at' => '2026-12-01T07:00:00Z'])['event'];
        $this->assertSame(['status' => 'ignored', 'reason' => 'stale'], $this->inbox()->process($late['id'], $shopify));
        $this->assertSame(1, $shopify->calls, 'a stale event does not call Shopify');

        unset($shopify->objects['gid://shopify/Order/2003']);
        $deleted = $this->hook('orders/delete', ['id' => 2003])['event'];
        $this->assertSame(['status' => 'processed', 'outcome' => 'tombstoned'], $this->inbox()->process($deleted['id'], $shopify));
        $this->assertNotNull((new ShopifyMirror(self::$db))->order('gid://shopify/Order/2003')['deleted_at']);

        $product = $this->hook('products/update', ['id' => 5])['event'];
        $this->assertSame('ignored', $this->inbox()->process($product['id'], $shopify)['status']);
        $redact = $this->hook('customers/redact', ['customer' => ['id' => 5]])['event'];
        $this->assertSame(['status' => 'ignored', 'reason' => 'follow-up'], $this->inbox()->process($redact['id'], $shopify));
    }

    public function test_failures_are_recorded_and_retried(): void
    {
        $shopify = new ShopifyNodes;
        $shopify->failWith = new ShopifyApiError('Shopify answered HTTP 503.', retryable: true);
        $event = $this->hook('draft_orders/update', ['id' => 31])['event'];
        try {
            $this->inbox()->process($event['id'], $shopify);
            $this->fail('a retryable failure is re-thrown');
        } catch (ShopifyApiError) {
        }
        $stored = $this->inbox()->event($event['id']);
        $this->assertSame('failed', $stored['status']);
        $this->assertSame(1, $stored['attempts']);
        $this->assertStringContainsString('503', $stored['last_error']);
        $this->assertContains($event['id'], $this->inbox()->pending(), 'a failed event with attempts left is pending again');

        $shopify->failWith = null;
        $shopify->objects['gid://shopify/DraftOrder/31'] = ShopifyNodes::draft(31, '2026-12-01T06:00:00Z');
        $this->assertSame('processed', $this->inbox()->process($event['id'], $shopify)['status']);
        $this->assertSame(2, $this->inbox()->event($event['id'])['attempts']);

        $shopify->failWith = new ShopifyApiError('Shopify refused the request (HTTP 403).', retryable: false);
        $refused = $this->hook('draft_orders/update', ['id' => 32])['event'];
        $this->assertSame(['status' => 'failed', 'reason' => 'not retryable'], $this->inbox()->process($refused['id'], $shopify));
    }
}
