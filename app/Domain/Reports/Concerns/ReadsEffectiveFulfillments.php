<?php

namespace App\Domain\Reports\Concerns;

/**
 * Reads a normalized order's fulfillments, leaving out the ones Shopify cancelled or that failed or errored.
 *
 * Those records never shipped anything, so they must not count as a shipment date, progress or a missing tracking number.
 * A fulfillment without a status is kept: older payloads and fixtures do not carry one.
 */
trait ReadsEffectiveFulfillments
{
    /**
     * @param  array<string, mixed>  $order
     * @return list<array<string, mixed>>
     */
    private function effectiveFulfillments(array $order): array
    {
        $fulfillments = is_array($order['fulfillments'] ?? null) ? $order['fulfillments'] : [];

        return array_values(array_filter($fulfillments, fn (mixed $fulfillment): bool => is_array($fulfillment)
            && ! in_array(mb_strtolower(is_scalar($fulfillment['status'] ?? null) ? trim((string) $fulfillment['status']) : ''), ['cancelled', 'failure', 'error'], true)));
    }
}
