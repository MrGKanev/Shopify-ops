<?php

namespace App\Integrations\Mcp;

use App\Application\Orders\LoadOrderForRemediation;
use App\Application\Orders\RecordOrderObservation;
use App\Models\OrderObservation;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Throwable;

#[IsReadOnly]
class OrderLookupTool extends StoreTool
{
    protected string $description = 'Read a Shopify order summary from the token store. Set local_only=true to read the latest saved observation without contacting Shopify. Live results are saved locally.';

    public function handle(Request $request, LoadOrderForRemediation $orders, RecordOrderObservation $observations): Response
    {
        $input = $request->validate(['order_number' => ['required', ...self::ORDER_NUMBER_RULE], 'local_only' => ['nullable', 'boolean']]);
        $store = $this->activeStore();
        if ($input['local_only'] ?? false) {
            $number = ltrim(trim($input['order_number']), '#');
            $observation = OrderObservation::query()->where('store_id', $store->id)->where('order_number', $number)
                ->latest('observed_at')->latest('id')->first(['shopify_id', 'source', 'first_observed_at', 'observed_at', 'summary']);

            return Response::json(['order_number' => $number, 'observation' => $observation]);
        }

        try {
            $order = $orders->shopify($store, $input['order_number']);

            $observations->handle($store->id, $order, 'shopify_lookup', now());

            return Response::json(Arr::only($order, ['id', 'name', 'order_number', 'financial_status', 'fulfillment_status', 'cancelled_at', 'line_items', 'updated_at']));
        } catch (Throwable $exception) {
            Log::warning('MCP order lookup failed.', ['exception_type' => $exception::class]);

            return Response::error('The order could not be loaded. Check the store integration and order number.');
        }
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['order_number' => $schema->string()->max(100)->pattern(self::ORDER_NUMBER_PATTERN)->required(), 'local_only' => $schema->boolean()];
    }
}
