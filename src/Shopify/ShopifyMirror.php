<?php

namespace Leela\Ops\Shopify;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Leela\Support\Clock;
use Leela\Support\ValidationError;

/**
 * Writes Shopify orders and draft orders into the mirror tables (leela_orders, leela_order_lines, leela_draft_orders).
 *
 * Mirrors are a cache of Shopify. They are written ONLY from objects fetched from the Admin API (never from webhook
 * payloads), and a fetched object is applied only when it is at least as new as the stored row (shopify_updated_at).
 * A tombstoned row comes back only on a strictly newer fetch. So duplicate, late and out-of-order webhooks converge
 * on Shopify's newest state. No audit rows: nothing here is a Leela business decision.
 *
 * Customers and variants are linked by their Shopify id when Leela already has them; the Shopify id is always kept,
 * so a later relink() can fill the link.
 */
final class ShopifyMirror
{
    public const SOURCES = ['webhook', 'reconcile', 'live', 'import'];

    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * Apply an Order node as returned by AdminApiFetcher::ORDER_QUERY.
     *
     * @return array{outcome: string, id: string}  outcome: created | updated | resurrected | stale
     */
    public function applyOrder(array $node, string $source): array
    {
        $this->source($source);
        $row = self::orderRow($node);
        $lines = self::orderLines($node);

        return $this->db->transaction(function () use ($row, $lines, $source) {
            $existing = $this->locked('leela_orders', $row['shopify_gid']);
            $outcome = $this->guard($existing, $row['shopify_updated_at']);
            if ($outcome === 'stale') {
                return ['outcome' => 'stale', 'id' => $existing['id']];
            }
            $row['customer_id'] = $this->localId('leela_customers', $row['customer_shopify_gid']);
            $row += ['synced_at' => Clock::now(), 'sync_source' => $source, 'deleted_at' => null];
            if ($existing === null) {
                $id = (string) Str::uuid();
                $this->db->table('leela_orders')->insert(['id' => $id] + $row);
            } else {
                $id = $existing['id'];
                $this->db->table('leela_orders')->where('id', $id)->update($row);
                $this->db->table('leela_order_lines')->where('order_id', $id)->delete();
            }
            $variantIds = $this->localIds('leela_product_variants', array_column($lines, 'variant_shopify_gid'));
            foreach ($lines as $line) {
                $this->db->table('leela_order_lines')->insert(['id' => (string) Str::uuid(), 'order_id' => $id,
                    'variant_id' => $variantIds[$line['variant_shopify_gid']] ?? null] + $line);
            }
            $this->db->table('leela_draft_orders')->where('order_shopify_gid', $row['shopify_gid'])->whereNull('order_id')->update(['order_id' => $id]);

            return ['outcome' => $outcome, 'id' => $id];
        });
    }

    /** @return array{outcome: string, id: string} */
    public function applyDraftOrder(array $node, string $source): array
    {
        $this->source($source);
        $row = self::draftOrderRow($node);

        return $this->db->transaction(function () use ($row, $source) {
            $existing = $this->locked('leela_draft_orders', $row['shopify_gid']);
            $outcome = $this->guard($existing, $row['shopify_updated_at']);
            if ($outcome === 'stale') {
                return ['outcome' => 'stale', 'id' => $existing['id']];
            }
            $row['customer_id'] = $this->localId('leela_customers', $row['customer_shopify_gid']);
            $row['order_id'] = $row['order_shopify_gid'] === null ? null
                : $this->db->table('leela_orders')->where('shopify_gid', $row['order_shopify_gid'])->value('id');
            $row += ['synced_at' => Clock::now(), 'sync_source' => $source, 'deleted_at' => null];
            if ($existing === null) {
                $id = (string) Str::uuid();
                $this->db->table('leela_draft_orders')->insert(['id' => $id] + $row);
            } else {
                $id = $existing['id'];
                $this->db->table('leela_draft_orders')->where('id', $id)->update($row);
            }

            return ['outcome' => $outcome, 'id' => $id];
        });
    }

