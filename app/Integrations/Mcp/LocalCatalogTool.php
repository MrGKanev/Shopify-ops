<?php

namespace App\Integrations\Mcp;

use App\Models\McpAccessToken;
use App\Models\McpCatalogObservation;
use App\Models\OrderObservation;
use App\Models\Store;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class LocalCatalogTool extends Tool
{
    protected string $description = 'Read local Shopify Catalog history by product GID, variant GID, exact SKU or exact order number. Scope hashes identify comparable search contexts. No external request.';

    public function handle(Request $request, ArchiveCatalogSearch $archive): Response
    {
        $input = $request->validate([
            'product_id' => ['nullable', 'string', 'regex:~\Agid://shopify/Product/[0-9]{1,32}\z~'],
            'variant_id' => ['nullable', 'string', 'regex:~\Agid://shopify/ProductVariant/[0-9]{1,32}\z~'],
            'sku' => ['nullable', 'string', 'max:255'],
            'order_number' => ['nullable', 'string', 'max:100'],
            'scope_hash' => ['nullable', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        if (count(array_intersect_key(array_filter($input, fn (mixed $value): bool => $value !== null), array_flip(['product_id', 'variant_id', 'sku', 'order_number']))) !== 1) {
            return Response::error('Specify exactly one product ID, variant ID, SKU or order number.');
        }

        $store = request()->attributes->get('activeStore');
        $token = request()->attributes->get('mcpToken');
        abort_unless($store instanceof Store && $token instanceof McpAccessToken, 401);
        $shop = (string) $store->shopify_store;
        if (! $archive->enabled($shop)) {
            return Response::error('Catalog archiving is disabled for this store.');
        }

        $connections = $store->mcpConnections()->where('user_id', $token->user_id)->where('provider', 'shopify_catalog');
        $catalog = McpCatalogObservation::query()->whereIn('mcp_connection_id', $connections->select('id'))->where('shop', $shop);
        $products = isset($input['product_id']) ? [$input['product_id']] : [];
        $ambiguous = false;
        if (isset($input['sku'])) {
            $matches = $this->matches($catalog, 'sku', $input['sku']);
            $ambiguous = count($matches) > 1;
            $products = $ambiguous ? [] : array_column($matches, 'product_id');
        } elseif (isset($input['variant_id'])) {
            $products = array_column($this->matches($catalog, 'variant_id', $input['variant_id']), 'product_id');
        } elseif (isset($input['order_number'])) {
            $orders = OrderObservation::query()->where('store_id', $store->id)
                ->where('order_number', ltrim(trim($input['order_number']), '#'))
                ->latest('observed_at')->latest('id')->limit(20)->get();
            $order = $orders->first(fn (OrderObservation $snapshot): bool => isset($snapshot->summary['line_items']));
            $lines = array_slice($order->summary['line_items'] ?? [], 0, 100);
            $byVariant = $this->matchesFor($catalog, 'variant_id', array_values(array_filter(array_map($this->lineVariant(...), $lines))));
            $bySku = $this->matchesFor($catalog, 'sku', array_values(array_filter(array_column($lines, 'sku'))));
            foreach ($lines as $line) {
                $variant = $this->lineVariant($line);
                $matches = $byVariant[$variant ?? ''] ?? $bySku[$line['sku'] ?? ''] ?? [];
                if (count($matches) === 1) {
                    $products[] = $matches[0]['product_id'];
                }
                $ambiguous = $ambiguous || count($matches) > 1;
            }
        }

        $observations = $catalog->whereIn('product_id', array_unique($products))
            ->when(isset($input['scope_hash']), fn ($query) => $query->where('scope_hash', $input['scope_hash']))
            ->latest('observed_at')->latest('id')
            ->simplePaginate(5, ['id', 'product_id', 'scope_hash', 'summary', 'first_observed_at', 'observed_at'], 'page', $input['page'] ?? 1);

        $items = $observations->items();
        $comparison = null;
        if (count($items) >= 2 && $items[0]->product_id === $items[1]->product_id && $items[0]->scope_hash === $items[1]->scope_hash) {
            $before = array_column($items[1]->summary['variants'], null, 'id');
            $changed = [];
            foreach ($items[0]->summary['variants'] as $variant) {
                $previous = $before[$variant['id']] ?? null;
                if ($previous !== null && $previous !== $variant) {
                    $changed[] = ['before' => $previous, 'after' => $variant];
                }
            }
            $comparison = [
                'from_observation_id' => $items[1]->id,
                'to_observation_id' => $items[0]->id,
                'previous_title' => $items[1]->summary['title'],
                'current_title' => $items[0]->summary['title'],
                'changed_variants' => $changed,
            ];
        }

        return Response::json([
            'product_id' => $input['product_id'] ?? null,
            'source' => 'shopify_catalog',
            'coverage' => 'partial_search_observation',
            'ambiguous_match' => $ambiguous,
            'observations' => $items,
            'comparison' => $comparison,
            'page' => $observations->currentPage(),
            'has_more' => $observations->hasMorePages(),
        ]);
    }

    /**
     * @param  Builder<McpCatalogObservation>  $catalog
     * @param  'sku'|'variant_id'  $column
     * @return list<array{product_id:string, variant_id:string}>
     */
    private function matches(Builder $catalog, string $column, string $value): array
    {
        return $this->matchesFor($catalog, $column, [$value])[$value] ?? [];
    }

    /**
     * @param  Builder<McpCatalogObservation>  $catalog
     * @param  'sku'|'variant_id'  $column
     * @param  list<string>  $values
     * @return array<array-key, list<array{product_id:string, variant_id:string}>>
     */
    private function matchesFor(Builder $catalog, string $column, array $values): array
    {
        if ($values === []) {
            return [];
        }

        $rows = DB::table('mcp_catalog_variant_keys as variants')
            ->joinSub((clone $catalog)->select(['id', 'product_id']), 'catalog', 'catalog.id', '=', 'variants.observation_id')
            ->whereIn('variants.'.$column, array_unique($values))->distinct()
            ->get(['catalog.product_id', 'variants.variant_id', 'variants.'.$column.' as lookup_key']);
        $matches = [];
        foreach ($rows as $row) {
            $key = (string) $row->lookup_key;
            if (count($matches[$key] ?? []) < 2) {
                $matches[$key][] = ['product_id' => (string) $row->product_id, 'variant_id' => (string) $row->variant_id];
            }
        }

        return $matches;
    }

    /** @param array<string, mixed> $line */
    private function lineVariant(array $line): ?string
    {
        $id = $line['variant_id'] ?? null;

        return (is_string($id) || is_int($id)) && ctype_digit((string) $id) ? 'gid://shopify/ProductVariant/'.$id : null;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'product_id' => $schema->string(),
            'variant_id' => $schema->string(),
            'sku' => $schema->string(),
            'order_number' => $schema->string(),
            'scope_hash' => $schema->string(),
            'page' => $schema->integer()->min(1)->max(10000),
        ];
    }
}
