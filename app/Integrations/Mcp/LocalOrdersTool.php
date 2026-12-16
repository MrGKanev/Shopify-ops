<?php

namespace App\Integrations\Mcp;

use App\Models\OrderObservation;
use App\Models\Store;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Query\Builder;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class LocalOrdersTool extends Tool
{
    protected string $description = 'Browse the latest locally saved observation per Shopify order. Filter by exact order number, Shopify ID or observation date. No external requests. Results cover observed orders only.';

    public function handle(Request $request): Response
    {
        $input = $request->validate([
            'order_number' => ['nullable', 'string', 'max:100'],
            'shopify_id' => ['nullable', 'string', 'regex:/\A[0-9]{1,32}\z/'],
            'observed_since' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $store = request()->attributes->get('activeStore');
        abort_unless($store instanceof Store, 401);

        return Response::json($this->report($store, $input));
    }

    /**
     * @param  array{order_number?:string|null,shopify_id?:string|null,observed_since?:string|null,page?:int|null}  $input
     * @return array<string,mixed>
     */
    public function report(Store $store, array $input): array
    {
        $query = OrderObservation::query()->where('store_id', $store->id)
            ->where('id', '=', function (Builder $latest): void {
                $latest->select('id')->from('order_observations as latest')
                    ->whereColumn('latest.store_id', 'order_observations.store_id')
                    ->whereColumn('latest.shopify_id', 'order_observations.shopify_id')
                    ->latest('observed_at')->latest('id')->limit(1);
            });
        if (isset($input['shopify_id'])) {
            $query->where('shopify_id', $input['shopify_id']);
        }
        if (isset($input['order_number'])) {
            $query->where('order_number', ltrim(trim($input['order_number']), '#'));
        }
        if (isset($input['observed_since'])) {
            $query->where('observed_at', '>=', $input['observed_since'].' 00:00:00');
        }

        $orders = $query
            ->latest('observed_at')->latest('id')
            ->simplePaginate(25, ['id', 'order_number', 'shopify_id', 'source', 'observed_at', 'summary'], 'page', $input['page'] ?? 1);

        return [
            'orders' => $orders->getCollection()->map(fn (OrderObservation $order): array => [
                ...$order->only(['order_number', 'shopify_id', 'source', 'observed_at']),
                'financial_status' => $order->summary['financial_status'] ?? null,
                'fulfillment_status' => $order->summary['fulfillment_status'] ?? null,
                'order_updated_at' => $order->summary['updated_at'] ?? null,
            ])->all(),
            'page' => $orders->currentPage(),
            'has_more' => $orders->hasMorePages(),
        ];
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'order_number' => $schema->string()->max(100),
            'shopify_id' => $schema->string()->max(32),
            'observed_since' => $schema->string()->description('Inclusive observation date in YYYY-MM-DD format.'),
            'page' => $schema->integer()->min(1)->max(10000),
        ];
    }
}
