<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\CompareLocalKlaviyoPeriods;
use App\Application\Reports\LocalOperationsRollups;
use App\Models\Store;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class LocalOperationsTrendsTool extends Tool
{
    protected string $description = 'Compare two completed store-local calendar periods for shipments, package weights, warehouse receipts and compatible Klaviyo reports. Includes daily shipment status counts by carrier and the most recent saved fulfillment SLA scan for each day, if available. Reads local data. Defaults to the last seven completed days and the preceding seven days.';

    public function handle(Request $request, LocalOperationsRollups $rollups, CompareLocalKlaviyoPeriods $klaviyo): Response
    {
        $input = $request->validate([
            'start_date' => ['nullable', 'required_with:end_date', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'required_with:start_date', 'date_format:Y-m-d'],
            'previous_start_date' => ['nullable', 'required_with:previous_end_date', 'date_format:Y-m-d'],
            'previous_end_date' => ['nullable', 'required_with:previous_start_date', 'date_format:Y-m-d'],
        ]);
        $store = request()->attributes->get('activeStore');
        $operator = request()->user();
        abort_unless($store instanceof Store && $operator instanceof User, 401);

        $timezone = $store->shopTimezone();
        $today = today($timezone);
        $end = Carbon::parse($input['end_date'] ?? $today->copy()->subDay()->toDateString(), $timezone);
        $start = Carbon::parse($input['start_date'] ?? $end->copy()->subDays(6)->toDateString(), $timezone);
        $days = (int) $start->diffInDays($end) + 1;
        $previousEnd = Carbon::parse($input['previous_end_date'] ?? $start->copy()->subDay()->toDateString(), $timezone);
        $previousStart = Carbon::parse($input['previous_start_date'] ?? $previousEnd->copy()->subDays($days - 1)->toDateString(), $timezone);
        if ($days < 1 || $days > 31 || $start->gt($end) || $end->gte($today) || $previousStart->gt($previousEnd)
            || $previousEnd->gte($start) || (int) $previousStart->diffInDays($previousEnd) + 1 !== $days) {
            return Response::error('Choose two ordered, non-overlapping completed periods of equal length, up to 31 days each.');
        }

        return Response::json($this->report($rollups, $klaviyo, $store, $operator, $start, $end, $previousStart, $previousEnd));
    }

    /** @return array<string,mixed> */
    public function report(
        LocalOperationsRollups $rollups,
        CompareLocalKlaviyoPeriods $klaviyo,
        Store $store,
        User $operator,
        Carbon $start,
        Carbon $end,
        Carbon $previousStart,
        Carbon $previousEnd,
    ): array {
        $days = (int) $start->diffInDays($end) + 1;
        $current = $rollups->window($store, $start, $end);
        $previous = $rollups->window($store, $previousStart, $previousEnd);
        $rates = [];
        foreach ([
            'shipment_exceptions' => 'shipment_checks',
            'weight_different' => 'weight_compared',
            'carrier_actual_different' => 'carrier_actual_compared',
            'carrier_billable_different' => 'carrier_billable_compared',
        ] as $numerator => $denominator) {
            $currentRate = $this->rate($current['totals'][$numerator], $current['totals'][$denominator]);
            $previousRate = $this->rate($previous['totals'][$numerator], $previous['totals'][$denominator]);
            $coverageComplete = $current['materialized_days'] === $days && $previous['materialized_days'] === $days
                && ($denominator === 'shipment_checks'
                    ? ($current['days_with_local_shipment_checks'] === $days && $previous['days_with_local_shipment_checks'] === $days)
                    : ($current['partial_weight_days'] === 0 && $previous['partial_weight_days'] === 0));
            $rates[$numerator] = [
                'current' => $currentRate,
                'previous' => $previousRate,
                'change_percentage_points' => $coverageComplete && $currentRate['fraction'] !== null && $previousRate['fraction'] !== null
                    ? round(100 * ($currentRate['fraction'] - $previousRate['fraction']), 3) : null,
            ];
        }
        $countChanges = [];
        foreach (['receipts', 'reversals', 'return_cases_opened'] as $metric) {
            $countChanges[$metric] = $current['materialized_days'] === $days && $previous['materialized_days'] === $days
                ? $current['totals'][$metric] - $previous['totals'][$metric] : null;
        }

        return [
            'timezone' => $store->shopTimezone(), 'source_coverage' => 'local_records_only',
            'shipment_count_unit' => 'shipment_label_days',
            'current' => $current, 'previous' => $previous, 'rates' => $rates, 'return_count_changes' => $countChanges,
            'klaviyo' => $klaviyo->handle($store, $operator, $start, $end, $previousStart, $previousEnd),
        ];
    }

    /** @return array{count:int, denominator:int, fraction:float|null} */
    private function rate(int $count, int $denominator): array
    {
        return ['count' => $count, 'denominator' => $denominator, 'fraction' => $denominator === 0 ? null : $count / $denominator];
    }

    /** @return array<string,mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'start_date' => $schema->string()->description('Inclusive current start date, YYYY-MM-DD.'),
            'end_date' => $schema->string()->description('Inclusive current end date, YYYY-MM-DD.'),
            'previous_start_date' => $schema->string()->description('Inclusive comparison start date, YYYY-MM-DD.'),
            'previous_end_date' => $schema->string()->description('Inclusive comparison end date, YYYY-MM-DD.'),
        ];
    }
}
