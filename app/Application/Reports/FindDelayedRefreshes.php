<?php

namespace App\Application\Reports;

use App\Application\Operations\LoadImportFreshness;
use App\Models\Store;
use Illuminate\Support\Carbon;

/**
 * Missed or failed archive refreshes, ShipStation import delays and Shopify webhook failures in the last 24 hours.
 */
class FindDelayedRefreshes
{
    public function __construct(private readonly LoadImportFreshness $imports) {}

    /**
     * @param  list<array<string,mixed>>  $archiveProfiles  The operator's archive refresh checkpoints, without attempts.
     * @return array<string,mixed>
     */
    public function handle(Store $store, array $archiveProfiles): array
    {
        $now = now();
        $profiles = array_map(fn (array $profile): array => [...$profile, 'health' => $this->health($profile, $now)], $archiveProfiles);
        $imports = $this->imports->handle($store);
        $webhooks = $store->webhookEvents();

        return [
            'source_coverage' => 'local_schedule_checkpoints_and_import_observations',
            'as_of' => $now->toIso8601String(),
            'profiles' => $profiles,
            'shipstation_import' => [
                'beyond_grace' => $imports['freshness']['beyond_grace'],
                'last_run' => $imports['last_run'],
                'last_success_at' => $imports['last_success_at'],
                'path' => route('operational-issues.import-freshness', absolute: false),
            ],
            'shopify_webhooks' => [
                'last_received_at' => (clone $webhooks)->max('occurred_at'),
                'failed_last_24_hours' => $webhooks->where('occurred_at', '>=', $now->copy()->subDay())
                    ->where('status', 'failed')->count(),
            ],
        ];
    }

    /** @param array<string,mixed> $profile */
    private function health(array $profile, Carbon $now): mixed
    {
        $next = $profile['next_attempt_at'];

        return match (true) {
            in_array($profile['status'], ['failed', 'stale', 'no_recorded_run'], true) => $profile['status'],
            $profile['status'] !== 'running' && $next !== null && Carbon::parse($next)->addHour()->lte($now) => 'refresh_overdue',
            default => $profile['status'],
        };
    }
}
