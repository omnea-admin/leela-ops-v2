<?php

namespace Leela\Ops\Tests\Shopify;

use Leela\Ops\Shopify\ShopifyFetcher;

/** Admin API shaped test data, and a fetcher that serves it. */
final class ShopifyNodes implements ShopifyFetcher
{
    /** @var array<string, ?array> */
    public array $objects = [];

    public int $calls = 0;

    public ?\Throwable $failWith = null;

    public function fetch(string $gid): ?array
    {
        $this->calls++;
        if ($this->failWith !== null) {
            throw $this->failWith;
        }

        return $this->objects[$gid] ?? null;
    }

    public static function money(string $amount): array
    {
        return ['shopMoney' => ['amount' => $amount, 'currencyCode' => 'INR']];
    }

    public static function order(int $n, string $updatedAt, array $lines = [], array $extra = []): array
    {
        $items = [];
        foreach ($lines as $i => [$variantGid, $qty, $price]) {
            $items[] = [
                'id' => 'gid://shopify/LineItem/'.($n * 100 + $i + 1), 'title' => "Item $i", 'variantTitle' => 'Default', 'sku' => "SKU-$i",
                'quantity' => $qty, 'currentQuantity' => $qty, 'taxable' => true,
                'variant' => $variantGid ? ['id' => $variantGid] : null, 'product' => ['id' => 'gid://shopify/Product/'.($n * 10 + $i + 1)],
                'originalUnitPriceSet' => self::money($price), 'discountedUnitPriceSet' => self::money($price), 'totalDiscountSet' => self::money('0'),
                'taxLines' => [['title' => 'IGST', 'rate' => 0.05, 'ratePercentage' => 5.0, 'priceSet' => self::money('2.50')]],
            ];
        }

        return array_merge([
            'id' => "gid://shopify/Order/$n", 'name' => "#$n", 'createdAt' => '2026-12-01T05:30:00Z', 'processedAt' => '2026-12-01T05:30:00Z',
            'updatedAt' => $updatedAt, 'cancelledAt' => null, 'closedAt' => null, 'currencyCode' => 'INR', 'taxesIncluded' => true,
            'tags' => ['ops'], 'sourceName' => 'shopify_draft_order', 'displayFinancialStatus' => 'PENDING', 'displayFulfillmentStatus' => 'UNFULFILLED',
            'customer' => null, 'totalPriceSet' => self::money('105.00'), 'currentTotalPriceSet' => self::money('105.00'), 'totalTaxSet' => self::money('5.00'),
            'placeOfSupply' => ['value' => '37 - Andhra Pradesh'],
            'lineItems' => ['nodes' => $items, 'complete' => true],
        ], $extra);
    }

    public static function draft(int $n, string $updatedAt, ?int $orderNumber = null, array $extra = []): array
    {
        return array_merge([
            'id' => "gid://shopify/DraftOrder/$n", 'name' => "#D$n", 'status' => $orderNumber ? 'COMPLETED' : 'OPEN',
            'createdAt' => '2026-12-01T04:00:00Z', 'updatedAt' => $updatedAt, 'completedAt' => $orderNumber ? $updatedAt : null,
            'customer' => null, 'order' => $orderNumber ? ['id' => "gid://shopify/Order/$orderNumber"] : null, 'totalPriceSet' => self::money('105.00'),
        ], $extra);
    }
}
