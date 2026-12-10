<?php

namespace App\Integrations\Mcp;

use App\Application\Orders\LoadOrderForRemediation;
use App\Models\Store;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Throwable;

#[IsReadOnly]
class OrderLookupTool extends Tool
{
    protected string $description = 'Read a Shopify order summary from the token store. Returns statuses and line items; makes no external changes.';

    public function handle(Request $request, LoadOrderForRemediation $orders): Response
    {
        $input = $request->validate(['order_number' => ['required', 'string', 'max:100']]);
        $store = request()->attributes->get('activeStore');
        abort_unless($store instanceof Store, 401);
        try {
            $order = $orders->shopify($store, $input['order_number']);

            return Response::json(Arr::only($order, ['id', 'name', 'order_number', 'financial_status', 'fulfillment_status', 'cancelled_at', 'line_items', 'updated_at']));
        } catch (Throwable $exception) {
            Log::warning('MCP order lookup failed.', ['exception_type' => $exception::class]);

            return Response::error('The order could not be loaded. Check the store integration and order number.');
        }
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['order_number' => $schema->string()->required()];
    }
}
