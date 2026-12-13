<?php

namespace App\Console\Commands;

use App\Integrations\Mcp\ArchiveCatalogSearch;
use App\Integrations\Mcp\ArchiveKlaviyoResult;
use App\Integrations\Mcp\ArchiveRefreshState;
use App\Integrations\Mcp\RemoteMcpClient;
use App\Models\McpCatalogObservation;
use App\Models\McpConnection;
use App\Models\McpKlaviyoObservation;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Client\Primitives\Tool;
use RuntimeException;
use Throwable;

class RefreshMcpArchive extends Command implements Isolatable
{
    protected $signature = 'mcp:refresh-archive {--backfill= : Restart one configured profile by its zero-based index} {--status : Show refresh status without calling providers} {--prune : Remove expired observations} {--reindex : Index existing catalog variants}';

    protected $description = 'Refresh approved read-only MCP archive profiles and manage local retention';

    public function handle(RemoteMcpClient $clients, ArchiveCatalogSearch $catalog, ArchiveKlaviyoResult $klaviyo, ArchiveRefreshState $states): int
    {
        if ($this->option('reindex')) {
            McpCatalogObservation::query()->lazyById()->each($catalog->indexVariants(...));

            return self::SUCCESS;
        }
        if ($this->option('prune')) {
            $days = (int) config('mcp-archive.retention_days');
            if ($days < 1) {
                $this->error('Set an archive retention period of at least one day.');

                return self::INVALID;
            }
            $cutoff = now()->subDays($days);
            foreach ([McpCatalogObservation::class, McpKlaviyoObservation::class] as $model) {
                $model::query()->where('observed_at', '<', $cutoff)->chunkById(500, fn ($rows) => $model::query()->whereKey($rows->modelKeys())->where('observed_at', '<', $cutoff)->delete());
            }

            DB::table('mcp_archive_refresh_attempts')->where('finished_at', '<', $cutoff)->chunkById(500, function ($attempts) use ($cutoff): void {
                DB::table('mcp_archive_refresh_attempts')->whereIn('id', $attempts->pluck('id'))->where('finished_at', '<', $cutoff)->delete();
            });

            return self::SUCCESS;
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
                $failure = 'invalid_cursor';
                $cursor = data_get($resultData, 'pagination.cursor');
                if ($isCatalog && $name === 'search_catalog' && data_get($resultData, 'pagination.has_next_page') === true) {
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
}
