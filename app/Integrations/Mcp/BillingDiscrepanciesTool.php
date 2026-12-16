<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\ReconcilePackageWeights;
use App\Models\ShippingBillingEntry;
use App\Models\Store;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class BillingDiscrepanciesTool extends Tool
{
    protected string $description = 'Review imported ShipStation billing adjustments and measured, declared, carrier actual and billable weight differences on matched labels. Covers billing posted in the last seven store-local calendar days. Continue paging even if some pages have no findings.';

    public function __construct(private readonly ReconcilePackageWeights $weights) {}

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
        $entries = $store->shippingBillingEntries()->where('account_fingerprint', ShippingBillingEntry::accountFingerprint($store))
            ->where('posted_at', '>=', $start->toDateString())
            ->where('posted_at', '<', $end->copy()->addDay()->toDateString())
            ->where('excluded', false)->whereIn('type', ['label_charge', 'adjustment_credit', 'adjustment_debit'])
            ->latest('posted_at')->latest('id')->simplePaginate(15, page: $page);
        $shipments = [];
        $rows = [];
        $matched = 0;
        foreach ($entries->items() as $entry) {
            $order = ltrim((string) $entry->order_number, '#');
            $shipment = null;
            $billing = null;
            if ($order !== '' && $entry->shipment_id !== '') {
                $key = $order.':'.$entry->shipment_id;
                $shipments[$key] ??= $this->weights->handle($store, $order, 1, shipmentId: $entry->shipment_id)['shipments'];
                foreach ($shipments[$key] as $candidate) {
                    $billing = array_column($candidate['billing'], null, 'entry_id')[$entry->id] ?? null;
                    if ($billing !== null && ! in_array($candidate['link_status'], ['billing_identity_conflict', 'billing_evidence_truncated', 'ambiguous_package'], true)) {
                        $shipment = $candidate;
                        break;
                    }
                }
            }

            $matched += (int) ($shipment !== null);
            $weights = [
                'measured_g' => $shipment['measured']['weight_g'] ?? null,
                'declared_g' => $shipment['declared']['grams'] ?? null,
                'carrier_actual_g' => $shipment === null ? null : $billing['actual']['grams'] ?? null,
                'carrier_billable_g' => $shipment === null ? null : $billing['billable']['grams'] ?? null,
            ];
            $known = array_filter($weights, is_numeric(...));
            $differs = count($known) >= 2 && max($known) - min($known) >= 1;
            if (! $differs && $entry->type === 'label_charge') {
                continue;
            }

            $posted = $entry->posted_at->toDateString();
            $rows[] = [
                ...$entry->only(['order_number', 'shipment_id', 'type', 'amount', 'currency', 'reason']),
                'posted_at' => $posted,
                'weight_difference' => $differs,
                ...$weights,
                'path' => route('shipping-billing.index', ['entry_id' => $entry->id, 'start_date' => $posted, 'end_date' => $posted], absolute: false),
            ];
        }

        return [
            'window' => ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'timezone' => $timezone],
            'source_coverage' => 'imported_billing_and_matching_local_labels',
            'examined' => $entries->count(),
            'matched' => $matched,
            'rows' => $rows,
            'page' => $page,
            'has_more' => $entries->hasMorePages(),
        ];
    }

    /** @return array<string,mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['page' => $schema->integer()->min(1)->max(10000)];
    }
}