    /**
     * Shopify no longer has the object. shopify_updated_at is raised to the time the deletion was seen, so a fetch
     * captured before the deletion cannot bring the row back.
     *
     * @return bool whether a live row was tombstoned
     */
    public function tombstone(string $gid, string $source): bool
    {
        $this->source($source);
        $table = match (Gid::type($gid)) {
            'Order' => 'leela_orders', 'DraftOrder' => 'leela_draft_orders',
            default => throw new ValidationError('Only orders and draft orders are mirrored.', 'shopify_gid', 'not_mirrored'),
        };
        $now = Clock::now();

        return $this->db->table($table)->where('shopify_gid', $gid)->whereNull('deleted_at')->update([
            'deleted_at' => $now, 'synced_at' => $now, 'sync_source' => $source,
            'shopify_updated_at' => $this->db->raw('GREATEST(COALESCE(shopify_updated_at, '.$this->db->getPdo()->quote($now).'), '.$this->db->getPdo()->quote($now).')'),
        ]) > 0;
    }

    /** True when the mirror already holds a live row strictly newer than $updatedAt (an ISO time from a webhook). */
    public function isNewerThan(string $gid, ?string $updatedAt): bool
    {
        $table = match (Gid::type($gid)) { 'Order' => 'leela_orders', 'DraftOrder' => 'leela_draft_orders', default => null };
        $announced = self::time($updatedAt);
        if ($table === null || $announced === null) {
            return false;
        }

        return $this->db->table($table)->where('shopify_gid', $gid)->whereNull('deleted_at')->where('shopify_updated_at', '>', $announced)->exists();
    }

