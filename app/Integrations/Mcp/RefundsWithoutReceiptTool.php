<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\FindRefundsWithoutReceipt;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class RefundsWithoutReceiptTool extends StoreTool
{
    protected string $description = 'Find refunded orders with one locally confirmed expected Shopify return and no unreversed warehouse receipt. Separately lists refunds that cannot be linked confidently to one return. Uses local order snapshots and recent saved Return RMA reports.';

    public function handle(Request $request, FindRefundsWithoutReceipt $report): Response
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
