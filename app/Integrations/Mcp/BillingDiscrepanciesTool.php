<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\FindBillingDiscrepancies;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class BillingDiscrepanciesTool extends StoreTool
{
    protected string $description = 'Review imported ShipStation billing adjustments and measured, declared, carrier actual and billable weight differences on matched labels. Covers billing posted in the last seven store-local calendar days. Continue paging even if some pages have no findings.';

    public function handle(Request $request, FindBillingDiscrepancies $report): Response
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
