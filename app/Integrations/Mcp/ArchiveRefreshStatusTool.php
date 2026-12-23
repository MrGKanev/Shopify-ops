<?php

namespace App\Integrations\Mcp;

use App\Models\Store;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ArchiveRefreshStatusTool extends StoreTool
{
    protected string $description = 'Read your configured archive refresh status, most recent successful finish and checkpoint progress for the token store. No external requests.';

    public function handle(Request $request, ArchiveRefreshState $states, ArchiveCatalogSearch $catalog): Response
    {
        $store = $this->activeStore();
        $token = $this->mcpToken();

        $connections = $store->mcpConnections()->where('user_id', $token->user_id);
        $shop = (string) $store->shopify_store;
        $catalogStats = $catalog->enabled($shop) ? $this->observationStats(DB::table('mcp_catalog_observations')
            ->whereIn('mcp_connection_id', (clone $connections)->where('provider', 'shopify_catalog')->select('id'))
            ->where('shop', $shop)) : $this->emptyObservationStats();
        $klaviyo = (clone $connections)->where('provider', 'klaviyo')->first();
        $authorization = $klaviyo?->credentials['authorization_id'] ?? null;
        $klaviyoStats = is_string($authorization) && $authorization !== '' ? $this->observationStats(DB::table('mcp_klaviyo_observations')
            ->where('mcp_connection_id', $klaviyo->id)->where('authorization_id', $authorization)) : $this->emptyObservationStats();
        $profiles = $this->profiles($states, $store, $token->user_id);

        return Response::json([
            'profiles' => $profiles,
            'coverage' => [
                'catalog_observations' => $catalogStats['count'],
                'klaviyo_observations' => $klaviyoStats['count'],
                'configured_profiles' => count($profiles),
                'profiles_without_success' => count(array_filter($profiles, fn (array $profile): bool => ! isset($profile['last_success_at']))),
                'profiles_with_pending_pages' => count(array_filter($profiles, fn (array $profile): bool => $profile['has_pending_page'])),
            ],
            'observation_freshness' => [
                'catalog' => ['oldest_observed_at' => $catalogStats['oldest'], 'newest_observed_at' => $catalogStats['newest']],
                'klaviyo' => ['oldest_observed_at' => $klaviyoStats['oldest'], 'newest_observed_at' => $klaviyoStats['newest']],
            ],
        ]);
    }

    /** @return array{count: int, oldest: ?string, newest: ?string} */
    private function observationStats(Builder $query): array
    {
        $row = $query->selectRaw('count(*) as total, min(observed_at) as oldest, max(observed_at) as newest')->first();
        if ($row === null) {
            throw new \LogicException('The archive observation aggregate returned no row.');
        }

        return [
            'count' => (int) $row->total,
            'oldest' => $row->oldest === null ? null : CarbonImmutable::parse($row->oldest, 'UTC')->toIso8601String(),
            'newest' => $row->newest === null ? null : CarbonImmutable::parse($row->newest, 'UTC')->toIso8601String(),
        ];
    }

    /** @return array{count: int, oldest: null, newest: null} */
    private function emptyObservationStats(): array
    {
        return ['count' => 0, 'oldest' => null, 'newest' => null];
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
