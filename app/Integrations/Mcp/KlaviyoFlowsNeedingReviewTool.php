<?php

namespace App\Integrations\Mcp;

use App\Models\McpKlaviyoObservation;
use App\Models\Store;
use App\Models\User;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class KlaviyoFlowsNeedingReviewTool extends Tool
{
    protected string $description = 'Review archived live Klaviyo flows with at least a 25% recipient drop or a 2 percentage point increase in the bounce share across comparable weeks. Includes sample counts and archive dates.';

    public function __construct(private readonly KlaviyoWeeklyTool $weekly) {}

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
        $weekly = $this->weekly->report($store, $operator);
        $connection = $store->mcpConnections()->where('user_id', $operator->id)->where('provider', 'klaviyo')->first();
        $authorization = $connection?->credentials['authorization_id'] ?? null;
        $metadata = [];
        if ($connection !== null && is_string($authorization)) {
            $observations = McpKlaviyoObservation::query()->where('mcp_connection_id', $connection->id)->where('authorization_id', $authorization)
                ->whereIn('tool', ['get_flow', 'get_flows'])->latest('observed_at')->latest('id')->limit(101)->get();
            foreach ($observations->take(100) as $observation) {
                foreach ($observation->summary['rows'] ?? [] as $flow) {
                    $metadata[$flow['id']] ??= [...$flow, 'observed_at' => $observation->observed_at];
                }
            }
        }

        $rows = [];
        $partial = ($weekly['partial'] ?? false) || (isset($observations) && $observations->count() > 100);
        foreach ($weekly['comparisons'] as $comparison) {
            if ($comparison['tool'] !== 'get_flow_report') {
                continue;
            }

            $partial = $partial || $comparison['comparable_groups'] > count($comparison['groups']);
            foreach ($comparison['groups'] as $group) {
                $id = $group['groupings']['flow_id'] ?? null;
                $flow = $metadata[$id] ?? [];
                $volumes = $group['metrics']['recipients'] ?? null;
                if (($flow['status'] ?? null) !== 'live' || ($flow['archived'] ?? false) === true || $volumes === null || $volumes['previous'] < 100) {
                    continue;
                }

                $bounces = $group['metrics']['bounced'] ?? null;
                $beforeRate = $bounces === null ? null : 100 * $bounces['previous'] / $volumes['previous'];
                $currentRate = $bounces === null || $volumes['current'] <= 0 ? null : 100 * $bounces['current'] / $volumes['current'];
                $drop = 100 * ($volumes['previous'] - $volumes['current']) / $volumes['previous'];
                $increase = $beforeRate === null || $currentRate === null ? null : $currentRate - $beforeRate;
                if ($drop < 25 && ($volumes['current'] < 100 || $increase === null || $increase < 2)) {
                    continue;
                }

                $rows[] = [
                    'flow_id' => $id, 'name' => $flow['name'] ?? $id, 'groupings' => $group['groupings'],
                    'recipients' => $volumes, 'recipient_drop_pct' => round($drop, 2),
                    'previous_bounce_pct' => $beforeRate === null ? null : round($beforeRate, 2),
                    'current_bounce_pct' => $currentRate === null ? null : round($currentRate, 2),
                    'metadata_observed_at' => $flow['observed_at'], 'report_observed_at' => $comparison['current_observed_at'],
                ];
            }
        }

        return [
            'window' => $weekly['window'], 'previous_window' => $weekly['previous_window'], 'status' => $weekly['status'],
            'known_flows' => count($metadata), 'partial' => $partial, 'rows' => $rows,
        ];
    }
}
