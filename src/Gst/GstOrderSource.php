<?php

namespace Leela\Ops\Gst;

/**
 * Where the GST report reads a period's orders from. Phase 4 (orders) provides the implementation; until then the
 * host app or the tests pass one in.
 */
interface GstOrderSource
{
    /**
     * Every invoiced order created in [start, end), in report order (oldest first), in the order shape that
     * GstCalculator documents. Called outside any database transaction.
     *
     * @return iterable<int, array<string, mixed>>
     */
    public function ordersCreatedBetween(\DateTimeImmutable $start, \DateTimeImmutable $end): iterable;
}
