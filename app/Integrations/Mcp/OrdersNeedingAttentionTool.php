<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\FindOrdersNeedingAttention;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class OrdersNeedingAttentionTool extends StoreTool
{
    protected string $description = 'Review the latest local Shopify order observations from the last 180 days for paid orders with no local shipment evidence after the store import grace period, partial fulfillment without progress for 45 days, and cancelled orders with a non-voided label check after cancellation. Continue paging even through empty findings.';

    public function handle(Request $request, FindOrdersNeedingAttention $report): Response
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
