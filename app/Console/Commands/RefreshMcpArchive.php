<?php

namespace App\Console\Commands;

use App\Integrations\Mcp\ArchiveCatalogSearch;
use App\Integrations\Mcp\ArchiveKlaviyoResult;
use App\Integrations\Mcp\ArchiveRefreshState;
use App\Integrations\Mcp\RemoteMcpClient;
use App\Models\McpCatalogObservation;
use App\Models\McpConnection;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Client\Primitives\Tool;
use RuntimeException;
use Throwable;

class RefreshMcpArchive extends Command implements Isolatable
{
    protected $signature = 'mcp:refresh-archive {--backfill= : Restart one configured profile by its zero-based index} {--status : Show refresh status without calling providers} {--prune : Remove expired archive records} {--preview-retention : Count expired records without deleting them} {--reindex : Index existing catalog variants}';

    protected $description = 'Refresh approved read-only MCP archive profiles and manage local retention';

    public function handle(RemoteMcpClient $clients, ArchiveCatalogSearch $catalog, ArchiveKlaviyoResult $klaviyo, ArchiveRefreshState $states): int
    {
        if ($this->option('reindex')) {
            McpCatalogObservation::query()->lazyById()->each($catalog->indexVariants(...));

            return self::SUCCESS;
        }
        if ($this->option('prune') || $this->option('preview-retention')) {
            return $this->applyRetention(preview: (bool) $this->option('preview-retention'));
        }

        $profiles = config('mcp-archive.refresh_profiles');
        if (! is_array($profiles) || ! array_is_list($profiles)) {
            $this->error('MCP archive refresh profiles must be a JSON list.');

            return self::INVALID;
        }

        $backfill = $this->option('backfill');
        if ($backfill !== null && (! ctype_digit((string) $backfill) || ! isset($profiles[(int) $backfill]) || $this->option('status'))) {
            $this->error('Select a configured profile index for backfill.');

            return self::INVALID;
        }

        $failed = false;
        foreach ($profiles as $index => $profile) {
            if ($backfill !== null && (int) $backfill !== $index) {
                continue;
            }
            $connectionId = data_get($profile, 'connection_id');
            $name = data_get($profile, 'tool');
            $arguments = data_get($profile, 'arguments', []);
            $target = data_get($profile, 'target');
            $interval = data_get($profile, 'interval_hours', 24);
            if (! is_int($connectionId) || ! is_string($target) || $target === '' || ! is_string($name) || ! is_array($arguments) || ! is_int($interval) || $interval < 1 || $interval > 720) {
                $this->error('Invalid MCP archive refresh profile.');
                $failed = true;

                continue;
            }

            $connection = McpConnection::query()->with(['store', 'user'])->find($connectionId);
            $shop = (string) $connection?->store?->shopify_store;
            $authorization = $connection?->credentials['authorization_id'] ?? null;
            $isCatalog = $connection?->provider === 'shopify_catalog';
            if ($connection === null || ! $states->allows($connection, $shop, $target, $name) || $connection->user === null || ! $connection->user->can('run-audits')
                || ! $connection->user->stores()->whereKey($connection->store_id)->exists()) {
                $this->error("MCP connection {$connectionId} is unavailable for this refresh.");
                $failed = true;

                continue;
            }

            $key = $states->key($connection, $shop, $name, $arguments);
            if ($this->option('status')) {
                $this->line("{$connectionId} {$name}: ".json_encode($states->summary($states->get($key)), JSON_THROW_ON_ERROR));

                continue;
            }
            $attempt = $states->claim($connection, $key, $backfill !== null);
            if ($attempt === null) {
                continue;
            }
            $state = $attempt['state'];
            $failure = 'provider_error';
            try {
                $client = $clients->client($connection);
                $tool = $client->tools(200)->get($name);
                if (! $tool instanceof Tool || (! $isCatalog && ($tool->annotations['readOnlyHint'] ?? false) !== true)) {
                    throw new RuntimeException('Approved archive tool is unavailable.');
                }
                if (isset($state['cursor'])) {
                    data_set($arguments, 'catalog.pagination.cursor', $state['cursor']);
                }
                $result = $client->callTool($tool, $arguments);
                if ($result->isError) {
                    throw new RuntimeException('Provider returned an error.');
                }
                $failure = 'schema_mismatch';
                $resultData = $result->structuredContent ?? json_decode($result->text(), true, 32);
                $rows = match (true) {
                    $name === 'get_product' => data_get($resultData, 'product'),
                    $isCatalog => data_get($resultData, 'products'),
                    default => data_get($resultData, 'data.attributes.results') ?? data_get($resultData, 'results'),
                };
                if (! is_array($rows) || ($name !== 'get_product' && ! array_is_list($rows))) {
                    throw new RuntimeException('Provider returned an unrecognized archive payload.');
                }
                $rowCount = $name === 'get_product' ? 1 : count($rows);
                if ($rowCount > 250) {
                    throw new RuntimeException('Provider returned more rows than the archive page limit.');
                }
                $state['rows'] = ($state['rows'] ?? 0) + $rowCount;
                unset($state['failures'], $state['last_failure_category']);
                $pagination = $isCatalog && $name === 'search_catalog' ? data_get($resultData, 'pagination') : null;
                if ($pagination !== null && (! is_array($pagination) || ! is_bool($pagination['has_next_page'] ?? null))) {
                    throw new RuntimeException('Provider returned an unrecognized archive pagination payload.');
                }

                $failure = 'invalid_cursor';
                $cursor = $pagination['cursor'] ?? null;
                if (($pagination['has_next_page'] ?? false) === true) {
                    if (! is_string($cursor) || $cursor === '' || strlen($cursor) > 4096 || $cursor === ($state['cursor'] ?? data_get($profile, 'arguments.catalog.pagination.cursor')) || ($state['pages'] ?? 0) >= 49) {
                        throw new RuntimeException('Invalid or exhausted pagination cursor.');
                    }
                    $state['cursor'] = $cursor;
                    $state['pages'] = ($state['pages'] ?? 0) + 1;
                    $state['status'] = 'partial';
                    $state['next_at'] = now()->addHour()->timestamp;
                } else {
                    $state['last_completed_pages'] = ($state['pages'] ?? 0) + 1;
                    $state['last_completed_rows'] = $state['rows'];
                    unset($state['cursor'], $state['pages'], $state['rows']);
                    $state['status'] = 'complete';
                    $state['last_success_at'] = now()->toIso8601String();
                    $state['next_at'] = now()->addHours($interval)->timestamp;
                }
                $failure = 'archive_commit_failed';
                $states->finish($connection, $key, $attempt['id'], $state, $rowCount,
                    function (McpConnection $current) use ($shop, $target, $name, $authorization, $arguments, $result, $states, $catalog, $klaviyo): int {
                        if ((string) $current->store()->value('shopify_store') !== $shop
                            || ($current->credentials['authorization_id'] ?? null) !== $authorization
                            || ! $states->allows($current, $shop, $target, $name)
                            || $current->user === null || ! $current->user->can('run-audits')
                            || ! $current->user->stores()->whereKey($current->store_id)->exists()) {
                            throw new RuntimeException('The connection changed during the refresh.');
                        }

                        return $current->provider === 'shopify_catalog'
                            ? $catalog->handle($current, $name, $arguments, $result)
                            : $klaviyo->handle($current, $name, $arguments, $result);
                    });
            } catch (Throwable $exception) {
                $state = $attempt['state'];
                $state['status'] = 'failed';
                $state['last_failure_category'] = $failure;
                $state['failures'] = ($state['failures'] ?? 0) + 1;
                if ($state['failures'] >= 3) {
                    unset($state['cursor'], $state['pages'], $state['rows'], $state['archived_rows'], $state['failures']);
                }
                $state['next_at'] = now()->addHours(2)->timestamp;
                Log::warning('MCP archive refresh failed.', ['connection_id' => $connectionId, 'tool' => $name, 'exception_type' => $exception::class]);
                try {
                    $states->finish($connection, $key, $attempt['id'], $state, null, failure: $failure);
                } catch (Throwable $checkpointError) {
                    Log::warning('MCP archive checkpoint could not be finalized.', ['connection_id' => $connectionId, 'exception_type' => $checkpointError::class]);
                }
                $failed = true;
            }
            $this->line("{$connectionId} {$name}: {$state['status']}");
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function applyRetention(bool $preview): int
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

        foreach ($policies as [$column, $days]) {
            if ($days !== null && filter_var($days, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                $this->error('Set retention periods to whole numbers of at least one day.');

                return self::INVALID;
            }
        }

        $now = now();
        if ($preview && $observationDays !== null) {
            $expiredObservations = DB::table('mcp_catalog_observations')->where('observed_at', '<', $now->copy()->subDays((int) $observationDays))->select('id');
            $cascade = DB::table('mcp_catalog_transitions')->where(function ($query) use ($expiredObservations): void {
                $query->whereIn('before_id', $expiredObservations)->orWhereIn('after_id', $expiredObservations);
            });
            $transitionDays = $policies['mcp_catalog_transitions'][1];
            if ($transitionDays !== null) {
                $cascade->where('observed_at', '>=', $now->copy()->subDays((int) $transitionDays));
            }
            $this->line("mcp_catalog_transitions: {$cascade->count()} additionally eligible through catalog observation deletion");
        }

        foreach ($policies as $table => [$column, $days]) {
            if ($days === null) {
                if ($preview) {
                    $this->line("{$table}: no separate expiry configured");
                }

                continue;
            }

            $cutoff = $now->copy()->subDays((int) $days);
            $expired = DB::table($table)->where($column, '<', $column === 'day' ? $cutoff->toDateString() : $cutoff);
            if ($preview) {
                $this->line("{$table}: {$expired->count()} directly eligible");
            } elseif ($column === 'day') {
                (clone $expired)->select('day')->distinct()->chunkById(31, function ($days) use ($expired): void {
                    (clone $expired)->whereIn('day', $days->pluck('day'))->delete();
                }, column: 'day');
            } else {
                (clone $expired)->select('id')->chunkById(500, function ($records) use ($expired): void {
                    (clone $expired)->whereIn('id', $records->pluck('id'))->delete();
                });
            }
        }

        return self::SUCCESS;
    }
}
