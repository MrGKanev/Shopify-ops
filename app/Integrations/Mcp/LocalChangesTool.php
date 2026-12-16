<?php

namespace App\Integrations\Mcp;

use App\Models\IssueEntry;
use App\Models\McpAccessToken;
use App\Models\McpCatalogObservation;
use App\Models\ShipmentMovementObservation;
use App\Models\Store;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class LocalChangesTool extends Tool
{
    protected string $description = 'Find newly observed Shopify Catalog variant changes in comparable request scopes and newly opened or reopened shipment movement cases. Reads local records only. Dates are inclusive; start defaults to yesterday.';

    public function handle(Request $request, ArchiveCatalogSearch $catalog): Response
    {
        $input = $request->validate([
            'since' => ['nullable', 'date_format:Y-m-d'],
            'until' => ['nullable', 'date_format:Y-m-d'],
            'catalog_page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'catalog_transition_page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'shipment_transition_page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'shipment_page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $store = request()->attributes->get('activeStore');
        $token = request()->attributes->get('mcpToken');
        abort_unless($store instanceof Store && $token instanceof McpAccessToken, 401);

        $since = isset($input['since']) ? Carbon::parse($input['since'])->startOfDay() : today()->subDay();
        $until = isset($input['until']) ? Carbon::parse($input['until'])->addDay()->startOfDay() : today()->addDay();
        if ($since->gte($until) || $since->diffInDays($until) > 31) {
            return Response::error('Choose an ordered date range of at most 31 days.');
        }

        $catalogPage = $input['catalog_page'] ?? 1;
        $catalogEnabled = $catalog->enabled((string) $store->shopify_store);
        $catalogChanges = $catalogEnabled
            ? $this->catalogChanges($store, $token, $since, $until, $catalogPage)
            : ['page' => $catalogPage, 'has_more' => false, 'observations_examined' => 0, 'changes' => []];

        return Response::json([
            'window' => ['start_inclusive' => $since->toIso8601String(), 'end_exclusive' => $until->toIso8601String()],
            'coverage' => 'local_records_only',
            'catalog' => ['archive_enabled' => $catalogEnabled, ...$catalogChanges],
            'catalog_transitions' => $catalogEnabled
                ? $this->catalogTransitions($store, $token->user_id, $since, $until, $input['catalog_transition_page'] ?? 1)
                : ['page' => $input['catalog_transition_page'] ?? 1, 'has_more' => false, 'changes' => []],
            'shipment_transitions' => $this->shipmentTransitions($store, $since, $until, $input['shipment_transition_page'] ?? 1),
            'shipments' => $this->shipmentChanges($store, $since, $until, $input['shipment_page'] ?? 1),
        ]);
    }

    /** @return array{page:int, has_more:bool, observations_examined:int, changes:list<array<string,mixed>>} */
    private function catalogChanges(Store $store, McpAccessToken $token, Carbon $since, Carbon $until, int $page): array
    {
        $connections = $store->mcpConnections()->where('user_id', $token->user_id)->where('provider', 'shopify_catalog')->select('id');
        $query = McpCatalogObservation::query()->whereIn('mcp_connection_id', $connections)->where('shop', $store->shopify_store);
        $observations = (clone $query)->select('mcp_catalog_observations.*')
            ->addSelect(['baseline_id' => function (Builder $baseline): void {
                $baseline->from('mcp_catalog_observations as baseline')->select('baseline.id')
                    ->whereColumn('baseline.mcp_connection_id', 'mcp_catalog_observations.mcp_connection_id')
                    ->whereColumn('baseline.shop', 'mcp_catalog_observations.shop')
                    ->whereColumn('baseline.product_id', 'mcp_catalog_observations.product_id')
                    ->whereColumn('baseline.scope_hash', 'mcp_catalog_observations.scope_hash')
                    ->where(fn (Builder $earlier) => $earlier
                        ->whereColumn('baseline.first_observed_at', '<', 'mcp_catalog_observations.first_observed_at')
                        ->orWhere(fn (Builder $tie) => $tie
                            ->whereColumn('baseline.first_observed_at', 'mcp_catalog_observations.first_observed_at')
                            ->whereColumn('baseline.id', '<', 'mcp_catalog_observations.id')))
                    ->latest('baseline.first_observed_at')->latest('baseline.id')->limit(1);
            }])
            ->where('first_observed_at', '>=', $since)->where('first_observed_at', '<', $until)
            ->orderByDesc('first_observed_at')->orderByDesc('id')->simplePaginate(15, page: $page);
        $baselines = $query->whereKey($observations->getCollection()->pluck('baseline_id')->filter()->all())->get()->keyBy('id');
        $changes = [];
        foreach ($observations->items() as $observation) {
            $baseline = $baselines->get($observation->getAttribute('baseline_id'));
            if ($baseline === null) {
                continue;
            }

            $variants = $this->changedVariants($baseline, $observation);
            if ($variants !== []) {
                $changes[] = [
                    'product_id' => $observation->product_id,
                    'scope_hash' => $observation->scope_hash,
                    'title' => $observation->summary['title'] ?? null,
                    'context' => $observation->summary['context'] ?? [],
                    'before_first_observed_at' => $baseline->first_observed_at,
                    'after_first_observed_at' => $observation->first_observed_at,
                    'variants' => $variants,
                ];
            }
        }

        return ['page' => $page, 'has_more' => $observations->hasMorePages(), 'observations_examined' => count($observations->items()), 'changes' => $changes];
    }

    /** @return array{page:int,has_more:bool,changes:list<array<string,mixed>>} */
    public function catalogTransitions(Store $store, int $userId, Carbon $since, Carbon $until, int $page): array
    {
        $connections = $store->mcpConnections()->where('user_id', $userId)->where('provider', 'shopify_catalog')->select('id');
        $events = DB::table('mcp_catalog_transitions')->whereIn('mcp_connection_id', $connections)->where('shop', $store->shopify_store)
            ->where('observed_at', '>=', $since)->where('observed_at', '<', $until)
            ->latest('observed_at')->latest('id')->simplePaginate(15, page: $page);
        $items = array_map(fn (object $event): array => (array) $event, $events->items());
        $versions = McpCatalogObservation::query()->whereIn('mcp_connection_id', $connections)->where('shop', $store->shopify_store)
            ->whereKey(array_merge(array_column($items, 'before_id'), array_column($items, 'after_id')))->get()->keyBy('id');
        $changes = [];
        foreach ($items as $item) {
            $before = $versions->get($item['before_id']);
            $after = $versions->get($item['after_id']);
            if ($before === null || $after === null) {
                continue;
            }

            $variants = $this->changedVariants($before, $after);
            if ($variants !== []) {
                $changes[] = ['product_id' => $item['product_id'], 'scope_hash' => $item['scope_hash'],
                    'title' => $after->summary['title'] ?? null, 'observed_at' => $item['observed_at'], 'before_observation_id' => $before->id, 'after_observation_id' => $after->id,
                    'context' => $after->summary['context'] ?? [], 'variants' => $variants];
            }
        }

        return ['page' => $page, 'has_more' => $events->hasMorePages(), 'changes' => $changes];
    }

    /** @return array{page:int,has_more:bool,changes:list<array<string,mixed>>} */
    private function shipmentTransitions(Store $store, Carbon $since, Carbon $until, int $page): array
    {
        $events = DB::table('shipment_movement_transitions as transitions')
            ->leftJoin('operational_issues as issues', function ($join): void {
                $join->on('issues.store_id', '=', 'transitions.store_id')
                    ->on('issues.fingerprint', '=', 'transitions.case_fingerprint')
                    ->where('issues.source_tool', 'shipment_movement');
            })
            ->where('transitions.store_id', $store->id)
            ->where('transitions.account_fingerprint', ShipmentMovementObservation::accountFingerprint($store))
            ->where('transitions.observed_at', '>=', $since)->where('transitions.observed_at', '<', $until)
            ->latest('transitions.observed_at')->latest('transitions.id')
            ->simplePaginate(25, ['transitions.shipment_id', 'transitions.order_number', 'transitions.observed_at',
                'transitions.previous_classification', 'transitions.classification', 'issues.id as case_id'], page: $page);
        $changes = [];
        foreach ($events->items() as $item) {
            $row = (array) $item;
            $row['path'] = $row['case_id'] === null ? null : route('operational-issues.show', $row['case_id'], absolute: false);
            $changes[] = $row;
        }

        return ['page' => $page, 'has_more' => $events->hasMorePages(), 'changes' => $changes];
    }

    /** @return list<array<string,mixed>> */
    private function changedVariants(McpCatalogObservation $baseline, McpCatalogObservation $observation): array
    {
        $previousVariants = array_column($baseline->summary['variants'] ?? [], null, 'id');
        $variants = [];
        foreach ($observation->summary['variants'] ?? [] as $variant) {
            $previous = $previousVariants[$variant['id']] ?? null;
            if ($previous === null) {
                continue;
            }
            $delta = $this->variantChanges($previous, $variant);
            if ($delta !== []) {
                $variants[] = ['variant_id' => $variant['id'], 'sku' => $variant['sku'] ?? null, 'fields' => $delta];
            }
        }

        return $variants;
    }

    /**
     * @param  array<string,mixed>  $before
     * @param  array<string,mixed>  $after
     * @return array<string,mixed>
     */
    private function variantChanges(array $before, array $after): array
    {
        $changes = [];
        $currency = $after['currency'] ?? null;
        if ($currency !== null && $currency === ($before['currency'] ?? null) && is_int($before['amount_minor'] ?? null)
            && is_int($after['amount_minor'] ?? null) && $before['amount_minor'] !== $after['amount_minor']) {
            $changes['price'] = ['before_minor' => $before['amount_minor'], 'after_minor' => $after['amount_minor'], 'currency' => $currency];
        }
        if (is_bool($before['available'] ?? null) && is_bool($after['available'] ?? null) && $before['available'] !== $after['available']) {
            $changes['availability'] = ['before' => $before['available'], 'after' => $after['available']];
        }

        return $changes;
    }

    /** @return array<string,mixed> */
    private function shipmentChanges(Store $store, Carbon $since, Carbon $until, int $page): array
    {
        $events = IssueEntry::query()->where('store_id', $store->id)->whereIn('kind', ['opened', 'reopened'])
            ->whereHas('issue', fn ($query) => $query->where('store_id', $store->id)->whereIn('source_tool', ['shipment_movement', 'shipstation_sync']))
            ->with('issue:id,reference,source_tool,status,priority,payload')
            ->where('created_at', '>=', $since)->where('created_at', '<', $until)
            ->latest('created_at')->latest('id')->simplePaginate(25, ['id', 'operational_issue_id', 'kind', 'metadata', 'created_at'], page: $page);
        $changes = [];
        foreach ($events->items() as $entry) {
            $issue = $entry->issue;
            if ($issue === null) {
                continue;
            }
            $changes[] = [
                'event' => $entry->kind,
                'occurred_at' => $entry->created_at,
                'order_number' => $issue->payload['order_number'] ?? $issue->reference,
                'shipment_id' => $issue->payload['shipment_id'] ?? null,
                'issue_id' => $issue->id,
                'source' => $issue->source_tool,
                'previous_case_status' => $entry->metadata['previous_status'] ?? null,
                'current_case_status' => $issue->status->value,
                'latest_recorded_classification' => $issue->payload['classification'] ?? null,
                'path' => route('operational-issues.show', $issue, absolute: false),
            ];
        }

        return ['page' => $page, 'has_more' => $events->hasMorePages(), 'changes' => $changes];
    }

    /** @return array<string,mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'since' => $schema->string()->description('Inclusive start date in YYYY-MM-DD format.'),
            'until' => $schema->string()->description('Inclusive end date in YYYY-MM-DD format.'),
            'catalog_page' => $schema->integer()->min(1)->max(10000),
            'catalog_transition_page' => $schema->integer()->min(1)->max(10000),
            'shipment_transition_page' => $schema->integer()->min(1)->max(10000),
            'shipment_page' => $schema->integer()->min(1)->max(10000),
        ];
    }
}
