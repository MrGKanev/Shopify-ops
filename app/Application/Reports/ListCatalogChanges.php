<?php

namespace App\Application\Reports;

use App\Integrations\Mcp\ArchiveCatalogSearch;
use App\Models\McpCatalogObservation;
use App\Models\Store;
use App\Models\User;

/**
 * Recorded Shopify Catalog variant price and sellability transitions for the last seven store-local days.
 */
class ListCatalogChanges
{
    public function __construct(private readonly FindLocalChanges $changes, private readonly ArchiveCatalogSearch $catalog) {}

    /** @return array<string,mixed> */
    public function handle(Store $store, User $operator, int $page = 1): array
    {
        $timezone = $store->shopTimezone();
        $end = today($timezone);
        $start = $end->copy()->subDays(6);
        $enabled = $this->catalog->enabled((string) $store->shopify_store);
        $connections = $store->mcpConnections()->where('user_id', $operator->id)->where('provider', 'shopify_catalog')->select('id');
        $latest = $enabled ? McpCatalogObservation::query()->whereIn('mcp_connection_id', $connections)
            ->where('shop', $store->shopify_store)->max('observed_at') : null;

        return [
            'window' => ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'timezone' => $timezone],
            'source_coverage' => 'recorded_catalog_transitions',
            'archive_enabled' => $enabled,
            'latest_observed_at' => $latest,
            ...($latest === null ? ['page' => $page, 'has_more' => false, 'changes' => []] : $this->changes->catalogTransitions(
                $store, $operator->id, $start->copy()->utc(), $end->copy()->addDay()->utc(), $page,
            )),
        ];
    }
}
