<?php

namespace Leela\Ops\Shopify;

/**
 * Minimal Shopify Admin GraphQL client (no extra packages: PHP streams). Credentials come from the host app's
 * environment (SHOPIFY_SHOP_DOMAIN, SHOPIFY_ADMIN_TOKEN, SHOPIFY_API_VERSION), never from the database or git.
 */
class AdminApiClient
{
    public function __construct(
        private readonly string $shopDomain,
        private readonly string $accessToken,
        private readonly string $apiVersion = '2025-10',
        private readonly int $timeoutSeconds = 20,
    ) {
        if (! preg_match('/^[a-z0-9][a-z0-9-]*\.myshopify\.com$/', $shopDomain)) {
            throw new \InvalidArgumentException('The shop domain must be <name>.myshopify.com.');
        }
    }

    public static function fromEnv(): self
    {
        return new self((string) getenv('SHOPIFY_SHOP_DOMAIN'), (string) getenv('SHOPIFY_ADMIN_TOKEN'), getenv('SHOPIFY_API_VERSION') ?: '2025-10');
    }

    /** @return array the "data" member; throws ShopifyApiError on HTTP, GraphQL or throttling errors */
    public function query(string $query, array $variables = []): array
    {
        $body = json_encode(['query' => $query, 'variables' => (object) $variables], JSON_THROW_ON_ERROR);
        $context = stream_context_create(['http' => [
            'method' => 'POST', 'timeout' => $this->timeoutSeconds, 'ignore_errors' => true,
            'header' => "Content-Type: application/json\r\nAccept: application/json\r\nX-Shopify-Access-Token: {$this->accessToken}\r\n",
            'content' => $body,
        ]]);
        $url = "https://{$this->shopDomain}/admin/api/{$this->apiVersion}/graphql.json";
        $response = @file_get_contents($url, false, $context);
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $m)) {
                $status = (int) $m[1];
            }
        }
        if ($response === false || $status === 0) {
            throw new ShopifyApiError('Shopify could not be reached.', retryable: true);
        }
        if ($status === 429 || $status >= 500) {
            throw new ShopifyApiError("Shopify answered HTTP $status.", retryable: true);
        }
        if ($status >= 400) {
            throw new ShopifyApiError("Shopify refused the request (HTTP $status).", retryable: false);
        }
        $json = json_decode($response, true);
        if (! is_array($json)) {
            throw new ShopifyApiError('Shopify returned something that is not JSON.', retryable: true);
        }
        if (! empty($json['errors'])) {
            $throttled = str_contains(json_encode($json['errors']), 'THROTTLED');
            throw new ShopifyApiError('Shopify GraphQL error: '.mb_substr(json_encode($json['errors'], JSON_UNESCAPED_UNICODE), 0, 1000), retryable: $throttled);
        }

        return $json['data'] ?? [];
    }
}
