<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\LookupLocalCatalog;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class LocalCatalogTool extends StoreTool
{
    protected string $description = 'Read local Shopify Catalog history by product GID, variant GID, exact SKU or exact order number. Scope hashes identify comparable search contexts. No external request.';

    public function handle(Request $request, LookupLocalCatalog $catalog): Response
    {
        $input = $request->validate([
            'product_id' => ['nullable', 'string', 'regex:~\Agid://shopify/Product/[0-9]{1,32}\z~'],
            'variant_id' => ['nullable', 'string', 'regex:~\Agid://shopify/ProductVariant/[0-9]{1,32}\z~'],
            'sku' => ['nullable', 'string', 'max:255'],
            'order_number' => ['nullable', 'string', 'max:100'],
            'scope_hash' => ['nullable', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'page' => self::PAGE_RULE,
        ]);
        if (count(array_intersect_key(array_filter($input, fn (mixed $value): bool => $value !== null), array_flip(['product_id', 'variant_id', 'sku', 'order_number']))) !== 1) {
            return Response::error('Specify exactly one product ID, variant ID, SKU or order number.');
        }

        $store = $this->activeStore();
        $token = $this->mcpToken();
        $result = $catalog->handle($store, $token->user_id, $input);

        return $result === null ? Response::error('Catalog archiving is disabled for this store.') : Response::json($result);
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'product_id' => $schema->string()->pattern('^gid://shopify/Product/[0-9]{1,32}$'),
            'variant_id' => $schema->string()->pattern('^gid://shopify/ProductVariant/[0-9]{1,32}$'),
            'sku' => $schema->string()->max(255),
            'order_number' => $schema->string()->max(100),
            'scope_hash' => $schema->string()->pattern('^[a-f0-9]{64}$'),
            'page' => $schema->integer()->min(1)->max(10000),
        ];
    }
}
