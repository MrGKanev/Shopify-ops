<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\ListLocalOrders;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class LocalOrdersTool extends StoreTool
{
    protected string $description = 'Browse the latest locally saved observation per Shopify order. Filter by exact order number, Shopify ID or observation date. No external requests. Results cover observed orders only.';

    public function handle(Request $request, ListLocalOrders $report): Response
    {
        $input = $request->validate([
            'order_number' => ['nullable', 'string', 'max:100'],
            'shopify_id' => ['nullable', 'string', 'regex:/\A[0-9]{1,32}\z/'],
            'observed_since' => ['nullable', 'date_format:Y-m-d'],
            'page' => self::PAGE_RULE,
        ]);

        return Response::json($report->handle($this->activeStore(), $input));
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'order_number' => $schema->string()->max(100),
            'shopify_id' => $schema->string()->pattern(self::NUMERIC_ID_PATTERN),
            'observed_since' => $schema->string()->format('date')->description('Inclusive observation date in YYYY-MM-DD format.'),
            'page' => $schema->integer()->min(1)->max(10000),
        ];
    }
}
