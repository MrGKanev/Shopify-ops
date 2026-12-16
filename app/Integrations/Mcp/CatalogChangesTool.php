<?php

namespace App\Integrations\Mcp;

use App\Models\McpCatalogObservation;
use App\Models\Store;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class CatalogChangesTool extends Tool
{
    protected string $description = 'Read archived Shopify Catalog variant price and sellability changes within comparable scopes for the last seven store-local calendar days. Includes archive availability and the most recent saved observation.';

    public function __construct(private readonly LocalChangesTool $changes, private readonly ArchiveCatalogSearch $catalog) {}

    public function handle(Request $request): Response
    {
        $input = $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:10000']]);
        $store = request()->attributes->get('activeStore');
        $operator = request()->user();
        abort_unless($store instanceof Store && $operator instanceof User, 401);

        return Response::json($this->report($store, $operator, (int) ($input['page'] ?? 1)));
    }

    /** @return array<string,mixed> */
    public function report(Store $store, User $operator, int $page = 1): array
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

    /** @return array<string,mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['page' => $schema->integer()->min(1)->max(10000)];
    }
}
