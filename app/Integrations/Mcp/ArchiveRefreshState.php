<?php

namespace App\Integrations\Mcp;

use App\Models\McpConnection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ArchiveRefreshState
{
    public function __construct(private readonly ArchiveCatalogSearch $catalog) {}

    public function allows(McpConnection $connection, string $shop, string $target, string $tool): bool
    {
        return match ($connection->provider) {
            'shopify_catalog' => $target === $shop && $this->catalog->enabled($shop) && in_array($tool, ArchiveCatalogSearch::TOOLS, true),
            'klaviyo' => $target === $connection->account && is_string($connection->credentials['authorization_id'] ?? null)
                && in_array($tool, ['get_campaign_report', 'get_flow_report'], true),
            default => false,
        };
    }

    /** @param array<string, mixed> $arguments */
    public function key(McpConnection $connection, string $shop, string $tool, array $arguments): string
    {
        $authorization = $connection->credentials['authorization_id'] ?? null;

        return 'mcp-archive:'.hash('sha256', json_encode([$connection->id, $shop, $authorization, $tool, $arguments], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    public function get(string $key): array
    {
        $checkpoint = DB::table('mcp_archive_checkpoints')->where('profile_key', $key)->first();
        if ($checkpoint === null) {
            return $this->legacyState($key);
        }
        $state = $this->decode($checkpoint->state);
        if ($checkpoint->active_attempt_id !== null) {
            $state['status'] = $checkpoint->lease_until > now()->timestamp ? 'running' : 'stale';
        }

        return $state;
    }

    /** @return array{id:int,state:array<string,mixed>}|null */
    public function claim(McpConnection $connection, string $key, bool $backfill = false): ?array
    {
        return DB::transaction(function () use ($connection, $key, $backfill): ?array {
            McpConnection::query()->lockForUpdate()->findOrFail($connection->id);
            $query = DB::table('mcp_archive_checkpoints')->where('profile_key', $key);
            $checkpoint = (clone $query)->lockForUpdate()->first();
            $state = $checkpoint === null ? $this->legacyState($key) : $this->decode($checkpoint->state);
            $now = now();
            if (($checkpoint->lease_until ?? 0) > $now->timestamp || (! $backfill && ($state['next_at'] ?? 0) > $now->timestamp)) {
                return null;
            }
            if ($checkpoint === null) {
                DB::table('mcp_archive_checkpoints')->insert([
                    'profile_key' => $key, 'mcp_connection_id' => $connection->id, 'state' => $this->encode($state),
                ]);
            } elseif ($checkpoint->active_attempt_id !== null) {
                DB::table('mcp_archive_refresh_attempts')->where('id', $checkpoint->active_attempt_id)
                    ->update(['status' => 'stale', 'finished_at' => $now, 'failure_category' => 'lease_expired']);
            }
            if ($backfill) {
                unset($state['cursor'], $state['pages'], $state['rows'], $state['archived_rows'], $state['failures']);
            }
            $state['last_attempt_at'] = $now->toIso8601String();
            $id = DB::table('mcp_archive_refresh_attempts')->insertGetId([
                'profile_key' => $key, 'status' => 'running', 'started_at' => $now,
            ]);
            $query->update(['active_attempt_id' => $id, 'lease_until' => $now->addMinutes(10)->timestamp, 'state' => $this->encode($state)]);

            return ['id' => $id, 'state' => $state];
        }, 3);
    }

    /** @param array<string,mixed> $state */
    public function finish(McpConnection $connection, string $key, int $attemptId, array $state, ?int $rows, ?callable $archive = null, ?string $failure = null): void
    {
        DB::transaction(function () use ($connection, $key, $attemptId, $state, $rows, $archive, $failure): void {
            $current = McpConnection::query()->lockForUpdate()->findOrFail($connection->id);
            $query = DB::table('mcp_archive_checkpoints')->where('profile_key', $key)->where('active_attempt_id', $attemptId);
            $checkpoint = (clone $query)->lockForUpdate()->first();
            if ($checkpoint === null || $checkpoint->lease_until <= now()->timestamp) {
                throw new RuntimeException('MCP archive run no longer holds the checkpoint lease.');
            }

            $archivedRows = $archive === null ? null : $archive($current);
            if ($archivedRows !== null) {
                if ($state['status'] === 'complete') {
                    $state['last_completed_archived_rows'] = ($state['archived_rows'] ?? 0) + $archivedRows;
                    unset($state['archived_rows']);
                } else {
                    $state['archived_rows'] = ($state['archived_rows'] ?? 0) + $archivedRows;
                }
            }
            DB::table('mcp_archive_refresh_attempts')->where('id', $attemptId)->update([
                'status' => $state['status'], 'rows_received' => $rows, 'rows_archived' => $archivedRows, 'finished_at' => now(), 'failure_category' => $failure,
            ]);
            $query->update(['active_attempt_id' => null, 'lease_until' => null, 'state' => $this->encode($state)]);
        }, 3);
    }

    /** @return array<string,mixed> */
    private function legacyState(string $key): array
    {
        return Cache::store('database')->get($key, []);
    }

    /** @param array<string,mixed> $state */
    private function encode(array $state): string
    {
        return Crypt::encryptString(json_encode($state, JSON_THROW_ON_ERROR));
    }

    /** @return array<string,mixed> */
    private function decode(string $state): array
    {
        return json_decode(Crypt::decryptString($state), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<array<string,mixed>> */
    public function recentAttempts(string $key): array
    {
        $rows = DB::table('mcp_archive_refresh_attempts')->where('profile_key', $key)->latest('id')->limit(5)
            ->get(['status', 'started_at', 'finished_at', 'rows_received', 'rows_archived', 'failure_category']);

        return array_map(fn (object $row): array => (array) $row, array_values($rows->all()));
    }

    /** @param array<string, mixed> $state */
    public function save(string $key, array $state): void
    {
        Cache::store('database')->put($key, $state, now()->addDays(60));
    }

    /** @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    public function summary(array $state): array
    {
        return [
            'status' => $state['status'] ?? 'no_recorded_run',
            ...Arr::only($state, ['last_success_at', 'last_attempt_at', 'last_completed_pages', 'last_completed_rows', 'last_completed_archived_rows', 'last_failure_category']),
            'checkpointed_archived_rows' => $state['archived_rows'] ?? 0,
            'checkpointed_rows' => $state['rows'] ?? 0,
            'checkpointed_pages' => $state['pages'] ?? 0,
            'has_pending_page' => isset($state['cursor']),
        ];
    }
}
