<?php

namespace App\Integrations\Mcp;

use App\Models\ShipmentMovementObservation;
use App\Models\Store;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class PackedAwaitingHandoffTool extends Tool
{
    protected string $description = 'Find verified packing sessions from the last 30 days with an active label checked afterward and no recorded carrier acceptance or scan. Shows the warehouse when observed and the time since packing.';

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
        $now = now('UTC');
        $packing = $store->packingSessions()->where('status', 'verified')
            ->whereBetween('verified_at', [$now->copy()->subDays(30), $now])
            ->oldest('verified_at')->oldest('id')->simplePaginate(25, page: $page);
        $numbers = $packing->getCollection()->pluck('order_number')->flatMap(fn (string $number): array => [$number, ltrim($number, '#'), '#'.ltrim($number, '#')])->unique();
        $labels = $store->shipmentMovementObservations()->where('account_fingerprint', ShipmentMovementObservation::accountFingerprint($store))
            ->whereIn('order_number', $numbers)->whereIn('classification', ['acceptance_grace', 'no_acceptance_record'])
            ->whereNull('carrier_acceptance_at')->whereNull('first_scan_at')->whereNull('last_progress_at')->where('checked_at', '<=', $now)
            ->get()->groupBy(fn (ShipmentMovementObservation $label): string => ltrim($label->order_number, '#'));

        $rows = [];
        foreach ($packing->items() as $session) {
            foreach ($labels->get(ltrim($session->order_number, '#')) ?? [] as $label) {
                if ($session->verified_at === null || $label->checked_at->lt($session->verified_at)) {
                    continue;
                }

                $rows[] = [
                    'order_number' => ltrim($session->order_number, '#'), 'shipment_id' => $label->shipment_id,
                    'warehouse_id' => $label->warehouse_id, 'carrier' => $label->carrier,
                    'packed_at' => $session->verified_at, 'last_checked_at' => $label->checked_at,
                    'hours_since_packing' => (int) $session->verified_at->diffInHours($now),
                    'path' => route('packing.show', $session, absolute: false),
                ];
            }
        }
        usort($rows, fn (array $a, array $b): int => [$a['warehouse_id'] === null, $a['warehouse_id'], -$a['hours_since_packing'], $a['shipment_id']]
            <=> [$b['warehouse_id'] === null, $b['warehouse_id'], -$b['hours_since_packing'], $b['shipment_id']]);

        return ['source_coverage' => 'verified_packing_and_subsequent_local_label_checks',
            'examined' => $packing->count(), 'rows' => $rows, 'page' => $page, 'has_more' => $packing->hasMorePages()];
    }

    /** @return array<string,mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['page' => $schema->integer()->min(1)->max(10000)];
    }
}
