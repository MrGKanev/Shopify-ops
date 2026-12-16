<?php

namespace App\Integrations\Mcp;

use App\IssueStatus;
use App\Models\ShipmentMovementObservation;
use App\Models\Store;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class PostPushChangesTool extends Tool
{
    protected string $description = 'List open, verified Shopify-to-ShipStation differences after a push. Includes changed field names, timestamps, case links and locally observed label status without exposing address values.';

    public function handle(Request $request): Response
    {
        $input = $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:10000']]);
        $store = request()->attributes->get('activeStore');
        abort_unless($store instanceof Store, 401);

        return Response::json($this->report($store, (int) ($input['page'] ?? 1)));
    }

    /** @return array<string,mixed> */
    public function report(Store $store, int $page = 1): array
    {
        $cases = $store->operationalIssues()->where('source_tool', 'order_changed_after_push')
            ->whereIn('status', IssueStatus::active())->latest('last_seen_at')->latest('id')->simplePaginate(25, page: $page);
        $numbers = $cases->getCollection()->map(fn ($case): string => ltrim((string) ($case->payload['order_number'] ?? ''), '#'))->unique();
        $labels = $store->shipmentMovementObservations()->where('account_fingerprint', ShipmentMovementObservation::accountFingerprint($store))
            ->whereIn('order_number', $numbers->merge($numbers->map(fn (string $number): string => '#'.$number)))
            ->where('classification', '!=', 'voided')->latest('checked_at')
            ->get(['order_number', 'shipment_id', 'checked_at'])->groupBy(fn (ShipmentMovementObservation $label): string => ltrim($label->order_number, '#'));
        $rows = [];
        foreach ($cases->items() as $case) {
            $order = ltrim((string) ($case->payload['order_number'] ?? ''), '#');
            $diff = (array) ($case->payload['diff'] ?? []);
            $keys = array_keys($diff);
            $fields = array_values(array_intersect(['items', 'requestedShippingService'], $keys));
            if (array_filter($keys, fn ($key): bool => is_string($key) && str_starts_with($key, 'shipTo.')) !== []) {
                $fields[] = 'shipping_address';
            }
            if (isset($diff['items'])) {
                $expected = array_column($diff['items']['shopify'] ?? [], 'quantity', 'key');
                $actual = array_column($diff['items']['shipstation'] ?? [], 'quantity', 'key');
                if (array_intersect_key($expected, $actual) != array_intersect_key($actual, $expected)) {
                    $fields[] = 'quantities';
                }
            }

            $label = $labels->get($order)?->first();
            $rows[] = [
                'order_number' => $order,
                'changed_fields' => $fields,
                'shipstation_status' => $case->payload['shipstation_status'] ?? null,
                'pushed_at' => $case->payload['pushed_at'] ?? null,
                'last_seen_at' => $case->last_seen_at,
                'observed_shipment_id' => $label?->shipment_id,
                'last_label_check_at' => $label?->checked_at,
                'path' => route('operational-issues.show', $case, absolute: false),
            ];
        }

        return ['source_coverage' => 'verified_local_post_push_cases', 'rows' => $rows, 'page' => $page, 'has_more' => $cases->hasMorePages()];
    }

    /** @return array<string,mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['page' => $schema->integer()->min(1)->max(10000)];
    }
}
