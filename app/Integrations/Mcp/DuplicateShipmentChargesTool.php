<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\FindDuplicateShipmentCharges;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class DuplicateShipmentChargesTool extends StoreTool
{
    protected string $description = 'Find orders with multiple locally observed non-voided labels and shipments with multiple imported base label charges in the last 30 days. Shows refunds net of reversals. These are review candidates.';

    public function handle(Request $request, FindDuplicateShipmentCharges $report): Response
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
