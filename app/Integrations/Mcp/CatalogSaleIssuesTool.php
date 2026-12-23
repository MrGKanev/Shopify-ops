<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\FindCatalogSaleIssues;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class CatalogSaleIssuesTool extends StoreTool
{
    protected string $description = 'List variants with missing or invalid prices or unreported sellability in the latest observed Shopify Catalog markets in the last 30 days. Explicit unavailability is a known value.';

    public function handle(Request $request, FindCatalogSaleIssues $report): Response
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
