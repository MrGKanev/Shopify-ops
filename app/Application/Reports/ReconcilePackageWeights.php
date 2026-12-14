<?php

namespace App\Application\Reports;

use App\Domain\Reports\CustomsReadinessAnalyzer;
use App\Models\PackageMeasurement;
use App\Models\ShippingBillingEntry;
use App\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ReconcilePackageWeights
{
    public function __construct(private readonly CustomsReadinessAnalyzer $weights) {}

    /** @return array<string,mixed> */
    public function handle(Store $store, string $orderNumber, int $page, ?Carbon $from = null, ?Carbon $until = null, bool $firstObserved = false): array
    {
        $names = [$orderNumber, '#'.$orderNumber];
        $account = ShippingBillingEntry::accountFingerprint($store);
        $dateField = $firstObserved ? 'first_observed_at' : 'observed_at';
        $declarations = DB::table('shipment_weight_declarations')->where('store_id', $store->id)
            ->where('account_fingerprint', $account)->where('order_number', $orderNumber)
            ->when($from !== null, fn ($query) => $query->where($dateField, '>=', $from))
            ->when($until !== null, fn ($query) => $query->where($dateField, '<', $until))
            ->latest('observed_at')->latest('id')
            ->simplePaginate(10, page: $page);
        $labels = array_map(fn (object $declaration): array => (array) $declaration, $declarations->items());
        $billing = $store->shippingBillingEntries()->where('account_fingerprint', $account)
            ->whereIn('shipment_id', array_column($labels, 'shipment_id'))->where('excluded', false)
            ->whereIn('type', ['label_charge', 'adjustment_debit', 'adjustment_credit'])->latest('posted_at')->latest('id')
            ->limit(1001)->get();
        $billingTruncated = $billing->count() > 1000;
        $billingByShipment = $billing->take(1000)->groupBy('shipment_id');
        $packingSessions = $store->packingSessions()->whereIn('order_number', $names)->select('id');
        $measurementQuery = PackageMeasurement::query()->whereIn('packing_session_id', $packingSessions);
        $measurements = (clone $measurementQuery)->whereIn('label_tracking_hash', array_filter(array_column($labels, 'label_tracking_hash')))
            ->latest('id')->limit(1001)->get();
        $measurementTruncated = $measurements->count() > 1000;
        $measurementsByLabel = $measurements->take(1000)->groupBy('label_tracking_hash');

        $duplicateLabels = DB::table('shipment_weight_declarations')->where('store_id', $store->id)->where('account_fingerprint', $account)
            ->whereIn('label_tracking_hash', array_filter(array_column($labels, 'label_tracking_hash')))
            ->groupBy('label_tracking_hash')->havingRaw('COUNT(*) > 1')->pluck('label_tracking_hash')->flip();
        $rows = [];
        foreach ($labels as $label) {
            $entries = $billingByShipment->get($label['shipment_id']) ?? collect();
            $matching = $entries->filter(fn (ShippingBillingEntry $entry): bool => (string) $entry->order_id === $label['order_id']
                && in_array($entry->order_number, $names, true) && $label['label_tracking_hash'] !== null
                && PackageMeasurement::trackingHash((string) $entry->tracking_number) === $label['label_tracking_hash']
                && (empty($entry->carrier) || $label['carrier'] === null || strcasecmp($entry->carrier, $label['carrier']) === 0));
            $packageCounts = $matching->map(fn (ShippingBillingEntry $entry) => $entry->weight_evidence['label_package_count'] ?? null)
                ->push($label['package_count'])->filter(fn (mixed $value): bool => $value !== null)->map(fn (mixed $value): int => (int) $value)->unique()->values()->all();
            $packages = $measurementsByLabel->get($label['label_tracking_hash'] ?? '');
            $groups = $packages?->groupBy(fn (PackageMeasurement $measurement): string => implode(':', [
                $measurement->packing_session_id, $measurement->generation, $measurement->package_number,
            ]));
            $status = match (true) {
                $label['label_tracking_hash'] === null => 'label_identity_missing',
                $duplicateLabels->has($label['label_tracking_hash']) || ($groups?->count() ?? 0) > 1 => 'ambiguous_package',
                $measurementTruncated => 'measurement_evidence_truncated',
                $billingTruncated => 'billing_evidence_truncated',
                $entries->count() !== $matching->count() => 'billing_identity_conflict',
                $packageCounts === [] => 'package_count_unverified',
                $packageCounts !== [1] => 'single_package_not_confirmed',
                $groups === null || $groups->isEmpty() => 'measurement_missing',
                default => 'package_linked',
            };
            $measured = $status === 'package_linked' ? $packages->first() : null;
            $declared = $label['weight'] === null ? null : json_decode($label['weight'], true, flags: JSON_THROW_ON_ERROR);
            $grams = $this->weights->grams($declared['value'] ?? null, $declared['unit'] ?? null);

            $rows[] = [
                'shipment_id' => $label['shipment_id'], 'link_status' => $status,
                'declared' => ['source' => 'shipstation_shipment', 'observed_at' => $label['observed_at'], 'value' => $declared, 'grams' => $grams],
                'measured' => $measured?->only(['id', 'packing_session_id', 'generation', 'package_number', 'weight_g', 'length_mm', 'width_mm', 'height_mm', 'created_at']),
                'billing' => $matching->map(function (ShippingBillingEntry $entry) use ($measured): array {
                    $actual = $this->billingWeight($entry, 'actual_weight');
                    $billable = $this->billingWeight($entry, 'billable_weight');

                    return [
                        'entry_id' => $entry->id, 'transaction_id' => $entry->transaction_id, 'type' => $entry->type,
                        'posted_at' => $entry->posted_at->toDateString(),
                        'actual' => $actual, 'billable' => $billable,
                        'actual_minus_measured_g' => $actual === null || $measured === null ? null : round($actual['grams'] - $measured->weight_g, 3),
                        'billable_minus_actual_g' => $billable === null || $actual === null ? null : round($billable['grams'] - $actual['grams'], 3),
                    ];
                })->values()->all(),
                'declared_minus_measured_g' => $measured === null || $grams === null ? null : round($grams - $measured->weight_g, 3),
            ];
        }

        return [
            'order_number' => $orderNumber, 'source_coverage' => 'local_records_only',
            'billing_truncated' => $billingTruncated,
            'observed_measurements' => $measurementQuery->count(),
            'shipments' => $rows, 'page' => $declarations->currentPage(), 'has_more' => $declarations->hasMorePages(),
        ];
    }

    /** @return array{value:string,unit:string,grams:float}|null */
    private function billingWeight(ShippingBillingEntry $entry, string $field): ?array
    {
        $value = $entry->weight_evidence[$field] ?? null;
        $unit = $entry->weight_evidence[$field.'_unit'] ?? null;
        $grams = $this->weights->grams($value, $unit);

        return is_string($value) && is_string($unit) && $grams !== null ? ['value' => $value, 'unit' => $unit, 'grams' => $grams] : null;
    }
}
