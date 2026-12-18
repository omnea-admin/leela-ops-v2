<?php

namespace Leela\Ops\Shopify;

/** Reads one object from the Shopify Admin API, as the mirror needs it. */
interface ShopifyFetcher
{
    /**
     * The Order or DraftOrder node for $gid (see AdminApiFetcher for the fields), or null when Shopify no longer has it.
     * Throws on a failure that is worth retrying (network, throttling, 5xx).
     */
    public function fetch(string $gid): ?array;
}
