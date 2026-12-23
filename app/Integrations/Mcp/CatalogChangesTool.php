<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\ListCatalogChanges;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class CatalogChangesTool extends StoreTool
{
    protected string $description = 'Read archived Shopify Catalog variant price and sellability changes within comparable scopes for the last seven store-local calendar days. Includes archive availability and the most recent saved observation.';

    public function handle(Request $request, ListCatalogChanges $report): Response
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
