<?php

namespace App\Application\Operations;

use App\Integrations\Mcp\ArchiveCatalogSearch;
use App\Integrations\Mcp\ArchiveKlaviyoResult;
use App\Integrations\Mcp\ArchiveRefreshState;
use App\Integrations\Mcp\RemoteMcpClient;
use App\Models\McpConnection;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Client\Primitives\Tool;
use RuntimeException;
use Throwable;

/**
 * Runs one page of an approved read-only MCP archive profile: claims the checkpoint lease, calls the provider,
 * validates the payload and pagination, then archives the rows and advances (or fails) the checkpoint.
 */
class RefreshMcpArchiveProfile
{
    /** Most rows one archive page may contain. */
    private const int PAGE_ROW_LIMIT = 250;

    /** A catalog walk stops at this many pages instead of following the provider forever. */
    private const int MAX_PAGES = 49;

    /** Consecutive failures after which the partial walk is discarded and restarted. */
    private const int FAILURES_BEFORE_RESTART = 3;

    public function __construct(
        private readonly RemoteMcpClient $clients,
        private readonly ArchiveCatalogSearch $catalog,
        private readonly ArchiveKlaviyoResult $klaviyo,
        private readonly ArchiveRefreshState $states,
    ) {}

    /**
     * The profile's connection, when it still exists, is approved for the profile target and its owner may run audits on its store.
     */
    public function authorizedConnection(McpArchiveRefreshProfile $profile): ?McpConnection
    {
        $connection = McpConnection::query()->with(['store', 'user'])->find($profile->connectionId);
        if ($connection === null
            || ! $this->states->allows($connection, $this->shop($connection), $profile->target, $profile->tool)
            || $connection->user === null || ! $connection->user->can('run-audits')
            || ! $connection->user->stores()->whereKey($connection->store_id)->exists()) {
            return null;
        }

        return $connection;
    }

    /**
     * @return array<string, mixed> the stored refresh summary, without calling the provider
     */
    public function status(McpConnection $connection, McpArchiveRefreshProfile $profile): array
    {
        return $this->states->summary($this->states->get($this->key($connection, $profile)));
    }

    /**
     * @return string|null the resulting status (partial, complete or failed), or null when the profile is not due or leased elsewhere
     */
    public function handle(McpConnection $connection, McpArchiveRefreshProfile $profile, bool $backfill = false): ?string
    {
        $shop = $this->shop($connection);
        $key = $this->key($connection, $profile);
        $attempt = $this->states->claim($connection, $key, $backfill);
        if ($attempt === null) {
            return null;
        }

        $name = $profile->tool;
        $arguments = $profile->arguments;
        $authorization = $connection->credentials['authorization_id'] ?? null;
        $isCatalog = $connection->provider === 'shopify_catalog';
        $state = $attempt['state'];
        $failure = 'provider_error';
        try {
            $client = $this->clients->client($connection);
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
            if ($rowCount > self::PAGE_ROW_LIMIT) {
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
                if (! is_string($cursor) || $cursor === '' || strlen($cursor) > 4096 || $cursor === ($state['cursor'] ?? $profile->configuredCursor()) || ($state['pages'] ?? 0) >= self::MAX_PAGES) {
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
                $state['next_at'] = now()->addHours($profile->intervalHours)->timestamp;
            }
            $failure = 'archive_commit_failed';
            $this->states->finish($connection, $key, $attempt['id'], $state, $rowCount,
                function (McpConnection $current) use ($shop, $profile, $authorization, $arguments, $result): int {
                    if ((string) $current->store()->value('shopify_store') !== $shop
                        || ($current->credentials['authorization_id'] ?? null) !== $authorization
                        || ! $this->states->allows($current, $shop, $profile->target, $profile->tool)
                        || $current->user === null || ! $current->user->can('run-audits')
                        || ! $current->user->stores()->whereKey($current->store_id)->exists()) {
                        throw new RuntimeException('The connection changed during the refresh.');
                    }

                    return $current->provider === 'shopify_catalog'
                        ? $this->catalog->handle($current, $profile->tool, $arguments, $result)
                        : $this->klaviyo->handle($current, $profile->tool, $arguments, $result);
                });
        } catch (Throwable $exception) {
            $state = $attempt['state'];
            $state['status'] = 'failed';
            $state['last_failure_category'] = $failure;
            $state['failures'] = ($state['failures'] ?? 0) + 1;
            if ($state['failures'] >= self::FAILURES_BEFORE_RESTART) {
                unset($state['cursor'], $state['pages'], $state['rows'], $state['archived_rows'], $state['failures']);
            }
            $state['next_at'] = now()->addHours(2)->timestamp;
            Log::warning('MCP archive refresh failed.', ['connection_id' => $profile->connectionId, 'tool' => $name, 'exception_type' => $exception::class]);
            try {
                $this->states->finish($connection, $key, $attempt['id'], $state, null, failure: $failure);
            } catch (Throwable $checkpointError) {
                Log::warning('MCP archive checkpoint could not be finalized.', ['connection_id' => $profile->connectionId, 'exception_type' => $checkpointError::class]);
            }
        }

        return $state['status'];
    }

    private function shop(McpConnection $connection): string
    {
        return (string) $connection->store?->shopify_store;
    }

    private function key(McpConnection $connection, McpArchiveRefreshProfile $profile): string
    {
        return $this->states->key($connection, $this->shop($connection), $profile->tool, $profile->arguments);
    }
}
