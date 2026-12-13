<?php

namespace App\Integrations\Mcp;

use App\Models\McpConnection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;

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
        return Cache::store('database')->get($key, []);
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
            ...Arr::only($state, ['last_success_at', 'last_attempt_at', 'last_completed_pages']),
            'checkpointed_pages' => $state['pages'] ?? 0,
            'has_pending_page' => isset($state['cursor']),
        ];
    }
}
