<?php

namespace App\Application\Reports;

use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Archived Klaviyo reports for the last seven completed store-local days against the preceding seven.
 */
class CompareKlaviyoWeeks
{
    public function __construct(private readonly CompareLocalKlaviyoPeriods $periods) {}

    /**
     * Campaign and flow comparisons with report freshness and matching scope coverage.
     *
     * @return array<string,mixed>
     */
    public function handle(Store $store, User $operator): array
    {
        [$start, $end, $previousStart, $previousEnd] = $this->weeks($store);

        return [
            ...$this->windows($store, $start, $end, $previousStart, $previousEnd),
            ...$this->periods->handle($store, $operator, $start, $end, $previousStart, $previousEnd),
        ];
    }

    /**
     * Known campaigns and flows whose archived reports are missing or incompatible in either week.
     *
     * @return array<string,mixed>
     */
    public function coverage(Store $store, User $operator): array
    {
        [$start, $end, $previousStart, $previousEnd] = $this->weeks($store);

        return [
            ...$this->windows($store, $start, $end, $previousStart, $previousEnd),
            ...$this->periods->coverage($store, $operator, $start, $end, $previousStart, $previousEnd),
        ];
    }

    /** @return array{Carbon, Carbon, Carbon, Carbon} */
    private function weeks(Store $store): array
    {
        $today = today($store->shopTimezone());

        return [$today->copy()->subDays(7), $today->copy()->subDay(), $today->copy()->subDays(14), $today->copy()->subDays(8)];
    }

    /** @return array{window: array{start_date: string, end_date: string, timezone: string}, previous_window: array{start_date: string, end_date: string}} */
    private function windows(Store $store, Carbon $start, Carbon $end, Carbon $previousStart, Carbon $previousEnd): array
    {
        return [
            'window' => ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'timezone' => $store->shopTimezone()],
            'previous_window' => ['start_date' => $previousStart->toDateString(), 'end_date' => $previousEnd->toDateString()],
        ];
    }
}
