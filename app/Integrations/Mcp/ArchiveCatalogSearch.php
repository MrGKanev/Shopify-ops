<?php

namespace App\Integrations\Mcp;

use App\Models\McpCatalogObservation;
use App\Models\McpConnection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Client\Schema\ToolResult;

class ArchiveCatalogSearch
{
    public const TOOLS = ['search_catalog', 'lookup_catalog', 'get_product'];

    public function enabled(string $shop): bool
    {
        return $shop !== '' && in_array($shop, array_map(trim(...), explode(',', (string) config('services.shopify.catalog_archive_stores'))), true);
    }

    /** @param array<string, mixed> $arguments */
    public function handle(McpConnection $connection, string $tool, array $arguments, ToolResult $result): void
    {
        if ($connection->provider !== 'shopify_catalog' || ! in_array($tool, self::TOOLS, true) || $result->isError) {
            return;
        }
        $shop = (string) $connection->store()->value('shopify_store');
        if (! $this->enabled($shop)) {
            return;
        }

        $response = $result->structuredContent ?? json_decode($result->text(), true, 32);
        $products = $tool === 'get_product' ? [data_get($response, 'product')] : data_get($response, 'products');
        if (! is_array($products) || ! array_is_list($products)) {
            return;
        }

        $context = array_filter([
            'address_country' => data_get($arguments, 'catalog.context.address_country'),
            'language' => data_get($arguments, 'catalog.context.language'),
            'currency' => data_get($arguments, 'catalog.context.currency'),
        ], fn (mixed $value): bool => is_string($value) && strlen($value) <= 16);
        $scopeHash = hash('sha256', json_encode([$tool, Arr::except($arguments, ['meta'])], JSON_THROW_ON_ERROR));
        $now = now();

        foreach (array_slice($products, 0, 250) as $product) {
            $id = data_get($product, 'id');
            if (! is_array($product) || ! is_string($id) || ! preg_match('~\Agid://shopify/Product/[0-9]{1,32}\z~', $id)) {
                continue;
            }

            $variants = is_array($product['variants'] ?? null) ? $product['variants'] : [];
            $summary = [
                'title' => is_string($product['title'] ?? null) ? mb_substr($product['title'], 0, 255) : null,
                'context' => $context,
                'tool' => $tool,
                'variants' => array_values(array_filter(array_map($this->variant(...), array_slice($variants, 0, 250)))),
            ];
            $identity = [
                'mcp_connection_id' => $connection->id,
                'shop' => $shop,
                'product_id' => $id,
                'scope_hash' => $scopeHash,
                'version_hash' => hash('sha256', json_encode($summary, JSON_THROW_ON_ERROR)),
            ];
            DB::transaction(function () use ($identity, $summary, $now): void {
                $observation = McpCatalogObservation::query()->firstOrCreate($identity, [
                    'summary' => $summary, 'first_observed_at' => $now, 'observed_at' => $now,
                ]);
                if (! $observation->wasRecentlyCreated) {
                    McpCatalogObservation::query()->whereKey($observation->id)->where('observed_at', '<', $now)->update(['observed_at' => $now]);
                }
                $this->indexVariants($observation);
            });
        }
    }

    public function indexVariants(McpCatalogObservation $observation): void
    {
        $keys = [];
        foreach ($observation->summary['variants'] ?? [] as $variant) {
            $keys[] = ['observation_id' => $observation->id, 'variant_id' => $variant['id'], 'sku' => $variant['sku'] ?? null];
        }
        if ($keys !== []) {
            DB::table('mcp_catalog_variant_keys')->insertOrIgnore($keys);
        }
    }

    /** @return array<string, string|int|bool|null>|null */
    private function variant(mixed $variant): ?array
    {
        $id = data_get($variant, 'id');
        if (! is_array($variant) || ! is_string($id) || ! preg_match('~\Agid://shopify/ProductVariant/[0-9]{1,32}\z~', $id)) {
            return null;
        }
        $amount = data_get($variant, 'price.amount');
        $currency = data_get($variant, 'price.currency');
        $available = data_get($variant, 'availability.available');

        return [
            'id' => $id,
            'sku' => is_string($variant['sku'] ?? null) ? mb_substr($variant['sku'], 0, 255) : null,
            'amount_minor' => is_int($amount) && $amount >= 0 ? $amount : null,
            'currency' => is_string($currency) && preg_match('/\A[A-Z]{3}\z/', $currency) ? $currency : null,
            'available' => is_bool($available) ? $available : null,
        ];
    }
}
