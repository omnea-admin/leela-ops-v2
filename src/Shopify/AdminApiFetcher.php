<?php

namespace Leela\Ops\Shopify;

/** ShopifyFetcher over the Admin GraphQL API. Line items are paged until complete. */
final class AdminApiFetcher implements ShopifyFetcher
{
    private const MONEY = 'shopMoney { amount currencyCode }';

    public const LINE_PAGE = 100;

    public const ORDER_QUERY = <<<'GQL'
query MirrorOrder($id: ID!, $after: String) {
  order(id: $id) {
    id name createdAt processedAt updatedAt cancelledAt cancelReason closedAt currencyCode taxesIncluded tags sourceName
    displayFinancialStatus displayFulfillmentStatus
    customer { id }
    subtotalPriceSet { MONEY } totalDiscountsSet { MONEY } totalShippingPriceSet { MONEY }
    totalTaxSet { MONEY } totalPriceSet { MONEY } currentTotalPriceSet { MONEY }
    shippingAddress { address1 address2 city province provinceCode zip country countryCodeV2 phone }
    billingAddress { address1 address2 city province provinceCode zip country countryCodeV2 phone }
    placeOfSupply: metafield(namespace: "custom", key: "place_of_supply") { value }
    lineItems(first: PAGE, after: $after) {
      pageInfo { hasNextPage endCursor }
      nodes {
        id title variantTitle sku quantity currentQuantity taxable
        variant { id } product { id }
        originalUnitPriceSet { MONEY } discountedUnitPriceSet { MONEY } totalDiscountSet { MONEY }
        taxLines { title rate ratePercentage priceSet { MONEY } }
      }
    }
  }
}
GQL;

    public const DRAFT_ORDER_QUERY = <<<'GQL'
query MirrorDraftOrder($id: ID!) {
  draftOrder(id: $id) {
    id name status createdAt updatedAt completedAt
    customer { id } order { id } totalPriceSet { MONEY }
  }
}
GQL;

    public function __construct(private readonly AdminApiClient $client) {}

    public function fetch(string $gid): ?array
    {
        return match (Gid::type($gid)) {
            'Order' => $this->order($gid),
            'DraftOrder' => $this->client->query(self::q(self::DRAFT_ORDER_QUERY), ['id' => $gid])['draftOrder'] ?? null,
            default => throw new \InvalidArgumentException("Objects of this type are not mirrored: $gid"),
        };
    }

    private function order(string $gid): ?array
    {
        $order = null;
        $lines = [];
        $after = null;
        do {
            $data = $this->client->query(self::q(self::ORDER_QUERY), ['id' => $gid, 'after' => $after]);
            if (($data['order'] ?? null) === null) {
                return null;
            }
            $order ??= $data['order'];
            array_push($lines, ...$data['order']['lineItems']['nodes']);
            $page = $data['order']['lineItems']['pageInfo'];
            $after = $page['hasNextPage'] ? $page['endCursor'] : null;
        } while ($after !== null);
        $order['lineItems'] = ['nodes' => $lines, 'complete' => true];

        return $order;
    }

    private static function q(string $query): string
    {
        return str_replace(['MONEY', 'PAGE'], [self::MONEY, (string) self::LINE_PAGE], $query);
    }
}
