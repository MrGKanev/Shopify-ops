<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\ReconcileReturnReceipts;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ReturnReconciliationTool extends StoreTool
{
    protected string $description = 'Compare unreversed warehouse receipts with the latest saved Shopify restock checks for matching return lines and locations. Includes whether a subsequent saved order snapshot explicitly shows no refunds, shows a refund on the order, or leaves refund coverage unknown.';

    public function handle(Request $request, ReconcileReturnReceipts $report): Response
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