    /** Fill customer and variant links that were unknown when the rows were mirrored. @return int rows linked */
    public function relink(): int
    {
        $n = $this->db->update('UPDATE leela_orders o JOIN leela_customers c ON c.shopify_gid = o.customer_shopify_gid AND c.deleted_at IS NULL
            SET o.customer_id = c.id WHERE o.customer_id IS NULL');
        $n += $this->db->update('UPDATE leela_draft_orders d JOIN leela_customers c ON c.shopify_gid = d.customer_shopify_gid AND c.deleted_at IS NULL
            SET d.customer_id = c.id WHERE d.customer_id IS NULL');
        $n += $this->db->update('UPDATE leela_order_lines l JOIN leela_product_variants v ON v.shopify_gid = l.variant_shopify_gid AND v.deleted_at IS NULL
            SET l.variant_id = v.id WHERE l.variant_id IS NULL');
        $n += $this->db->update('UPDATE leela_draft_orders d JOIN leela_orders o ON o.shopify_gid = d.order_shopify_gid
            SET d.order_id = o.id WHERE d.order_id IS NULL');

        return $n;
    }

    public function order(string $gid): ?array
    {
        $row = $this->db->table('leela_orders')->where('shopify_gid', $gid)->first();
        if ($row === null) {
            return null;
        }
        $row = (array) $row;
        $row['tags'] = json_decode($row['tags'], true);
        $row['lines'] = $this->db->table('leela_order_lines')->where('order_id', $row['id'])->orderBy('position')->get()
            ->map(function ($l) {
                $l = (array) $l;
                $l['tax_lines'] = json_decode($l['tax_lines'], true);
                $l['quantity'] = (int) $l['quantity'];
                $l['current_quantity'] = (int) $l['current_quantity'];

                return $l;
            })->all();

        return $row;
    }

    public function draftOrder(string $gid): ?array
    {
        $row = $this->db->table('leela_draft_orders')->where('shopify_gid', $gid)->first();

        return $row ? (array) $row : null;
    }

    // ------------------------------------------------------------------ normalise (pure)

    public static function orderRow(array $node): array
    {
        $name = trim((string) ($node['name'] ?? ''));
        if ($name === '') {
            throw new ValidationError('The Shopify order has no name.', 'name', 'missing_required_field');
        }
        $placedAt = self::time($node['createdAt'] ?? null);
        if ($placedAt === null) {
            throw new ValidationError('The Shopify order has no creation time.', 'placed_at', 'missing_required_field');
        }

        return [
            'shopify_gid' => Gid::assert('Order', $node['id'] ?? null),
            'name' => $name,
            'order_number' => preg_match('/^#?(\d{1,9})$/', $name, $m) ? (int) $m[1] : null,
            'customer_shopify_gid' => self::customerGid($node),
            'placed_at' => $placedAt,
            'processed_at' => self::time($node['processedAt'] ?? null),
            'cancelled_at' => self::time($node['cancelledAt'] ?? null),
            'cancel_reason' => self::text($node['cancelReason'] ?? null),
            'closed_at' => self::time($node['closedAt'] ?? null),
            'currency' => strtoupper((string) ($node['currencyCode'] ?? 'INR')),
            'subtotal_price' => self::money($node['subtotalPriceSet'] ?? null),
            'total_discounts' => self::money($node['totalDiscountsSet'] ?? null),
            'total_shipping' => self::money($node['totalShippingPriceSet'] ?? null),
            'total_tax' => self::money($node['totalTaxSet'] ?? null),
            'total_price' => self::money($node['totalPriceSet'] ?? null) ?? '0.00',
            'current_total_price' => self::money($node['currentTotalPriceSet'] ?? null) ?? self::money($node['totalPriceSet'] ?? null) ?? '0.00',
            'taxes_included' => isset($node['taxesIncluded']) ? (int) (bool) $node['taxesIncluded'] : null,
            'financial_status' => self::text($node['displayFinancialStatus'] ?? null),
            'fulfillment_status' => self::text($node['displayFulfillmentStatus'] ?? null),
            'place_of_supply' => self::text($node['placeOfSupply']['value'] ?? null),
            'source_name' => self::text($node['sourceName'] ?? null),
            'tags' => json_encode(array_values(array_map('strval', (array) ($node['tags'] ?? []))), JSON_UNESCAPED_UNICODE),
            'shipping_address' => isset($node['shippingAddress']) ? json_encode($node['shippingAddress'], JSON_UNESCAPED_UNICODE) : null,
            'billing_address' => isset($node['billingAddress']) ? json_encode($node['billingAddress'], JSON_UNESCAPED_UNICODE) : null,
            'shopify_updated_at' => self::time($node['updatedAt'] ?? null),
            'raw' => json_encode(array_diff_key($node, ['lineItems' => 1]), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];
    }

    /** @return array<int, array> line rows without id, order_id and variant_id */
    public static function orderLines(array $node): array
    {
        $nodes = $node['lineItems']['nodes'] ?? [];
        if (($node['lineItems']['complete'] ?? true) !== true) {
            throw new ValidationError('The order\'s line items were not fetched completely.', 'lineItems', 'incomplete');
        }
        $lines = [];
        foreach (array_values($nodes) as $position => $item) {
            $variantGid = $item['variant']['id'] ?? null;
            $lines[] = [
                'shopify_gid' => Gid::assert('LineItem', $item['id'] ?? null),
                'position' => $position,
                'variant_shopify_gid' => Gid::is($variantGid, 'ProductVariant') ? $variantGid : null,
                'product_shopify_gid' => Gid::is($item['product']['id'] ?? null, 'Product') ? $item['product']['id'] : null,
                'title' => mb_substr(trim((string) ($item['title'] ?? '')) ?: '(untitled)', 0, 255),
                'variant_title' => self::text($item['variantTitle'] ?? null),
                'sku' => self::text($item['sku'] ?? null),
                'quantity' => max(0, (int) ($item['quantity'] ?? 0)),
                'current_quantity' => max(0, (int) ($item['currentQuantity'] ?? $item['quantity'] ?? 0)),
                'unit_price' => self::money($item['originalUnitPriceSet'] ?? null) ?? '0.00',
                'discounted_unit_price' => self::money($item['discountedUnitPriceSet'] ?? null),
                'total_discount' => self::money($item['totalDiscountSet'] ?? null) ?? '0.00',
                'taxable' => isset($item['taxable']) ? (int) (bool) $item['taxable'] : null,
                'tax_lines' => json_encode(array_map(fn ($t) => [
                    'title' => $t['title'] ?? null,
                    'rate' => isset($t['ratePercentage']) ? (float) $t['ratePercentage'] : (isset($t['rate']) ? round((float) $t['rate'] * 100, 4) : null),
                    'amount' => self::money($t['priceSet'] ?? null),
                ], (array) ($item['taxLines'] ?? [])), JSON_UNESCAPED_UNICODE),
            ];
        }

        return $lines;
    }

    public static function draftOrderRow(array $node): array
    {
        $name = trim((string) ($node['name'] ?? ''));
        if ($name === '') {
            throw new ValidationError('The Shopify draft order has no name.', 'name', 'missing_required_field');
        }
        $createdAt = self::time($node['createdAt'] ?? null);
        if ($createdAt === null) {
            throw new ValidationError('The Shopify draft order has no creation time.', 'created_on_shopify_at', 'missing_required_field');
        }
        $orderGid = $node['order']['id'] ?? null;

        return [
            'shopify_gid' => Gid::assert('DraftOrder', $node['id'] ?? null),
            'name' => $name,
            'status' => self::text($node['status'] ?? null),
            'customer_shopify_gid' => self::customerGid($node),
            'order_shopify_gid' => Gid::is($orderGid, 'Order') ? $orderGid : null,
            'total_price' => self::money($node['totalPriceSet'] ?? null),
            'created_on_shopify_at' => $createdAt,
            'completed_at' => self::time($node['completedAt'] ?? null),
            'shopify_updated_at' => self::time($node['updatedAt'] ?? null),
            'raw' => json_encode($node, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];
    }

    /** An ISO 8601 time as a UTC datetime(3) string, or null. */
    public static function time(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
        } catch (\Exception) {
            return null;
        }
    }

    // ------------------------------------------------------------------ internals

    /** created | updated | resurrected | stale */
    private function guard(?array $existing, ?string $fetchedAt): string
    {
        if ($existing === null) {
            return 'created';
        }
        $storedAt = $existing['shopify_updated_at'];
        if ($existing['deleted_at'] === null) {
            return $storedAt === null || ($fetchedAt !== null && $fetchedAt >= $storedAt) ? 'updated' : 'stale';
        }

        return $storedAt === null || ($fetchedAt !== null && $fetchedAt > $storedAt) ? 'resurrected' : 'stale';
    }

    private function locked(string $table, string $gid): ?array
    {
        $row = $this->db->table($table)->where('shopify_gid', $gid)->lockForUpdate()->first(['id', 'shopify_updated_at', 'deleted_at']);
        if ($row === null) {
            return null;
        }
        $row = (array) $row;
        // datetime(3) comes back as "Y-m-d H:i:s.vvv"; keep the same shape for string comparison.
        $row['shopify_updated_at'] = $row['shopify_updated_at'] === null ? null : substr($row['shopify_updated_at'].'.000', 0, 23);

        return $row;
    }

    private function localId(string $table, ?string $gid): ?string
    {
        return $gid === null ? null : $this->db->table($table)->where('shopify_gid', $gid)->whereNull('deleted_at')->value('id');
    }

    /** @return array<string, string> gid => id */
    private function localIds(string $table, array $gids): array
    {
        $gids = array_values(array_unique(array_filter($gids)));

        return $gids === [] ? [] : $this->db->table($table)->whereIn('shopify_gid', $gids)->whereNull('deleted_at')->pluck('id', 'shopify_gid')->all();
    }

    private function source(string $source): void
    {
        if (! in_array($source, self::SOURCES, true)) {
            throw new \InvalidArgumentException("Unknown sync source $source.");
        }
    }

    private static function customerGid(array $node): ?string
    {
        $gid = $node['customer']['id'] ?? null;

        return Gid::is($gid, 'Customer') ? $gid : null;
    }

    private static function money(mixed $set): ?string
    {
        $amount = is_array($set) ? ($set['shopMoney']['amount'] ?? $set['amount'] ?? null) : null;

        return is_numeric($amount) ? number_format((float) $amount, 2, '.', '') : null;
    }

    private static function text(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
