<?php

namespace App\Application\Reports;

use App\Domain\Reports\WeightUnitConverter;
use App\Models\PackageMeasurement;
use App\Models\ShippingBillingEntry;
use App\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ReconcilePackageWeights
{
    public const EVIDENCE_GAPS = [
        'label_identity_missing', 'ambiguous_package', 'measurement_evidence_truncated', 'billing_evidence_truncated',
        'billing_identity_conflict', 'package_count_unverified', 'single_package_not_confirmed', 'measurement_missing',
        'declared_weight_missing', 'no_matching_billing_record', 'carrier_actual_weight_missing', 'carrier_billable_weight_missing',
        'carrier_actual_weights_differ', 'carrier_billable_weights_differ',
    ];

    private const PAGE_SIZE = 10;

    private const EVIDENCE_LIMIT = 1000;

    public function __construct(private readonly WeightUnitConverter $weights) {}

    /** @return array<string,mixed> */
    public function handle(Store $store, string $orderNumber, int $page, ?Carbon $from = null, ?Carbon $until = null, bool $firstObserved = false, ?string $shipmentId = null): array
    {
        return $this->handleMany($store, [$orderNumber], $page, $from, $until, $firstObserved, $shipmentId)[$orderNumber];
    }

    /**
     * Reconciles several orders with one query per evidence source. Each order keeps its own page of
     * declarations and its own billing and measurement truncation limits, exactly as handle() reports them.
     *
     * @param  array<int,string>  $orderNumbers
     * @return array<string,array<string,mixed>> keyed by order number
     */
    public function handleMany(Store $store, array $orderNumbers, int $page = 1, ?Carbon $from = null, ?Carbon $until = null, bool $firstObserved = false, ?string $shipmentId = null): array
    {
        $orderNumbers = array_values(array_unique($orderNumbers));
        if ($orderNumbers === []) {
            return [];
        }
        $page = max(1, $page);
        $account = ShippingBillingEntry::accountFingerprint($store);
        $dateField = $firstObserved ? 'first_observed_at' : 'observed_at';
        $declarationsByOrder = DB::table('shipment_weight_declarations')->where('store_id', $store->id)
            ->where('account_fingerprint', $account)->whereIn('order_number', $orderNumbers)
            ->when($shipmentId !== null, fn ($query) => $query->where('shipment_id', $shipmentId))
            ->when($from !== null, fn ($query) => $query->where($dateField, '>=', $from))
            ->when($until !== null, fn ($query) => $query->where($dateField, '<', $until))
            ->latest('observed_at')->latest('id')
            ->groupLimit(self::PAGE_SIZE + 1, 'order_number')->offset(($page - 1) * self::PAGE_SIZE)->get()
            ->groupBy(fn (object $declaration): string => (string) $declaration->order_number);
        $allLabels = $declarationsByOrder->flatten(1)->map(fn (object $declaration): array => (array) $declaration)->all();
        $shipmentIds = array_values(array_unique(array_column($allLabels, 'shipment_id')));
        $hashes = array_values(array_unique(array_filter(array_column($allLabels, 'label_tracking_hash'))));

        $billingByShipment = $shipmentIds === [] ? collect() : $store->shippingBillingEntries()->where('account_fingerprint', $account)
            ->whereIn('shipment_id', $shipmentIds)->where('excluded', false)
            ->whereIn('type', ['label_charge', 'adjustment_debit', 'adjustment_credit'])->latest('posted_at')->latest('id')
            ->groupLimit(self::EVIDENCE_LIMIT + 1, 'shipment_id')->get()->groupBy('shipment_id');

        $namesByOrder = array_combine($orderNumbers, array_map(fn (string $orderNumber): array => [$orderNumber, '#'.$orderNumber], $orderNumbers));
        $sessionOrders = $store->packingSessions()->whereIn('order_number', array_merge(...array_values($namesByOrder)))
            ->pluck('order_number', 'id');
        $sessionIdsByOrder = array_map(fn (array $names): array => $sessionOrders->filter(fn (string $number): bool => in_array($number, $names, true))->keys()->all(), $namesByOrder);
        $sessionIds = $sessionOrders->keys()->all();
        $measurementsBySession = $sessionIds === [] || $hashes === [] ? collect() : PackageMeasurement::query()->fromSub(
            PackageMeasurement::query()->select('package_measurements.*')
                ->selectRaw('row_number() over (partition by packing_session_id, label_tracking_hash order by id desc) as evidence_rank')
                ->whereIn('packing_session_id', $sessionIds)->whereIn('label_tracking_hash', $hashes),
            'package_measurements',
        )->where('evidence_rank', '<=', self::EVIDENCE_LIMIT + 1)->get()->groupBy('packing_session_id');
        $measurementCounts = $sessionIds === [] ? collect() : PackageMeasurement::query()->whereIn('packing_session_id', $sessionIds)
            ->groupBy('packing_session_id')->selectRaw('packing_session_id, count(*) as total')->pluck('total', 'packing_session_id');

        $duplicateLabels = $hashes === [] ? collect() : DB::table('shipment_weight_declarations')->where('store_id', $store->id)->where('account_fingerprint', $account)
            ->whereIn('label_tracking_hash', $hashes)
            ->groupBy('label_tracking_hash')->havingRaw('COUNT(*) > 1')->pluck('label_tracking_hash')->flip();
        $links = $allLabels === [] ? collect() : DB::table('package_label_links as links')->whereIn('declaration_id', array_column($allLabels, 'id'))
            ->where('id', '=', function ($latest): void {
                $latest->from('package_label_links as latest')->select('latest.id')
                    ->whereColumn('latest.declaration_id', 'links.declaration_id')->latest('latest.id')->limit(1);
            })->get()->keyBy('declaration_id');
        $linkedMeasurements = $links->isEmpty() || $sessionIds === [] ? collect() : PackageMeasurement::query()->whereIn('packing_session_id', $sessionIds)
            ->whereKey($links->pluck('measurement_id')->all())->get()->keyBy('id');

        $results = [];
        foreach ($orderNumbers as $orderNumber) {
            $declarations = $declarationsByOrder->get($orderNumber) ?? collect();
            $labels = $declarations->take(self::PAGE_SIZE)->map(fn (object $declaration): array => (array) $declaration)->values()->all();
            $orderSessionIds = $sessionIdsByOrder[$orderNumber];
            $orderHashes = array_column($labels, 'label_tracking_hash');
            $billing = collect();
            foreach (array_unique(array_column($labels, 'shipment_id')) as $shipment) {
                $billing = $billing->concat($billingByShipment->get($shipment) ?? []);
            }
            $measurements = collect();
            foreach ($orderSessionIds as $sessionId) {
                $measurements = $measurements->concat($measurementsBySession->get($sessionId) ?? []);
            }
            $billing = $billing->sortBy([['posted_at', 'desc'], ['id', 'desc']])->values();
            $measurements = $measurements->filter(fn (PackageMeasurement $measurement): bool => in_array($measurement->label_tracking_hash, $orderHashes, true))
                ->sortByDesc('id')->values();
            $results[$orderNumber] = $this->reconcileOrder(
                $orderNumber, $labels, $billing, $measurements, $duplicateLabels, $links,
                $linkedMeasurements->filter(fn (PackageMeasurement $measurement): bool => in_array((int) $measurement->packing_session_id, $orderSessionIds, true)),
            ) + [
                'observed_measurements' => (int) collect($orderSessionIds)->sum(fn (int $sessionId): int => (int) $measurementCounts->get($sessionId, 0)),
                'operator_link_history' => $shipmentId === null || $labels === [] ? [] : DB::table('package_label_links')
                    ->whereIn('declaration_id', array_column($labels, 'id'))->latest('id')->limit(20)
                    ->get(['id', 'measurement_id', 'user_id', 'confirmed_at'])->all(),
                'page' => $page, 'has_more' => $declarations->count() > self::PAGE_SIZE,
            ];
        }

        return $results;
    }

    /**
     * @param  array<int,array<string,mixed>>  $labels
     * @param  Collection<int,ShippingBillingEntry>  $billing  newest first, at most EVIDENCE_LIMIT + 1 entries
     * @param  Collection<int,PackageMeasurement>  $measurements  newest first
     * @param  Collection<string,int>  $duplicateLabels
     * @param  Collection<int|string,\stdClass>  $links
     * @param  Collection<int,PackageMeasurement>  $linkedMeasurements
     * @return array<string,mixed>
     */
    private function reconcileOrder(string $orderNumber, array $labels, Collection $billing, Collection $measurements, Collection $duplicateLabels, Collection $links, Collection $linkedMeasurements): array
    {
        $names = [$orderNumber, '#'.$orderNumber];
        $billingTruncated = $billing->count() > self::EVIDENCE_LIMIT;
        $billingByShipment = $billing->take(self::EVIDENCE_LIMIT)->groupBy('shipment_id');
        $measurementTruncated = $measurements->count() > self::EVIDENCE_LIMIT;
        $measurementsByLabel = $measurements->take(self::EVIDENCE_LIMIT)->groupBy('label_tracking_hash');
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
            $link = $links->get($label['id']);
            $confirmed = $link !== null && $link->label_tracking_hash === $label['label_tracking_hash']
                ? $linkedMeasurements->get($link->measurement_id) : null;
            $canConfirm = $label['label_tracking_hash'] !== null && ! $duplicateLabels->has($label['label_tracking_hash'])
                && ! $billingTruncated && $entries->count() === $matching->count() && $packageCounts === [1];
            $status = match (true) {
                $label['label_tracking_hash'] === null => 'label_identity_missing',
                $duplicateLabels->has($label['label_tracking_hash']) || ($confirmed === null && ($groups?->count() ?? 0) > 1) => 'ambiguous_package',
                $measurementTruncated && $confirmed === null => 'measurement_evidence_truncated',
                $billingTruncated => 'billing_evidence_truncated',
                $entries->count() !== $matching->count() => 'billing_identity_conflict',
                $packageCounts === [] => 'package_count_unverified',
                $packageCounts !== [1] => 'single_package_not_confirmed',
                $confirmed === null && ($groups === null || $groups->isEmpty()) => 'measurement_missing',
                default => 'package_linked',
            };
            $measured = $status === 'package_linked' ? ($confirmed ?? $packages?->first()) : null;
            $declared = $label['weight'] === null ? null : json_decode($label['weight'], true, flags: JSON_THROW_ON_ERROR);
            $grams = $this->weights->grams($declared['value'] ?? null, $declared['unit'] ?? null);

            $rows[] = [
                'shipment_id' => $label['shipment_id'], 'link_status' => $status,
                'operator_confirmation_available' => $canConfirm,
                'operator_confirmation' => $measured !== null && $confirmed !== null
                    ? ['link_id' => $link->id, 'confirmed_at' => $link->confirmed_at] : null,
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
            'billing_truncated' => $billingTruncated, 'shipments' => $rows,
        ];
    }

    /** @param array<string,mixed> $shipment
     * @return list<string>
     */
    public function evidenceGaps(array $shipment): array
    {
        $gaps = [];
        if ($shipment['link_status'] !== 'package_linked') {
            $gaps[] = $shipment['link_status'];
        }
        if ($shipment['declared']['grams'] === null) {
            $gaps[] = 'declared_weight_missing';
        }
        if ($shipment['billing'] === []) {
            if (! in_array($shipment['link_status'], ['billing_evidence_truncated', 'billing_identity_conflict'], true)) {
                $gaps[] = 'no_matching_billing_record';
            }

            return $gaps;
        }
        foreach (['actual', 'billable'] as $kind) {
            $weights = array_unique(array_column(array_column($shipment['billing'], $kind), 'grams'));
            if ($weights === []) {
                $gaps[] = 'carrier_'.$kind.'_weight_missing';
            } elseif (count($weights) > 1) {
                $gaps[] = 'carrier_'.$kind.'_weights_differ';
            }
        }

        return $gaps;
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
