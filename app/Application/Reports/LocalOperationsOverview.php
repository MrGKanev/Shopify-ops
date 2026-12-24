<?php

namespace App\Application\Reports;

use App\Application\Operations\TrackWarehouseReceiptReview;
use App\Enums\IssueStatus;
use App\Models\McpKlaviyoObservation;
use App\Models\ShippingBillingEntry;
use App\Models\Store;
use App\Models\User;
use App\Models\WarehouseReceipt;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class LocalOperationsOverview
{
    public const SHIPMENT_EXCEPTIONS = ['carrier_exception', 'delivery_attempt', 'no_acceptance_record', 'no_recent_progress'];

    public function __construct(private readonly ReconcilePackageWeights $weights, private readonly TrackWarehouseReceiptReview $receipts) {}

    /** @return array<string,mixed> */
    public function handle(Store $store, User $operator, Carbon $from, Carbon $until): array
    {
        $shipments = $store->shipmentMovementObservations()->forStoreAccount($store)
            ->where('checked_at', '>=', $from)->where('checked_at', '<', $until);
        $exceptions = (clone $shipments)->whereIn('classification', self::SHIPMENT_EXCEPTIONS);
        $carriers = (clone $exceptions)->select('carrier')->selectRaw('count(*) as total')
            ->groupBy('carrier')->orderByDesc('total')->orderBy('carrier')->limit(10)->get();
        $shipmentCases = $store->operationalIssues()->where('source_tool', 'shipment_movement')
            ->whereIn('status', IssueStatus::active())->where('last_seen_at', '>=', $from)->where('last_seen_at', '<', $until)
            ->latest('last_seen_at')->latest('id')->limit(5)->get();

        $exceptionClassifications = implode(', ', array_fill(0, count(self::SHIPMENT_EXCEPTIONS), '?'));
        $shipmentTotals = (clone $shipments)->toBase()->selectRaw('count(*) as checks')
            ->selectRaw("sum(case when classification in ({$exceptionClassifications}) then 1 else 0 end) as exceptions", self::SHIPMENT_EXCEPTIONS)
            ->first();

        return [
            'shipmentChecks' => (int) ($shipmentTotals->checks ?? 0),
            'shipmentExceptions' => (int) ($shipmentTotals->exceptions ?? 0),
            'shipmentCarriers' => $carriers,
            'shipmentCases' => $shipmentCases,
            'packaging' => $this->packaging($store, $from, $until),
            'returns' => $this->returns($store, $from, $until),
            'klaviyo' => $this->klaviyo($store, $operator, $from, $until),
        ];
    }

    /** @return array<string,mixed> */
    public function packaging(Store $store, Carbon $from, Carbon $until, bool $firstObserved = false): array
    {
        $dateField = $firstObserved ? 'first_observed_at' : 'observed_at';
        $declared = DB::table('shipment_weight_declarations')->where('store_id', $store->id)
            ->where('account_fingerprint', ShippingBillingEntry::accountFingerprint($store))
            ->where($dateField, '>=', $from)->where($dateField, '<', $until);
        $orders = (clone $declared)->select('order_number')->selectRaw("MAX({$dateField}) AS latest")
            ->groupBy('order_number')->orderByDesc('latest')->orderBy('order_number')->limit(16)->pluck('order_number');
        $examined = $compared = $different = $actualCompared = $actualDifferent = $billableCompared = $billableDifferent = 0;
        $partial = $orders->count() > 15;
        $examples = [];
        $evidenceGaps = [];
        $gapExamples = [];
        $results = $this->weights->handleMany($store, $orders->take(15)->map(fn (mixed $orderNumber): string => (string) $orderNumber)->values()->all(), 1, $from, $until, $firstObserved);
        foreach ($results as $orderNumber => $result) {
            $orderNumber = (string) $orderNumber;
            $partial = $partial || $result['has_more'] || $result['billing_truncated'];
            foreach ($result['shipments'] as $shipment) {
                $examined++;
                $gaps = $this->weights->evidenceGaps($shipment);
                foreach ($gaps as $gap) {
                    $evidenceGaps[$gap] = ($evidenceGaps[$gap] ?? 0) + 1;
                }
                if ($gaps !== [] && count($gapExamples) < 10) {
                    $gapExamples[] = ['order_number' => $orderNumber, 'shipment_id' => $shipment['shipment_id'], 'reasons' => $gaps];
                }
                $partial = $partial || $shipment['link_status'] === 'measurement_evidence_truncated';
                if ($shipment['link_status'] === 'package_linked') {
                    $actual = array_values(array_unique(array_filter(array_column(array_column($shipment['billing'], 'actual'), 'grams'))));
                    $billingDeltas = array_values(array_unique(array_filter(array_column($shipment['billing'], 'billable_minus_actual_g'), is_float(...))));
                    if (count($actual) === 1) {
                        $actualCompared++;
                        $actualDifferent += (int) (abs($actual[0] - $shipment['measured']['weight_g']) >= 1);
                        if (count($billingDeltas) === 1) {
                            $billableCompared++;
                            $billableDifferent += (int) (abs($billingDeltas[0]) >= 1);
                        }
                    }
                }
                $delta = $shipment['declared_minus_measured_g'];
                if ($delta === null) {
                    continue;
                }

                $compared++;
                if (abs($delta) >= 1) {
                    $different++;
                    if (count($examples) < 10) {
                        $examples[] = ['order_number' => $orderNumber, ...$shipment];
                    }
                }
            }
        }

        arsort($evidenceGaps);

        return ['declared' => $declared->count(), 'examined' => $examined, 'compared' => $compared, 'different' => $different,
            'actual_compared' => $actualCompared, 'actual_different' => $actualDifferent,
            'billable_compared' => $billableCompared, 'billable_different' => $billableDifferent,
            'partial' => $partial, 'examples' => $examples, 'evidence_gap_counts' => (object) $evidenceGaps, 'evidence_gap_examples' => $gapExamples];
    }

    /** @return array<string,mixed> */
    private function returns(Store $store, Carbon $from, Carbon $until): array
    {
        $receipts = WarehouseReceipt::query()->where('store_id', $store->id)->where('created_at', '>=', $from)->where('created_at', '<', $until);
        $cases = $store->operationalIssues()->where('source_tool', 'warehouse_receipt_comparison')
            ->where('first_seen_at', '>=', $from)->where('first_seen_at', '<', $until);
        $reviewed = [];
        foreach ((clone $cases)->latest('first_seen_at')->latest('id')->limit(10)->get() as $case) {
            $reviewed[] = ['case' => $case, 'comparison' => $this->receipts->latest($case)];
        }

        $receiptTotals = $receipts->toBase()
            ->selectRaw('sum(case when reverses_id is null then 1 else 0 end) as receipts')
            ->selectRaw('sum(case when reverses_id is not null then 1 else 0 end) as reversals')
            ->first();
        $activeStatuses = IssueStatus::active();
        $caseTotals = $cases->toBase()->selectRaw('count(*) as opened')
            ->selectRaw('sum(case when status in ('.implode(', ', array_fill(0, count($activeStatuses), '?')).') then 1 else 0 end) as active', array_map(fn (IssueStatus $status): string => $status->value, $activeStatuses))
            ->first();

        return [
            'receipts' => (int) ($receiptTotals->receipts ?? 0),
            'reversals' => (int) ($receiptTotals->reversals ?? 0),
            'opened_cases' => (int) ($caseTotals->opened ?? 0),
            'active_cases' => (int) ($caseTotals->active ?? 0),
            'reviewed' => $reviewed,
            'unverified' => count(array_filter($reviewed, fn (array $row): bool => $row['comparison']['status'] === 'unverified')),
            'discrepant' => count(array_filter($reviewed, fn (array $row): bool => in_array($row['comparison']['status'], ['restocked_above_receipts', 'received_above_restock'], true))),
        ];
    }

    /** @return array{connected:bool, reports:list<array<string,mixed>>,partial:bool} */
    private function klaviyo(Store $store, User $operator, Carbon $from, Carbon $until): array
    {
        $connection = $store->mcpConnections()->where('user_id', $operator->id)->where('provider', 'klaviyo')->first();
        $authorization = $connection->credentials['authorization_id'] ?? null;
        if ($connection === null || ! is_string($authorization)) {
            return ['connected' => false, 'reports' => [], 'partial' => false];
        }
        $archived = McpKlaviyoObservation::query()->where('mcp_connection_id', $connection->id)->where('authorization_id', $authorization)
            ->whereIn('tool', ['get_campaign_report', 'get_flow_report'])->where('observed_at', '>=', $from)->where('observed_at', '<', $until)
            ->where('id', '=', function (Builder $latest) use ($from, $until): void {
                $latest->from('mcp_klaviyo_observations as latest')->select('latest.id')
                    ->whereColumn('latest.mcp_connection_id', 'mcp_klaviyo_observations.mcp_connection_id')
                    ->whereColumn('latest.authorization_id', 'mcp_klaviyo_observations.authorization_id')
                    ->whereColumn('latest.tool', 'mcp_klaviyo_observations.tool')->whereColumn('latest.scope_hash', 'mcp_klaviyo_observations.scope_hash')
                    ->where('latest.observed_at', '>=', $from)->where('latest.observed_at', '<', $until)
                    ->latest('latest.observed_at')->latest('latest.id')->limit(1);
            })->latest('observed_at')->latest('id')->limit(9)->get();
        $reports = [];
        foreach ($archived->take(8) as $report) {
            $reports[] = [
                'tool' => $report->tool, 'observed_at' => $report->observed_at,
                'context' => $report->summary['context'] ?? [],
                'row_count' => count($report->summary['rows'] ?? []),
                'rows' => array_slice($report->summary['rows'] ?? [], 0, 10),
            ];
        }

        return ['connected' => true, 'reports' => $reports, 'partial' => $archived->count() > 8];
    }
}
