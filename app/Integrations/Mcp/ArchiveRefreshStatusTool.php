<?php

namespace App\Integrations\Mcp;

use App\Models\McpAccessToken;
use App\Models\McpCatalogObservation;
use App\Models\McpKlaviyoObservation;
use App\Models\Store;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ArchiveRefreshStatusTool extends Tool
{
    protected string $description = 'Read your configured archive refresh status, most recent successful finish and checkpoint progress for the token store. No external requests.';

    public function handle(Request $request, ArchiveRefreshState $states, ArchiveCatalogSearch $catalog): Response
    {
        $store = request()->attributes->get('activeStore');
        $token = request()->attributes->get('mcpToken');
        abort_unless($store instanceof Store && $token instanceof McpAccessToken, 401);

        $connections = $store->mcpConnections()->where('user_id', $token->user_id);
        $shop = (string) $store->shopify_store;
        $catalogCount = $catalog->enabled($shop) ? McpCatalogObservation::query()
            ->whereIn('mcp_connection_id', (clone $connections)->where('provider', 'shopify_catalog')->select('id'))
            ->where('shop', $shop)->count() : 0;
        $klaviyo = (clone $connections)->where('provider', 'klaviyo')->first();
        $authorization = $klaviyo?->credentials['authorization_id'] ?? null;
        $klaviyoCount = is_string($authorization) && $authorization !== '' ? McpKlaviyoObservation::query()
            ->where('mcp_connection_id', $klaviyo->id)->where('authorization_id', $authorization)->count() : 0;
        $profiles = $this->profiles($states, $store, $token->user_id);

        return Response::json([
            'profiles' => $profiles,
            'coverage' => [
                'catalog_observations' => $catalogCount,
                'klaviyo_observations' => $klaviyoCount,
                'configured_profiles' => count($profiles),
                'profiles_without_success' => count(array_filter($profiles, fn (array $profile): bool => ! isset($profile['last_success_at']))),
                'profiles_with_pending_pages' => count(array_filter($profiles, fn (array $profile): bool => $profile['has_pending_page'])),
            ],
        ]);
    }

    /** @return list<array<string,mixed>> */
    public function profiles(ArchiveRefreshState $states, Store $store, int $userId, bool $includeAttempts = true): array
    {
        $connections = $store->mcpConnections()->where('user_id', $userId)->get()->keyBy('id');
        $shop = (string) $store->shopify_store;
        $profiles = [];
        foreach ((array) config('mcp-archive.refresh_profiles') as $index => $profile) {
            $id = data_get($profile, 'connection_id');
            $tool = data_get($profile, 'tool');
            $target = data_get($profile, 'target');
            $arguments = data_get($profile, 'arguments', []);
            if (! is_int($id) || ! is_string($tool) || ! is_array($arguments) || ! is_string($target) || $target === '') {
                continue;
            }
            $connection = $connections->get($id);
            if ($connection === null || ! $states->allows($connection, $shop, $target, $tool)) {
                continue;
            }
            $key = $states->key($connection, $shop, $tool, $arguments);
            $state = $states->get($key);
            $summary = [
                'profile_index' => $index, 'provider' => $connection->provider, 'tool' => $tool,
                ...$states->summary($state),
                'next_attempt_at' => is_int($state['next_at'] ?? null) ? now()->setTimestamp($state['next_at'])->toIso8601String() : null,
            ];
            if ($includeAttempts) {
                $summary['recent_attempts'] = $states->recentAttempts($key);
            }
            $profiles[] = $summary;
        }

        return $profiles;
    }
}
