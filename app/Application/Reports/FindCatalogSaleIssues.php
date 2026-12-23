<?php

namespace App\Application\Reports;

use App\Models\Store;
use App\Models\User;

/**
 * Variants with missing or invalid prices or unreported sellability in the latest observed Shopify Catalog markets of the last 30 days.
 */
class FindCatalogSaleIssues
{
    public function __construct(private readonly FindCatalogMarketDifferences $catalog) {}

    /** @return array<string,mixed> */
    public function handle(Store $store, User $operator, int $page = 1): array
    {
        $data = $this->catalog->marketPage($store, $operator, $page);
        if ($data === null) {
            return ['archive_enabled' => false, 'examined' => 0, 'rows' => [], 'page' => $page, 'has_more' => false];
        }

        $rows = [];
        $seen = [];
        foreach ($data['observations']->take(500) as $observation) {
            $context = $observation->summary['context'] ?? [];
            $country = $context['address_country'] ?? null;
            if (! is_string($country) || preg_match('/\A[A-Z]{2}\z/i', $country) !== 1) {
                continue;
            }

            foreach ($observation->summary['variants'] ?? [] as $variant) {
                $key = serialize([$observation->mcp_connection_id, $variant['id'], strtoupper($country), $context['language'] ?? null, $context['currency'] ?? $variant['currency'] ?? null]);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $issues = [];
                if (! is_int($variant['amount_minor'] ?? null) || ($variant['amount_minor'] ?? 0) < 0 || ! is_string($variant['currency'] ?? null)) {
                    $issues[] = 'Price missing or invalid';
                }
                if (! is_bool($variant['available'] ?? null)) {
                    $issues[] = 'Sellability not reported';
                }
                if ($issues !== []) {
                    $rows[] = [
                        'product_id' => $observation->product_id, 'title' => $observation->summary['title'] ?? null,
                        'variant_id' => $variant['id'], 'sku' => $variant['sku'] ?? null, 'country' => strtoupper($country),
                        'language' => $context['language'] ?? null, 'observed_at' => $observation->observed_at, 'issues' => $issues,
                    ];
                }
            }
        }

        return [
            'archive_enabled' => true, 'examined' => $data['examined'], 'variants_examined' => count($seen),
            'partial' => $data['observations']->count() > 500 || count($rows) > 100,
            'rows' => array_slice($rows, 0, 100), 'page' => $page, 'has_more' => $data['has_more'],
        ];
    }
}
