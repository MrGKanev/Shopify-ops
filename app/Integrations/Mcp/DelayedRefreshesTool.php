<?php

namespace App\Integrations\Mcp;

use App\Application\Operations\LoadImportFreshness;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class DelayedRefreshesTool extends Tool
{
    protected string $description = 'Review missed or failed MCP archive refreshes, recorded ShipStation import delays, and Shopify webhook failures in the last 24 hours. Uses local evidence and the configured archive schedule.';

    public function __construct(
        private readonly ArchiveRefreshStatusTool $archive,
        private readonly ArchiveRefreshState $states,
        private readonly LoadImportFreshness $imports,
    ) {}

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
        $now = now();
        $profiles = $this->archive->profiles($this->states, $store, $operator->id, includeAttempts: false);
        foreach ($profiles as &$profile) {
            $next = $profile['next_attempt_at'];
            $profile['health'] = match (true) {
                in_array($profile['status'], ['failed', 'stale', 'no_recorded_run'], true) => $profile['status'],
                $profile['status'] !== 'running' && $next !== null && Carbon::parse($next)->addHour()->lte($now) => 'refresh_overdue',
                default => $profile['status'],
            };
        }
        unset($profile);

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
}
