<?php

namespace App\Integrations\Mcp;

use App\Application\Operations\RaiseOperationalIssue;
use App\IssueStatus;
use App\Models\ShipmentMovementObservation;
use App\Models\Store;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class StalledShipmentsTool extends Tool
{
    protected string $description = 'List shipments with no recorded carrier acceptance or no recent movement as of their latest saved checks for the current ShipStation account. Default covers the last seven store-local calendar days. Includes check coverage and links to active cases.';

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
        $timezone = $store->shopTimezone();
        $end = today($timezone);
        $start = $end->copy()->subDays(6);
        $checks = $store->shipmentMovementObservations()
            ->where('account_fingerprint', ShipmentMovementObservation::accountFingerprint($store))
            ->where('checked_at', '>=', $start->copy()->utc())
            ->where('checked_at', '<', $end->copy()->addDay()->utc());
        $stalled = (clone $checks)->whereIn('classification', ['no_acceptance_record', 'no_recent_progress'])
            ->latest('checked_at')->latest('id')
            ->simplePaginate(25, ['id', 'identity', 'order_number', 'shipment_id', 'carrier', 'classification', 'checked_at',
                'carrier_acceptance_at', 'last_progress_at'], page: $page);
        $fingerprints = $stalled->getCollection()->mapWithKeys(fn (ShipmentMovementObservation $row): array => [
            $row->id => RaiseOperationalIssue::fingerprint('shipment_movement', $row->identity),
        ]);
        $cases = $store->operationalIssues()->where('source_tool', 'shipment_movement')
            ->whereIn('status', IssueStatus::active())->whereIn('fingerprint', $fingerprints->values())
            ->pluck('id', 'fingerprint');

        return [
            'window' => ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'timezone' => $timezone],
            'source_coverage' => 'latest_local_shipment_checks',
            'shipments_checked' => (clone $checks)->count(),
            'latest_check_at' => $checks->max('checked_at'),
            'rows' => $stalled->getCollection()->map(function (ShipmentMovementObservation $row) use ($fingerprints, $cases): array {
                $caseId = $cases->get($fingerprints->get($row->id));

                return [
                    ...$row->only(['order_number', 'shipment_id', 'carrier', 'classification', 'checked_at', 'carrier_acceptance_at', 'last_progress_at']),
                    'case_path' => $caseId === null ? null : route('operational-issues.show', $caseId, absolute: false),
                ];
            })->all(),
            'page' => $page,
            'has_more' => $stalled->hasMorePages(),
        ];
    }

    /** @return array<string,mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['page' => $schema->integer()->min(1)->max(10000)];
    }
}
