<?php

namespace App\Integrations\Mcp;

use App\Models\DriftReview;
use App\Models\OperationalIssue;
use App\Models\OrderObservation;
use App\Models\PackageMeasurement;
use App\Models\PushLog;
use App\Models\ShipmentMovementObservation;
use App\Models\Store;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Spatie\Activitylog\Models\Activity;

#[IsReadOnly]
class OrderOperationsTool extends Tool
{
    protected string $description = 'Read local Shopify order snapshots, operational cases, packing history, ShipStation pushes, shipment observations and drift reviews for an exact order number. An empty result only means no matching local evidence was recorded. Use order-lookup-tool for live Shopify status.';

    public function handle(Request $request): Response
    {
        $input = $request->validate([
            'order_number' => ['required', 'string', 'max:100', 'regex:/\A#?[a-zA-Z0-9_-]+\z/'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $store = request()->attributes->get('activeStore');
        abort_unless($store instanceof Store, 401);

        $number = ltrim($input['order_number'], '#');
        $names = [$number, '#'.$number];
        $page = $input['page'] ?? 1;

        $issues = $store->operationalIssues()
            ->where(fn ($query) => $query->whereIn('payload->order_number', $names)
                ->orWhere(fn ($query) => $query->whereIn('source_tool', ['run_audit', 'shipstation_sync', 'shipment_movement'])->whereIn('reference', $names)))
            ->latest('last_seen_at')->latest('id')
            ->simplePaginate(25, ['id', 'title', 'reference', 'source_tool', 'status', 'priority', 'owner_user_id', 'due_date', 'waiting_reason', 'occurrences', 'first_seen_at', 'last_seen_at', 'resolved_at', 'payload'], 'page', $page);

        $sessions = $store->packingSessions()->whereIn('order_number', $names)->latest('id')
            ->simplePaginate(3, ['id', 'order_gid', 'order_number', 'generation', 'status', 'lines', 'verified_at', 'created_at', 'updated_at'], 'page', $page);

        $history = Activity::query()->where('log_name', 'operator-actions')
            ->where('subject_type', $store->packingSessions()->getRelated()->getMorphClass())
            ->whereIn('subject_id', $store->packingSessions()->whereIn('order_number', $names)->select('id'))
            ->whereIn('description', ['start_packing_session', 'restart_packing_session', 'verify_packing_session'])
            ->latest('id')->simplePaginate(3, ['id', 'subject_id', 'description', 'properties', 'created_at'], 'page', $page);

        $pushes = PushLog::query()->where('store_id', $store->id)->whereIn('order_number', $names)
            ->latest('pushed_at')->latest('id')
            ->simplePaginate(25, ['id', 'shopify_id', 'shipstation_order_id', 'pushed_at', 'status', 'error_category'], 'page', $page);

        $shipments = ShipmentMovementObservation::query()->where('store_id', $store->id)->whereIn('order_number', $names)
            ->latest('checked_at')->latest('id')
            ->simplePaginate(25, ['id', 'shipment_id', 'carrier', 'classification', 'carrier_acceptance_at', 'last_progress_at', 'checked_at'], 'page', $page);

        $driftReviews = DriftReview::query()->where('store_id', $store->id)->whereIn('order_number', $names)
            ->latest('id')->simplePaginate(25, ['id', 'fingerprint', 'updated_at'], 'page', $page);

        $observations = OrderObservation::query()->where('store_id', $store->id)->where('order_number', $number)
            ->latest('observed_at')->latest('id')
            ->simplePaginate(3, ['id', 'shopify_id', 'source', 'first_observed_at', 'observed_at', 'summary'], 'page', $page);

        $measurements = PackageMeasurement::query()
            ->whereIn('packing_session_id', $store->packingSessions()->whereIn('order_number', $names)->select('id'))
            ->latest('id')->simplePaginate(15, ['id', 'packing_session_id', 'generation', 'package_number', 'package_type',
                'weight_g', 'length_mm', 'width_mm', 'height_mm', 'created_at'], 'page', $page);

        return Response::json([
            'order_number' => $number,
            'page' => $page,
            'shopify_observations' => $observations->items(),
            'issues' => $issues->getCollection()->map(fn (OperationalIssue $issue): array => [
                ...Arr::except($issue->toArray(), 'payload'),
                'active' => $issue->status->isActive(),
                'evidence' => (object) Arr::only($issue->payload ?? [], match ($issue->source_tool) {
                    'shipstation_sync' => ['shipstation_order_id', 'shipment_id', 'findings', 'warning_only'],
                    'order_changed_after_push' => ['webhook_event_id', 'shipstation_order_id', 'shipstation_status', 'pushed_at'],
                    'warehouse_receipt_comparison' => ['return_gid', 'fulfillment_line_gid', 'location_gid', 'warehouse_quantity', 'restocked_quantity', 'receipt_ids', 'disposition_ids'],
                    'return_exceptions' => ['return_id', 'return_status', 'kind', 'next_action', 'quantity', 'started_at', 'due_at'],
                    default => [],
                }),
                'path' => route('operational-issues.show', $issue, absolute: false),
            ])->all(),
            'packing_sessions' => $sessions->items(),
            'package_measurements' => $measurements->items(),
            'packing_history' => $history->items(),
            'shipstation_pushes' => $pushes->items(),
            'shipment_observations' => $shipments->items(),
            'drift_reviews' => $driftReviews->items(),
            'has_more' => $issues->hasMorePages() || $sessions->hasMorePages() || $history->hasMorePages()
                || $pushes->hasMorePages() || $shipments->hasMorePages() || $driftReviews->hasMorePages() || $observations->hasMorePages() || $measurements->hasMorePages(),
        ]);
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'order_number' => $schema->string()->required(),
            'page' => $schema->integer()->min(1)->max(10000),
        ];
    }
}
