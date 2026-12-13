<?php

namespace App\Integrations\Mcp;

use App\Models\McpAccessToken;
use App\Models\McpCatalogObservation;
use App\Models\Store;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class LocalCatalogTool extends Tool
{
    protected string $description = 'Read historical Shopify Catalog observations by exact product GID. Requires your own Catalog connection in the token store. Search observations are partial and no external request is made.';

    public function handle(Request $request, ArchiveCatalogSearch $archive): Response
    {
        $input = $request->validate([
            'product_id' => ['required', 'string', 'regex:~\Agid://shopify/Product/[0-9]{1,32}\z~'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $store = request()->attributes->get('activeStore');
        $token = request()->attributes->get('mcpToken');
        abort_unless($store instanceof Store && $token instanceof McpAccessToken, 401);

        $shop = (string) $store->shopify_store;
        if (! $archive->enabled($shop)) {
            return Response::error('Catalog archiving is disabled for this store.');
        }
        $connections = $store->mcpConnections()->where('user_id', $token->user_id)->where('provider', 'shopify_catalog');
        $observations = McpCatalogObservation::query()->whereIn('mcp_connection_id', $connections->select('id'))
            ->where('shop', $shop)->where('product_id', $input['product_id'])->latest('observed_at')->latest('id')
            ->simplePaginate(5, ['id', 'scope_hash', 'summary', 'first_observed_at', 'observed_at'], 'page', $input['page'] ?? 1);

        return Response::json([
            'product_id' => $input['product_id'],
            'source' => 'shopify_catalog.search_catalog',
            'coverage' => 'partial_search_observation',
            'observations' => $observations->items(),
            'page' => $observations->currentPage(),
            'has_more' => $observations->hasMorePages(),
        ]);
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'product_id' => $schema->string()->required(),
            'page' => $schema->integer()->min(1)->max(10000),
        ];
    }
}
