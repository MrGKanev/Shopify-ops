<?php

namespace App\Console\Commands;

use App\Integrations\Mcp\ArchiveCatalogSearch;
use App\Integrations\Mcp\ArchiveKlaviyoResult;
use App\Integrations\Mcp\RemoteMcpClient;
use App\Models\McpCatalogObservation;
use App\Models\McpConnection;
use App\Models\McpKlaviyoObservation;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Client\Primitives\Tool;
use RuntimeException;
use Throwable;

class RefreshMcpArchive extends Command implements Isolatable
{
    protected $signature = 'mcp:refresh-archive {--status : Show refresh status without calling providers} {--prune : Remove expired observations} {--reindex : Index existing catalog variants}';

    protected $description = 'Refresh approved read-only MCP archive profiles and manage local retention';

    public function handle(RemoteMcpClient $clients, ArchiveCatalogSearch $catalog, ArchiveKlaviyoResult $klaviyo): int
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

            return self::SUCCESS;
        }

        $profiles = config('mcp-archive.refresh_profiles');
        if (! is_array($profiles) || ! array_is_list($profiles)) {
            $this->error('MCP archive refresh profiles must be a JSON list.');

            return self::INVALID;
        }

        $failed = false;
        foreach ($profiles as $profile) {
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
            $allowed = $isCatalog
                ? $target === $shop && $catalog->enabled($shop) && in_array($name, ArchiveCatalogSearch::TOOLS, true)
                : $connection?->provider === 'klaviyo' && is_string($authorization) && $target === $connection->account && in_array($name, ['get_campaign_report', 'get_flow_report'], true);
            if (! $allowed || $connection === null || $connection->user === null || ! $connection->user->can('run-audits')
                || ! $connection->user->stores()->whereKey($connection->store_id)->exists()) {
                $this->error("MCP connection {$connectionId} is unavailable for this refresh.");
                $failed = true;

                continue;
            }

            $key = 'mcp-archive:'.hash('sha256', json_encode([$connectionId, $shop, $authorization, $name, $arguments], JSON_THROW_ON_ERROR));
            $cache = Cache::store('database');
            $state = $cache->get($key, []);
            if ($this->option('status')) {
                $this->line("{$connectionId} {$name}: ".json_encode(Arr::only($state, ['status', 'last_success_at', 'last_attempt_at']), JSON_THROW_ON_ERROR));

                continue;
            }
            if (($state['next_at'] ?? 0) > now()->timestamp) {
                continue;
            }
            $state['last_attempt_at'] = now()->toIso8601String();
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
                $current = $connection->fresh();
                if ($result->isError || $current === null || ($isCatalog
                    ? $current->store()->value('shopify_store') !== $shop
                    : ($current->credentials['authorization_id'] ?? null) !== $authorization)) {
                    throw new RuntimeException('Provider result could not be archived.');
                }
                $resultData = $result->structuredContent ?? json_decode($result->text(), true, 32);
                $rows = match (true) {
                    $name === 'get_product' => data_get($resultData, 'product'),
                    $isCatalog => data_get($resultData, 'products'),
                    default => data_get($resultData, 'data.attributes.results') ?? data_get($resultData, 'results'),
                };
                if (! is_array($rows)) {
                    throw new RuntimeException('Provider returned an unrecognized archive payload.');
                }
                $catalog->handle($connection, $name, $arguments, $result);
                $klaviyo->handle($connection, $name, $arguments, $result);
                unset($state['failures']);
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
                    unset($state['cursor'], $state['pages']);
                    $state['status'] = 'complete';
                    $state['last_success_at'] = now()->toIso8601String();
                    $state['next_at'] = now()->addHours($interval)->timestamp;
                }
            } catch (Throwable $exception) {
                $state['status'] = 'failed';
                $state['failures'] = ($state['failures'] ?? 0) + 1;
                if ($state['failures'] >= 3) {
                    unset($state['cursor'], $state['pages'], $state['failures']);
                }
                $state['next_at'] = now()->addHours(2)->timestamp;
                Log::warning('MCP archive refresh failed.', ['connection_id' => $connectionId, 'tool' => $name, 'exception_type' => $exception::class]);
                $failed = true;
            }
            $cache->put($key, $state, now()->addDays(60));
            $this->line("{$connectionId} {$name}: {$state['status']}");
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
