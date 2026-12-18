<?php

namespace Leela\Ops\Tests\Shopify;

use Leela\Ops\Catalog\ProductService;
use Leela\Ops\Catalog\VariantService;
use Leela\Ops\People\CustomerService;
use Leela\Ops\Shopify\ShopifyMirror;
use Leela\Ops\Tests\DatabaseTestCase;

final class ShopifyMirrorTest extends DatabaseTestCase
{
    private const ACTOR = 'user-1';

    private function mirror(): ShopifyMirror
    {
        return new ShopifyMirror(self::$db);
    }

    private function variant(string $gid): array
    {
        $p = (new ProductService(self::$db))->create(self::ACTOR, ['name' => 'Mirror product '.bin2hex(random_bytes(3))])['record'];

        return (new VariantService(self::$db))->create(self::ACTOR, ['product_id' => $p['id'], 'title' => 'Default', 'shopify_gid' => $gid])['record'];
    }

    public function test_an_order_is_mirrored_with_its_lines_and_links(): void
    {
        $variant = $this->variant('gid://shopify/ProductVariant/501');
        $customer = (new CustomerService(self::$db))->create(self::ACTOR, ['display_name' => 'Mirror Kiranam', 'shopify_gid' => 'gid://shopify/Customer/901'])['record'];
        $node = ShopifyNodes::order(1001, '2026-12-01T06:00:00Z', [['gid://shopify/ProductVariant/501', 2, '50'], ['gid://shopify/ProductVariant/999', 1, '5']],
            ['customer' => ['id' => 'gid://shopify/Customer/901']]);

        $result = $this->mirror()->applyOrder($node, 'webhook');
        $this->assertSame('created', $result['outcome']);
        $order = $this->mirror()->order('gid://shopify/Order/1001');
        $this->assertSame('#1001', $order['name']);
        $this->assertSame($customer['id'], $order['customer_id']);
        $this->assertSame('105.00', $order['current_total_price']);
        $this->assertSame(['ops'], $order['tags']);
        $this->assertCount(2, $order['lines']);
        $this->assertSame($variant['id'], $order['lines'][0]['variant_id']);
        $this->assertNull($order['lines'][1]['variant_id'], 'an unknown variant keeps only its Shopify id');
        $this->assertSame('gid://shopify/ProductVariant/999', $order['lines'][1]['variant_shopify_gid']);

        // A later variant import is picked up by relink().
        $this->variant('gid://shopify/ProductVariant/999');
        $this->assertGreaterThanOrEqual(1, $this->mirror()->relink());
        $this->assertNotNull($this->mirror()->order('gid://shopify/Order/1001')['lines'][1]['variant_id']);
    }

    public function test_only_newer_versions_are_applied_and_lines_are_replaced(): void
    {
        $m = $this->mirror();
        $m->applyOrder(ShopifyNodes::order(1002, '2026-12-01T06:00:00Z', [[null, 1, '10'], [null, 2, '20']]), 'webhook');

        $older = ShopifyNodes::order(1002, '2026-12-01T05:00:00Z', [[null, 9, '99']]);
        $this->assertSame('stale', $m->applyOrder($older, 'webhook')['outcome']);
        $this->assertCount(2, $m->order('gid://shopify/Order/1002')['lines']);

        $same = ShopifyNodes::order(1002, '2026-12-01T06:00:00Z', [[null, 1, '10'], [null, 2, '20']]);
        $this->assertSame('updated', $m->applyOrder($same, 'reconcile')['outcome'], 'the same version is re-applied (idempotent)');

        $edited = ShopifyNodes::order(1002, '2026-12-01T07:00:00Z', [[null, 3, '10']], ['currentTotalPriceSet' => ShopifyNodes::money('30.00')]);
        $this->assertSame('updated', $m->applyOrder($edited, 'webhook')['outcome']);
        $order = $m->order('gid://shopify/Order/1002');
        $this->assertSame('30.00', $order['current_total_price']);
        $this->assertCount(1, $order['lines']);
        $this->assertSame(3, $order['lines'][0]['quantity']);
    }

    public function test_tombstone_and_resurrection(): void
    {
        $m = $this->mirror();
        $m->applyOrder(ShopifyNodes::order(1003, '2026-12-01T06:00:00Z'), 'webhook');
        $this->assertTrue($m->tombstone('gid://shopify/Order/1003', 'webhook'));
        $this->assertFalse($m->tombstone('gid://shopify/Order/1003', 'webhook'), 'already tombstoned');
        $this->assertNotNull($m->order('gid://shopify/Order/1003')['deleted_at']);

        $this->assertSame('stale', $m->applyOrder(ShopifyNodes::order(1003, '2026-12-01T06:00:00Z'), 'reconcile')['outcome'], 'a fetch from before the delete cannot bring it back');
        $this->assertSame('resurrected', $m->applyOrder(ShopifyNodes::order(1003, '2099-01-01T00:00:00Z'), 'reconcile')['outcome']);
        $this->assertNull($m->order('gid://shopify/Order/1003')['deleted_at']);
    }

    public function test_a_draft_is_linked_to_its_order_in_either_order(): void
    {
        $m = $this->mirror();
        // Draft first, order later.
        $m->applyDraftOrder(ShopifyNodes::draft(11, '2026-12-01T06:00:00Z', 1004), 'webhook');
        $this->assertNull($m->draftOrder('gid://shopify/DraftOrder/11')['order_id']);
        $order = $m->applyOrder(ShopifyNodes::order(1004, '2026-12-01T06:00:00Z'), 'webhook');
        $this->assertSame($order['id'], $m->draftOrder('gid://shopify/DraftOrder/11')['order_id']);

        // Order first, draft later.
        $order = $m->applyOrder(ShopifyNodes::order(1005, '2026-12-01T06:00:00Z'), 'webhook');
        $m->applyDraftOrder(ShopifyNodes::draft(12, '2026-12-01T06:00:00Z', 1005), 'webhook');
        $draft = $m->draftOrder('gid://shopify/DraftOrder/12');
        $this->assertSame($order['id'], $draft['order_id']);
        $this->assertSame('COMPLETED', $draft['status']);
        $this->assertSame('#D12', $draft['name']);
    }

    public function test_database_rules(): void
    {
        $now = '2026-12-01 00:00:00.000';
        $insert = fn (array $row) => self::$db->table('leela_orders')->insert(array_merge([
            'id' => '00000000-0000-4000-8000-'.str_pad((string) random_int(1, 999999999), 12, '0', STR_PAD_LEFT), 'shopify_gid' => 'gid://shopify/Order/'.random_int(100000, 999999),
            'name' => '#X'.random_int(1, 999999), 'placed_at' => $now, 'currency' => 'INR', 'total_price' => 1, 'current_total_price' => 1,
            'synced_at' => $now, 'sync_source' => 'import',
        ], $row));
        $this->assertMatchesRegularExpression('/leela_orders_gid_check/', $this->failure(fn () => $insert(['shopify_gid' => 'gid://shopify/DraftOrder/1'])));
        $this->assertMatchesRegularExpression('/leela_orders_money_check/', $this->failure(fn () => $insert(['total_price' => -1])));
        $this->assertMatchesRegularExpression('/leela_orders_name_check/', $this->failure(fn () => $insert(['name' => ' '])));
    }
}
