<?php

namespace Leela\Ops\Tests\Shopify;

use Leela\Ops\Shopify\Gid;
use Leela\Ops\Shopify\ShopifyMirror;
use Leela\Ops\Shopify\ShopifyOutbox;
use Leela\Ops\Shopify\WebhookInbox;
use Leela\Support\ValidationError;
use PHPUnit\Framework\TestCase;

/** No database. */
final class ShopifyUnitTest extends TestCase
{
    public function test_gids(): void
    {
        $this->assertTrue(Gid::is('gid://shopify/Order/12', 'Order'));
        $this->assertFalse(Gid::is('gid://shopify/Order/12', 'DraftOrder'));
        $this->assertFalse(Gid::is('gid://shopify/Order/012'));
        $this->assertSame('Order', Gid::type('gid://shopify/Order/12'));
        $this->assertSame('gid://shopify/Order/12', Gid::from('Order', 12));
        $this->assertSame('gid://shopify/Order/12', Gid::from('Order', 'gid://shopify/Order/12'));
        $this->assertNull(Gid::from('Order', 'abc'));
        $this->expectException(ValidationError::class);
        Gid::assert('Order', 'gid://shopify/Customer/1');
    }

    public function test_hmac(): void
    {
        $body = '{"id":1}';
        $good = base64_encode(hash_hmac('sha256', $body, 'secret', true));
        $this->assertTrue(WebhookInbox::verifyHmac($body, $good, 'secret'));
        $this->assertFalse(WebhookInbox::verifyHmac($body.' ', $good, 'secret'));
        $this->assertFalse(WebhookInbox::verifyHmac($body, $good, 'other'));
        $this->assertFalse(WebhookInbox::verifyHmac($body, null, 'secret'));
        $this->assertFalse(WebhookInbox::verifyHmac($body, $good, ''));
    }

    public function test_topics_and_resource_ids(): void
    {
        $this->assertSame('orders/updated', WebhookInbox::normalizeTopic('ORDERS_UPDATED'));
        $this->assertSame('draft_orders/update', WebhookInbox::normalizeTopic('DRAFT_ORDERS_UPDATE'));
        $this->assertSame('orders/create', WebhookInbox::normalizeTopic(' Orders/Create '));
        $this->assertSame('gid://shopify/Order/7', WebhookInbox::resourceGidFor('orders/create', ['id' => 7, 'admin_graphql_api_id' => 'gid://shopify/Order/7']));
        $this->assertSame('gid://shopify/Order/7', WebhookInbox::resourceGidFor('orders/delete', ['id' => 7]));
        $this->assertSame('gid://shopify/Order/9', WebhookInbox::resourceGidFor('refunds/create', ['id' => 3, 'order_id' => 9]));
        $this->assertSame('gid://shopify/DraftOrder/4', WebhookInbox::resourceGidFor('draft_orders/update', ['id' => '4']));
        $this->assertSame('gid://shopify/Customer/5', WebhookInbox::resourceGidFor('customers/redact', ['customer' => ['id' => 5]]));
        $this->assertNull(WebhookInbox::resourceGidFor('products/update', ['id' => 1]));
    }

    public function test_order_normalisation(): void
    {
        $node = ShopifyNodes::order(1001, '2026-12-01T06:00:00+05:30', [['gid://shopify/ProductVariant/5', 2, '50'], [null, 1, '5.5']],
            ['customer' => ['id' => 'gid://shopify/Customer/77']]);
        $row = ShopifyMirror::orderRow($node);
        $this->assertSame(1001, $row['order_number']);
        $this->assertSame('2026-12-01 00:30:00.000', $row['shopify_updated_at'], 'times are stored in UTC');
        $this->assertSame('105.00', $row['total_price']);
        $this->assertSame('37 - Andhra Pradesh', $row['place_of_supply']);
        $this->assertSame('gid://shopify/Customer/77', $row['customer_shopify_gid']);
        $this->assertSame(1, $row['taxes_included']);
        $this->assertArrayNotHasKey('lineItems', json_decode($row['raw'], true));

        $lines = ShopifyMirror::orderLines($node);
        $this->assertCount(2, $lines);
        $this->assertSame([0, 1], array_column($lines, 'position'));
        $this->assertSame('50.00', $lines[0]['unit_price']);
        $this->assertNull($lines[1]['variant_shopify_gid'], 'a custom line has no variant');
        $this->assertSame([['title' => 'IGST', 'rate' => 5, 'amount' => '2.50']], json_decode($lines[0]['tax_lines'], true));

        $node['lineItems']['complete'] = false;
        $this->expectException(ValidationError::class);
        ShopifyMirror::orderLines($node);
    }

    public function test_retry_delay(): void
    {
        $this->assertSame(30, ShopifyOutbox::retryDelay(1));
        $this->assertSame(60, ShopifyOutbox::retryDelay(2));
        $this->assertSame(3600, ShopifyOutbox::retryDelay(20));
    }
}
