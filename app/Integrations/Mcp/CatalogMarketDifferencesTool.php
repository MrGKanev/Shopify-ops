<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\FindCatalogMarketDifferences;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class CatalogMarketDifferencesTool extends StoreTool
{
    protected string $description = 'Find differences in Shopify Catalog price or sellability across explicitly observed countries in the last 30 days. Compares the same variant and language, compares money only in the same currency, and includes observation dates.';

    public function handle(Request $request, FindCatalogMarketDifferences $report): Response
    {
        $input = $request->validate(['page' => self::PAGE_RULE]);

        return Response::json($report->handle($this->activeStore(), $this->operator(), (int) ($input['page'] ?? 1)));
    }

    /** @return array<string,mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['page' => $schema->integer()->min(1)->max(10000)];
    }
}
