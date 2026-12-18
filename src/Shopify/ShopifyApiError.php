<?php

namespace Leela\Ops\Shopify;

final class ShopifyApiError extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $retryable = true, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
