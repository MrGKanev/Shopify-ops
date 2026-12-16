<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\CompareLocalKlaviyoPeriods;
use App\Models\Store;
use App\Models\User;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class KlaviyoReportGapsTool extends Tool
{
    protected string $description = 'Identify missing or incompatible archived reports for known Klaviyo campaigns and flows across the last two completed seven-day periods. Shows the latest archive observation and archived report end. No external requests.';

    public function __construct(private readonly CompareLocalKlaviyoPeriods $reports) {}

    public function handle(): Response
    {
        $store = request()->attributes->get('activeStore');
        $operator = request()->user();
        abort_unless($store instanceof Store && $operator instanceof User, 401);

        return Response::json($this->report($store, $operator));
    }

    /** @return array<string,mixed> */
    public function report(Store $store, User $operator): array
    {
        $timezone = $store->shopTimezone();
        $today = today($timezone);
        $start = $today->copy()->subDays(7);
        $end = $today->copy()->subDay();
        $previousStart = $today->copy()->subDays(14);
        $previousEnd = $today->copy()->subDays(8);

        return [
            'window' => ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'timezone' => $timezone],
            'previous_window' => ['start_date' => $previousStart->toDateString(), 'end_date' => $previousEnd->toDateString()],
            ...$this->reports->coverage($store, $operator, $start, $end, $previousStart, $previousEnd),
        ];
    }
}
