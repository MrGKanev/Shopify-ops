<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\ShippingBillingCosts;
use App\Models\ShipmentMovementObservation;
use App\Models\ShippingBillingEntry;
use App\Models\Store;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class VoidedLabelsWithoutCreditTool extends Tool
{
    private const DEFAULT_REVIEW_DAYS = 14;

    protected string $description = 'Review locally confirmed void labels with an unambiguous original imported charge and missing or insufficient label credit after the recorded refund due date, or no net label credit 14 days after local void confirmation when no refund expectation is set.';

    public function __construct(private readonly ShippingBillingCosts $billing) {}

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
        $today = today($store->shopTimezone());
        $voided = $store->shipmentMovementObservations()->where('account_fingerprint', ShipmentMovementObservation::accountFingerprint($store))
            ->where('classification', 'voided')->where('checked_at', '<', $today->copy()->addDay()->utc())
            ->latest('checked_at')->latest('id')->simplePaginate(20, page: $page);
        $ids = array_values($voided->getCollection()->map(fn (ShipmentMovementObservation $label): string => $label->shipment_id)->all());
        $base = $store->shippingBillingEntries()->where('account_fingerprint', ShippingBillingEntry::accountFingerprint($store))
            ->whereIn('shipment_id', $ids)->where('type', 'label_charge')->where('excluded', false)
            ->where('posted_at', '<', $today->copy()->addDay()->toDateString())->get()->groupBy('shipment_id');
        $data = $this->billing->forShipments($store, $ids);
        $rows = [];
        $unverified = 0;
        foreach ($voided->items() as $label) {
            $charges = $base->get($label->shipment_id);
            $charge = $charges?->count() === 1 ? $charges->first() : null;
            $match = $charge === null || $data['truncated'] ? null : $this->billing->match(
                $data['groups'], $label->shipment_id, $charge->order_id, $label->order_number, $charge->currency,
            );
            if ($match === null || $match['base_count'] !== 1 || $match['refund_status'] === 'review_required') {
                $unverified++;

                continue;
            }

            $voidDate = $label->checked_at->setTimezone($store->shopTimezone());
            $fallback = $match['expected_refund'] === null && $voidDate->addDays(self::DEFAULT_REVIEW_DAYS)->toDateString() <= $today->toDateString()
                && BigDecimal::of($match['refunds'])->isZero() && BigDecimal::of($charge->amount)->isGreaterThan(0);
            if ($match['refund_status'] !== 'overdue' && ! $fallback) {
                continue;
            }

            $posted = $charge->posted_at->toDateString();
            $rows[] = [
                'order_number' => $label->order_number, 'shipment_id' => $label->shipment_id,
                'void_observed_at' => $label->checked_at,
                'charge' => $charge->amount, 'currency' => $charge->currency, 'net_label_refund' => $match['refunds'],
                'outstanding_refund' => $match['outstanding_refund'],
                'due_date' => $match['refund_due_at'] ?? $voidDate->addDays(self::DEFAULT_REVIEW_DAYS)->toDateString(),
                'basis' => $fallback ? 'no_credit_after_review_window' : 'configured_refund_overdue',
                'path' => route('shipping-billing.index', ['entry_id' => $charge->id, 'start_date' => $posted, 'end_date' => $posted], absolute: false),
            ];
        }

        return [
            'source_coverage' => 'local_void_confirmations_and_imported_billing',
            'examined' => $voided->count(), 'unverified' => $unverified,
            'rows' => $rows, 'page' => $page, 'has_more' => $voided->hasMorePages(),
        ];
    }

    /** @return array<string,mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['page' => $schema->integer()->min(1)->max(10000)];
    }
}
