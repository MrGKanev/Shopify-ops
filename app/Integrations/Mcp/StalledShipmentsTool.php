<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\FindStalledShipments;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class StalledShipmentsTool extends StoreTool
{
    protected string $description = 'List shipments with no recorded carrier acceptance or no recent movement as of their latest saved checks for the current ShipStation account. Default covers the last seven store-local calendar days. Includes check coverage and links to active cases.';

    public function handle(Request $request, FindStalledShipments $report): Response
    {
        $input = $request->validate(['page' => self::PAGE_RULE]);

        return Response::json($report->handle($this->activeStore(), (int) ($input['page'] ?? 1)));
    }

    /** @return array<string,mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['page' => $schema->integer()->min(1)->max(10000)];
    }
}
