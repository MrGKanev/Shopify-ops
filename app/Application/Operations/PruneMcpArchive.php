<?php

namespace App\Application\Operations;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Applies the local MCP archive retention periods (config mcp-archive.*_retention_days).
 *
 * A table with no configured period is kept. Deleting catalog observations also removes the catalog
 * transitions that reference them, so the preview reports those separately.
 */
class PruneMcpArchive
{
    /**
     * Counts the records pruning would remove; a null count means no period is configured for that table.
     *
     * @return array{cascaded_catalog_transitions: int|null, tables: array<string, int|null>}
     *
     * @throws InvalidArgumentException when a configured period is not a whole number of at least one day
     */
    public function preview(): array
    {
        $policies = $this->policies();
        $now = now();
        $cascaded = null;
        $observationDays = $policies['mcp_catalog_observations'][1];
        if ($observationDays !== null) {
            $expiredObservations = DB::table('mcp_catalog_observations')->where('observed_at', '<', $now->copy()->subDays((int) $observationDays))->select('id');
            $cascade = DB::table('mcp_catalog_transitions')->where(function (Builder $query) use ($expiredObservations): void {
                $query->whereIn('before_id', $expiredObservations)->orWhereIn('after_id', $expiredObservations);
            });
            $transitionDays = $policies['mcp_catalog_transitions'][1];
            if ($transitionDays !== null) {
                $cascade->where('observed_at', '>=', $now->copy()->subDays((int) $transitionDays));
            }
            $cascaded = $cascade->count();
        }

        $tables = [];
        foreach ($policies as $table => [$column, $days]) {
            $tables[$table] = $days === null ? null : $this->expired($table, $column, (int) $days, $now)->count();
        }

        return ['cascaded_catalog_transitions' => $cascaded, 'tables' => $tables];
    }

    /**
     * Deletes expired records in chunks.
     *
     * @throws InvalidArgumentException when a configured period is not a whole number of at least one day
     */
    public function prune(): void
    {
        $policies = $this->policies();
        $now = now();
        foreach ($policies as $table => [$column, $days]) {
            if ($days === null) {
                continue;
            }

            $expired = $this->expired($table, $column, (int) $days, $now);
            if ($column === 'day') {
                (clone $expired)->select('day')->distinct()->chunkById(31, function ($days) use ($expired): void {
                    (clone $expired)->whereIn('day', $days->pluck('day'))->delete();
                }, column: 'day');
            } else {
                (clone $expired)->select('id')->chunkById(500, function ($records) use ($expired): void {
                    (clone $expired)->whereIn('id', $records->pluck('id'))->delete();
                });
            }
        }
    }

    /**
     * @return array<string, array{string, mixed}> table => [timestamp column, retention days or null]
     */
    private function policies(): array
    {
        $observationDays = config('mcp-archive.retention_days');
        $policies = [
            'mcp_catalog_observations' => ['observed_at', $observationDays],
            'mcp_klaviyo_observations' => ['observed_at', $observationDays],
            'mcp_archive_refresh_attempts' => ['finished_at', config('mcp-archive.attempt_retention_days') ?? $observationDays],
            'mcp_catalog_transitions' => ['observed_at', config('mcp-archive.catalog_transition_retention_days')],
            'shipment_movement_transitions' => ['observed_at', config('mcp-archive.shipment_transition_retention_days')],
            'local_operations_daily_rollups' => ['day', config('mcp-archive.daily_rollup_retention_days')],
        ];

        foreach ($policies as [, $days]) {
            if ($days !== null && filter_var($days, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                throw new InvalidArgumentException('Set retention periods to whole numbers of at least one day.');
            }
        }

        return $policies;
    }

    private function expired(string $table, string $column, int $days, Carbon $now): Builder
    {
        $cutoff = $now->copy()->subDays($days);

        return DB::table($table)->where($column, '<', $column === 'day' ? $cutoff->toDateString() : $cutoff);
    }
}
