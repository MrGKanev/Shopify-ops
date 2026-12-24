<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\CompareLocalOperationsPeriods;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class LocalOperationsTrendsTool extends StoreTool
{
    protected string $description = 'Compare two completed store-local calendar periods for shipments, package weights, warehouse receipts and compatible Klaviyo reports. Includes daily shipment status counts by carrier and the most recent saved fulfillment SLA scan for each day, if available. Reads local data. Defaults to the last seven completed days and the preceding seven days.';

    public function handle(Request $request, CompareLocalOperationsPeriods $report): Response
    {
        $input = $request->validate([
            'start_date' => ['nullable', 'required_with:end_date', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'required_with:start_date', 'date_format:Y-m-d'],
            'previous_start_date' => ['nullable', 'required_with:previous_end_date', 'date_format:Y-m-d'],
            'previous_end_date' => ['nullable', 'required_with:previous_start_date', 'date_format:Y-m-d'],
        ]);
        $store = $this->activeStore();
        $operator = $this->operator();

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

        return Response::json($report->handle($store, $operator, $start, $end, $previousStart, $previousEnd));
    }

    /** @return array<string,mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'start_date' => $schema->string()->format('date')->description('Inclusive current start date, YYYY-MM-DD.'),
            'end_date' => $schema->string()->format('date')->description('Inclusive current end date, YYYY-MM-DD.'),
            'previous_start_date' => $schema->string()->format('date')->description('Inclusive comparison start date, YYYY-MM-DD.'),
            'previous_end_date' => $schema->string()->format('date')->description('Inclusive comparison end date, YYYY-MM-DD.'),
        ];
    }
}
