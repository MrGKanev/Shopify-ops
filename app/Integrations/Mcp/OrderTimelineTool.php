<?php

namespace App\Integrations\Mcp;

use App\Models\IssueEntry;
use App\Models\OrderObservation;
use App\Models\ShipmentMovementObservation;
use App\Models\Store;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Spatie\Activitylog\Models\Activity;

#[IsReadOnly]
class OrderTimelineTool extends Tool
{
    private const SOURCES = ['shopify', 'shipstation_push', 'shipment_movement', 'shipment_transition', 'packing', 'package_measurement', 'case', 'case_entry'];

    protected string $description = 'Read a unified newest-first timeline and source freshness for an exact order from the token store. Uses only recorded evidence; missing rows do not confirm absence upstream.';

    public function handle(Request $request): Response
    {
        $input = $request->validate([
            'order_number' => ['required', 'string', 'max:100', 'regex:/\A#?[a-zA-Z0-9_-]+\z/'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $store = request()->attributes->get('activeStore');
        abort_unless($store instanceof Store, 401);

        $number = ltrim($input['order_number'], '#');
        $events = $this->events($store, $number);
        $timeline = DB::query()->fromSub(clone $events, 'events')
            ->orderByDesc('event_at')->orderBy('source')->orderByDesc('record_id')
            ->simplePaginate(30, ['*'], 'page', $input['page'] ?? 1);
        $freshness = DB::query()->fromSub($events, 'events')
            ->selectRaw('source, MAX(observed_at) AS latest_observed_at')->groupBy('source')->pluck('latest_observed_at', 'source');

        return Response::json([
            'order_number' => $number,
            'coverage' => 'local_records_only',
            'freshness' => array_map(fn (string $source): array => [
                'source' => $source,
                'status' => $freshness->has($source) ? 'observed' : 'no_local_record',
                'latest_observed_at' => $freshness->get($source),
            ], self::SOURCES),
            'events' => array_map(function (object $event): array {
                $row = (array) $event;
                $row['path'] = match ($row['source']) {
                    'case', 'case_entry' => route('operational-issues.show', $row['subject_id'], absolute: false),
                    'packing', 'package_measurement' => route('packing.show', $row['subject_id'], absolute: false),
                    default => null,
                };

                return $row;
            }, $timeline->items()),
            'page' => $timeline->currentPage(),
            'has_more' => $timeline->hasMorePages(),
        ]);
    }

    private function events(Store $store, string $number): Builder
    {
        $names = [$number, '#'.$number];
        $issues = $store->operationalIssues()
            ->where(fn ($query) => $query->whereIn('payload->order_number', $names)
                ->orWhere(fn ($query) => $query->whereIn('source_tool', ['run_audit', 'shipstation_sync', 'shipment_movement'])->whereIn('reference', $names)));
        $shopify = OrderObservation::query()->where('store_id', $store->id)->where('order_number', $number)->toBase()
            ->selectRaw('? AS source, id AS record_id, id AS subject_id, first_observed_at AS event_at, observed_at, source AS kind', ['shopify']);
        $pushes = $store->pushLogs()->whereIn('order_number', $names)->whereNotNull('pushed_at')->toBase()
            ->selectRaw('? AS source, id AS record_id, id AS subject_id, pushed_at AS event_at, pushed_at AS observed_at, status AS kind', ['shipstation_push']);
        $shipments = ShipmentMovementObservation::query()->where('store_id', $store->id)->whereIn('order_number', $names)->whereNotNull('checked_at')->toBase()
            ->selectRaw('? AS source, id AS record_id, id AS subject_id, checked_at AS event_at, checked_at AS observed_at, classification AS kind', ['shipment_movement']);
        $movementTransitions = DB::table('shipment_movement_transitions')->where('store_id', $store->id)
            ->where('account_fingerprint', ShipmentMovementObservation::accountFingerprint($store))->whereIn('order_number', $names)
            ->selectRaw('? AS source, id AS record_id, id AS subject_id, observed_at AS event_at, observed_at, classification AS kind', ['shipment_transition']);
        $sessions = $store->packingSessions()->whereIn('order_number', $names);
        $packing = Activity::query()->where('log_name', 'operator-actions')
            ->where('subject_type', $sessions->getRelated()->getMorphClass())
            ->whereIn('subject_id', $sessions->select('id'))
            ->whereIn('description', ['start_packing_session', 'restart_packing_session', 'verify_packing_session'])->whereNotNull('created_at')->toBase()
            ->selectRaw('? AS source, id AS record_id, subject_id, created_at AS event_at, created_at AS observed_at, description AS kind', ['packing']);
        $measurements = DB::table('package_measurements')
            ->whereIn('packing_session_id', $store->packingSessions()->whereIn('order_number', $names)->select('id'))
            ->selectRaw('? AS source, id AS record_id, packing_session_id AS subject_id, created_at AS event_at, created_at AS observed_at, ? AS kind', ['package_measurement', 'measured']);
        $cases = (clone $issues)->toBase()
            ->selectRaw('? AS source, id AS record_id, id AS subject_id, first_seen_at AS event_at, last_seen_at AS observed_at, ? AS kind', ['case', 'recorded']);
        $entries = IssueEntry::query()->where('store_id', $store->id)->whereNotNull('created_at')
            ->whereIn('operational_issue_id', $issues->select('id'))->toBase()
            ->selectRaw('? AS source, id AS record_id, operational_issue_id AS subject_id, created_at AS event_at, created_at AS observed_at, kind', ['case_entry']);

        return $shopify->unionAll($pushes)->unionAll($shipments)->unionAll($movementTransitions)->unionAll($packing)->unionAll($measurements)->unionAll($cases)->unionAll($entries);
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['order_number' => $schema->string()->required(), 'page' => $schema->integer()->min(1)->max(10000)];
    }
}
