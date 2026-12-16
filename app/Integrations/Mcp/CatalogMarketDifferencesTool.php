<?php

namespace App\Integrations\Mcp;

use App\Models\McpCatalogObservation;
use App\Models\Store;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Query\Builder;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class CatalogMarketDifferencesTool extends Tool
{
    protected string $description = 'Find differences in Shopify Catalog price or sellability across explicitly observed countries in the last 30 days. Compares the same variant and language, compares money only in the same currency, and includes observation dates.';

    public function __construct(private readonly ArchiveCatalogSearch $catalog) {}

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
        $shop = (string) $store->shopify_store;
        if (! $this->catalog->enabled($shop)) {
            return ['archive_enabled' => false, 'examined' => 0, 'rows' => [], 'page' => $page, 'has_more' => false];
        }

        $connections = $store->mcpConnections()->where('user_id', $operator->id)->where('provider', 'shopify_catalog')->select('id');
        $query = McpCatalogObservation::query()->whereIn('mcp_connection_id', $connections)->where('shop', $shop)
            ->where('observed_at', '>=', now('UTC')->subDays(30));
        $products = (clone $query)->select('product_id')->distinct()->orderBy('product_id')->toBase()->simplePaginate(10, page: $page);
        $observations = $query->whereIn('product_id', array_column($products->items(), 'product_id'))
            ->where('id', '=', function (Builder $latest): void {
                $latest->select('id')->from('mcp_catalog_observations as latest')
                    ->whereColumn('latest.mcp_connection_id', 'mcp_catalog_observations.mcp_connection_id')
                    ->whereColumn('latest.product_id', 'mcp_catalog_observations.product_id')
                    ->whereColumn('latest.shop', 'mcp_catalog_observations.shop')
                    ->whereColumn('latest.scope_hash', 'mcp_catalog_observations.scope_hash')
                    ->latest('observed_at')->latest('id')->limit(1);
            })->latest('observed_at')->latest('id')->limit(501)->get();

        $variants = [];
        foreach ($observations->take(500) as $observation) {
            $context = $observation->summary['context'] ?? [];
            $country = strtoupper((string) ($context['address_country'] ?? ''));
            if (preg_match('/\A[A-Z]{2}\z/', $country) !== 1) {
                continue;
            }

            $language = $context['language'] ?? '';
            foreach ($observation->summary['variants'] ?? [] as $variant) {
                $key = $observation->mcp_connection_id.'|'.$observation->product_id.'|'.$variant['id'].'|'.$language;
                $variants[$key] ??= [
                    'product_id' => $observation->product_id, 'title' => $observation->summary['title'] ?? null,
                    'variant_id' => $variant['id'], 'sku' => $variant['sku'] ?? null, 'language' => $language, 'offers' => [],
                ];
                $market = $country.'|'.($variant['currency'] ?? '');
                $variants[$key]['offers'][$market] ??= [
                    'country' => $country, 'currency' => $variant['currency'] ?? null, 'amount_minor' => $variant['amount_minor'] ?? null,
                    'available' => $variant['available'] ?? null, 'observed_at' => $observation->observed_at,
                ];
            }
        }

        $rows = [];
        foreach ($variants as $variant) {
            $offers = collect(array_values($variant['offers']));
            $prices = $offers->filter(fn (array $offer): bool => $offer['currency'] !== null && is_int($offer['amount_minor']))->groupBy('currency');
            $priceDiffers = $prices->contains(fn ($group): bool => $group->pluck('country')->unique()->count() > 1
                && $group->pluck('amount_minor')->unique()->count() > 1);
            $availabilityByCountry = $offers->whereNotNull('available')->groupBy('country')
                ->map(fn ($group) => $group->pluck('available')->uniqueStrict()->values())
                ->filter(fn ($values): bool => $values->count() === 1)->map(fn ($values) => $values->first());
            $availabilityDiffers = $availabilityByCountry->uniqueStrict()->count() > 1;
            if ($priceDiffers || $availabilityDiffers) {
                $rows[] = [...$variant, 'price_differs' => $priceDiffers, 'sellability_differs' => $availabilityDiffers, 'offers' => $offers->all()];
            }
        }

        return [
            'archive_enabled' => true, 'examined' => count($products->items()),
            'partial' => $observations->count() > 500 || count($rows) > 100,
            'rows' => array_slice($rows, 0, 100), 'page' => $page, 'has_more' => $products->hasMorePages(),
        ];
    }

    /** @return array<string,mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['page' => $schema->integer()->min(1)->max(10000)];
    }
}
