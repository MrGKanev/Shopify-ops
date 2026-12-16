<?php

namespace App\Application\Reports;

use App\Models\McpKlaviyoObservation;
use App\Models\Store;
use App\Models\User;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Carbon;

class CompareLocalKlaviyoPeriods
{
    /** @return array<string,mixed> */
    public function handle(Store $store, User $operator, Carbon $start, Carbon $end, Carbon $previousStart, Carbon $previousEnd): array
    {
        $connection = $store->mcpConnections()->where('user_id', $operator->id)->where('provider', 'klaviyo')->first();
        $authorization = $connection->credentials['authorization_id'] ?? null;
        if ($connection === null || ! is_string($authorization)) {
            return ['status' => 'no_current_authorization', 'comparisons' => []];
        }

        $observations = McpKlaviyoObservation::query()->where('mcp_connection_id', $connection->id)
            ->where('authorization_id', $authorization)->whereIn('tool', ['get_campaign_report', 'get_flow_report'])
            ->latest('observed_at')->latest('id')->limit(501)->get();
        $periods = [[], []];
        foreach ($observations->take(500) as $observation) {
            $context = $observation->summary['context'] ?? [];
            $scope = $observation->summary['comparison_scope'] ?? null;
            if (! is_string($scope) || ! isset($context['currency'], $context['timezone'], $context['attribution_window'], $context['conversion_metric_id'])
                || ($context['timezone'] !== $store->shopTimezone())) {
                continue;
            }

            $key = hash('sha256', json_encode([$observation->tool, $scope, $context['currency'], $context['timezone'],
                $context['attribution_window'], $context['conversion_metric_id'], strlen((string) ($context['timeframe.start'] ?? '')) === 10], JSON_THROW_ON_ERROR));
            if ($this->matches($context, $start, $end)) {
                $periods[0][$key] ??= $observation;
            }
            if ($this->matches($context, $previousStart, $previousEnd)) {
                $periods[1][$key] ??= $observation;
            }
        }

        $comparisons = [];
        foreach (array_slice(array_intersect_key($periods[0], $periods[1]), 0, 10, true) as $key => $current) {
            $previous = $periods[1][$key];
            $previousRows = [];
            foreach ($previous->summary['rows'] ?? [] as $row) {
                $previousRows[$this->groupKey($row['groupings'])][] = $row;
            }
            $currentRows = [];
            foreach ($current->summary['rows'] ?? [] as $row) {
                $currentRows[$this->groupKey($row['groupings'])][] = $row;
            }
            $deltas = [];
            foreach ($currentRows as $group => $rows) {
                if (count($rows) !== 1 || count($previousRows[$group] ?? []) !== 1) {
                    continue;
                }
                $row = $rows[0];
                $before = $previousRows[$group][0]['statistics'];
                $metrics = [];
                foreach (array_intersect_key($row['statistics'], $before) as $statistic => $value) {
                    if ((is_int($value) || is_float($value)) && (is_int($before[$statistic]) || is_float($before[$statistic]))) {
                        $metrics[$statistic] = ['current' => $value, 'previous' => $before[$statistic], 'change' => $value - $before[$statistic]];
                    }
                }
                if ($metrics !== []) {
                    $deltas[] = ['groupings' => $row['groupings'], 'metrics' => $metrics];
                }
            }
            $comparisons[] = ['tool' => $current->tool, 'context' => $current->summary['context'],
                'previous_context' => $previous->summary['context'], 'current_observed_at' => $current->observed_at,
                'previous_observed_at' => $previous->observed_at, 'comparable_groups' => count($deltas), 'groups' => array_slice($deltas, 0, 25)];
        }

        return [
            'status' => $comparisons === [] ? 'no_comparable_archived_reports' : 'archived_group_comparison',
            'latest_observed_at' => $observations->first()?->observed_at,
            'current_scopes' => count($periods[0]), 'previous_scopes' => count($periods[1]),
            'partial' => $observations->count() > 500 || count(array_intersect_key($periods[0], $periods[1])) > 10,
            'comparisons' => $comparisons,
        ];
    }

    /** @param array<string,mixed> $context */
    private function matches(array $context, Carbon $start, Carbon $end): bool
    {
        $startValue = $context['timeframe.start'] ?? null;
        $endValue = $context['timeframe.end'] ?? null;
        if ($startValue === $start->toDateString() && $endValue === $end->toDateString()) {
            return true;
        }

        return $this->matchesInstant($startValue, $start->copy()->startOfDay())
            && $this->matchesInstant($endValue, $end->copy()->endOfDay());
    }

    private function matchesInstant(mixed $value, Carbon $expected): bool
    {
        if (! is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})\z/', $value) !== 1) {
            return false;
        }
        try {
            return Carbon::parse($value)->timestamp === $expected->timestamp;
        } catch (InvalidFormatException) {
            return false;
        }
    }

    /** @param array<string,mixed> $group */
    private function groupKey(array $group): string
    {
        ksort($group);

        return json_encode($group, JSON_THROW_ON_ERROR);
    }
}
