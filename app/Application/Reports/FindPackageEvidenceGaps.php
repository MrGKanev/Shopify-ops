<?php

namespace App\Application\Reports;

use App\Models\PackingSession;
use App\Models\ShippingBillingEntry;
use App\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Local shipment declarations first observed in the window whose package evidence is missing or ambiguous, newest first by cursor.
 */
class FindPackageEvidenceGaps
{
    public function __construct(private readonly ReconcilePackageWeights $weights) {}

    /** @return array<string,mixed> */
    public function handle(Store $store, Carbon $start, Carbon $end, ?string $reason = null, ?int $beforeId = null): array
    {
        $candidates = DB::table('shipment_weight_declarations')->where('store_id', $store->id)
            ->where('account_fingerprint', ShippingBillingEntry::accountFingerprint($store))
            ->where('first_observed_at', '>=', $start->copy()->utc())
            ->where('first_observed_at', '<', $end->copy()->addDay()->utc())
            ->when($beforeId !== null, fn ($query) => $query->where('id', '<', $beforeId))
            ->latest('id')->limit(16)->get(['id', 'order_number', 'shipment_id', 'first_observed_at']);
        $page = $candidates->take(15);
        $orders = $page->pluck('order_number');
        $sessions = $store->packingSessions()->whereIn('order_number', $orders->merge($orders->map(fn (string $number): string => '#'.$number))->unique())
            ->get(['id', 'order_number'])->groupBy(fn (PackingSession $session): string => ltrim($session->order_number, '#'));

        $rows = [];
        foreach ($page as $candidate) {
            $result = $this->weights->handle($store, $candidate->order_number, 1, shipmentId: $candidate->shipment_id);
            $shipment = $result['shipments'][0] ?? null;
            if ($shipment === null) {
                continue;
            }
            $gaps = $this->weights->evidenceGaps($shipment);
            if ($gaps === [] || ($reason !== null && ! in_array($reason, $gaps, true))) {
                continue;
            }

            $rows[] = [
                'order_number' => $candidate->order_number,
                'shipment_id' => $candidate->shipment_id,
                'first_observed_at' => $candidate->first_observed_at,
                'reasons' => $gaps,
                'operator_confirmation_available' => $shipment['operator_confirmation_available'],
                'packing_candidates' => ($sessions->get($candidate->order_number) ?? collect())->map(fn (PackingSession $session): string => route('packing.show', $session, absolute: false))->values()->all(),
                'billing_records' => array_map(fn (array $entry): array => [
                    'entry_id' => $entry['entry_id'], 'posted_at' => $entry['posted_at'],
                    'path' => route('shipping-billing.index', [
                        'entry_id' => $entry['entry_id'], 'start_date' => $entry['posted_at'], 'end_date' => $entry['posted_at'],
                    ], absolute: false),
                ], array_slice($shipment['billing'], 0, 10)),
                'more_billing_records' => count($shipment['billing']) > 10,
            ];
        }

        return [
            'window' => ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'timezone' => $store->shopTimezone()],
            'source_coverage' => 'local_shipment_declarations',
            'reason' => $reason,
            'examined' => $page->count(),
            'rows' => $rows,
            'next_before_id' => $candidates->count() > 15 ? $page->last()?->id : null,
        ];
    }
}
