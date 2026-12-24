<?php

namespace Tests\Feature\Application\Operations;

use App\Application\Operations\McpArchiveRefreshProfile;
use App\Application\Operations\RefreshMcpArchiveProfile;
use App\Enums\UserRole;
use App\Models\McpConnection;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RefreshMcpArchiveProfileTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_an_approved_catalog_connection_of_an_auditor_is_authorized(): void
    {
        [$connection, $profile] = $this->catalogConnection();

        $this->assertTrue($connection->is($this->refresher()->authorizedConnection($profile)));
    }

    public function test_a_connection_is_unavailable_when_the_shop_is_not_approved_for_archiving(): void
    {
        [, $profile] = $this->catalogConnection();
        config(['services.shopify.catalog_archive_stores' => 'another-shop']);

        $this->assertNull($this->refresher()->authorizedConnection($profile));
    }

    public function test_a_profile_targeting_another_shop_is_unavailable(): void
    {
        [$connection] = $this->catalogConnection();

        $this->assertNull($this->refresher()->authorizedConnection($this->profile($connection, ['target' => 'another-shop'])));
    }

    public function test_a_tool_outside_the_archive_list_is_unavailable(): void
    {
        [$connection] = $this->catalogConnection();

        $this->assertNull($this->refresher()->authorizedConnection($this->profile($connection, ['tool' => 'update_cart'])));
    }

    public function test_a_connection_whose_owner_can_no_longer_run_audits_is_unavailable(): void
    {
        [$connection, $profile] = $this->catalogConnection();
        $connection->user->forceFill(['role' => UserRole::Viewer])->save();

        $this->assertNull($this->refresher()->authorizedConnection($profile));
    }

    public function test_a_connection_whose_owner_lost_the_store_is_unavailable(): void
    {
        [$connection, $profile] = $this->catalogConnection();
        $connection->user->stores()->detach($connection->store_id);

        $this->assertNull($this->refresher()->authorizedConnection($profile));
    }

    public function test_a_removed_connection_is_unavailable(): void
    {
        [$connection, $profile] = $this->catalogConnection();
        $connection->delete();

        $this->assertNull($this->refresher()->authorizedConnection($profile));
    }

    public function test_a_page_over_the_row_limit_fails_without_archiving_any_row(): void
    {
        [$connection, $profile] = $this->catalogConnection();
        $products = array_map(fn (int $id): array => ['id' => 'gid://shopify/Product/'.$id], range(1, 251));
        $this->fakeCatalog($products);

        $this->assertSame('failed', $this->refresher()->handle($connection, $profile));

        $this->assertDatabaseCount('mcp_catalog_observations', 0);
        $this->assertSame('schema_mismatch', $this->refresher()->status($connection, $profile)['last_failure_category']);
    }

    public function test_a_page_at_the_row_limit_is_archived(): void
    {
        [$connection, $profile] = $this->catalogConnection();
        $this->fakeCatalog(array_map(fn (int $id): array => ['id' => 'gid://shopify/Product/'.$id], range(1, 250)));

        $this->assertSame('complete', $this->refresher()->handle($connection, $profile));

        $this->assertSame(250, $this->refresher()->status($connection, $profile)['last_completed_rows']);
    }

    public function test_a_profile_is_not_refreshed_again_before_its_interval_has_passed(): void
    {
        [$connection, $profile] = $this->catalogConnection(['interval_hours' => 6]);
        $this->fakeCatalog([['id' => 'gid://shopify/Product/1']]);
        $this->assertSame('complete', $this->refresher()->handle($connection, $profile));
        $calls = count(Http::recorded());

        $this->travel(5)->hours();
        $this->assertNull($this->refresher()->handle($connection, $profile));
        $this->assertCount($calls, Http::recorded());

        $this->travel(1)->hour();
        $this->assertSame('complete', $this->refresher()->handle($connection, $profile));
    }

    public function test_a_backfill_runs_even_when_the_profile_is_not_due(): void
    {
        [$connection, $profile] = $this->catalogConnection();
        $this->fakeCatalog([['id' => 'gid://shopify/Product/1']]);
        $this->refresher()->handle($connection, $profile);

        $this->assertSame('complete', $this->refresher()->handle($connection, $profile, backfill: true));
    }

    public function test_a_provider_cursor_that_repeats_the_configured_cursor_fails_as_an_invalid_cursor(): void
    {
        [$connection, $profile] = $this->catalogConnection(['arguments' => ['catalog' => ['query' => 'shirt', 'pagination' => ['cursor' => 'start']]]]);
        $this->fakeCatalog([['id' => 'gid://shopify/Product/1']], ['has_next_page' => true, 'cursor' => 'start']);

        $this->assertSame('failed', $this->refresher()->handle($connection, $profile));

        $this->assertSame('invalid_cursor', $this->refresher()->status($connection, $profile)['last_failure_category']);
        $this->assertDatabaseCount('mcp_catalog_observations', 0);
    }

    public function test_three_consecutive_failures_discard_the_partial_walk_and_restart_from_the_first_page(): void
    {
        [$connection, $profile] = $this->catalogConnection();
        $this->fakeCatalog([['id' => 'gid://shopify/Product/1']], ['has_next_page' => true, 'cursor' => 'page-two']);
        $this->assertSame('partial', $this->refresher()->handle($connection, $profile));

        foreach ([true, true, false] as $stillPending) {
            $this->travel(2)->hours();
            Http::swap(new Factory);
            $this->fakeCatalog(null, null, true);
            $this->assertSame('failed', $this->refresher()->handle($connection, $profile));
            $this->assertSame($stillPending, $this->refresher()->status($connection, $profile)['has_pending_page']);
        }

        $this->travel(2)->hours();
        Http::swap(new Factory);
        $this->fakeCatalog([['id' => 'gid://shopify/Product/2']]);
        $this->assertSame('complete', $this->refresher()->handle($connection, $profile));
        Http::assertSent(fn (Request $request): bool => $request['method'] === 'tools/call'
            && ! isset($request['params']['arguments']['catalog']['pagination']));
    }

    public function test_a_provider_error_is_recorded_and_retried_two_hours_later(): void
    {
        [$connection, $profile] = $this->catalogConnection();
        $this->fakeCatalog(null, null, true);

        $this->assertSame('failed', $this->refresher()->handle($connection, $profile));
        $this->assertSame('provider_error', $this->refresher()->status($connection, $profile)['last_failure_category']);

        $this->travel(119)->minutes();
        $this->assertNull($this->refresher()->handle($connection, $profile));
        $this->travel(1)->minute();
        $this->assertSame('failed', $this->refresher()->handle($connection, $profile));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{McpConnection, McpArchiveRefreshProfile}
     */
    private function catalogConnection(array $overrides = []): array
    {
        [$operator, $store] = $this->userWithStore(true, ['shopify_store' => 'example']);
        $connection = McpConnection::factory()->for($store)->for($operator)->create(['provider' => 'shopify_catalog']);
        config(['services.shopify.catalog_archive_stores' => 'example', 'app.url' => 'https://ops.example.org']);

        return [$connection, $this->profile($connection, $overrides)];
    }

    /** @param array<string, mixed> $overrides */
    private function profile(McpConnection $connection, array $overrides = []): McpArchiveRefreshProfile
    {
        $profile = McpArchiveRefreshProfile::fromConfig([
            'connection_id' => $connection->id, 'target' => 'example', 'tool' => 'search_catalog',
            'arguments' => ['catalog' => ['query' => 'shirt']], 'interval_hours' => 24, ...$overrides,
        ]);
        $this->assertNotNull($profile);

        return $profile;
    }

    private function refresher(): RefreshMcpArchiveProfile
    {
        return app(RefreshMcpArchiveProfile::class);
    }

    /**
     * @param  list<array<string, mixed>>|null  $products
     * @param  array<string, mixed>|null  $pagination
     */
    private function fakeCatalog(?array $products = null, ?array $pagination = null, bool $isError = false): void
    {
        Http::fake(['https://example.myshopify.com/api/ucp/mcp' => function (Request $request) use ($products, $pagination, $isError) {
            if ($request['method'] === 'notifications/initialized') {
                return Http::response('', 202);
            }
            $result = match ($request['method']) {
                'initialize' => ['protocolVersion' => '2025-11-25', 'capabilities' => ['tools' => new \stdClass], 'serverInfo' => ['name' => 'Catalog', 'version' => '1.0']],
                'tools/list' => ['tools' => [['name' => 'search_catalog', 'title' => 'Search catalog', 'inputSchema' => ['type' => 'object']]]],
                'tools/call' => ['content' => [['type' => 'text', 'text' => 'Catalog result']], 'isError' => $isError, 'structuredContent' => $products === null ? null : ['products' => $products, 'pagination' => $pagination]],
                default => null,
            };

            return Http::response($result === null
                ? ['jsonrpc' => '2.0', 'id' => $request['id'] ?? null, 'error' => ['code' => -32601, 'message' => 'Method not found']]
                : ['jsonrpc' => '2.0', 'id' => $request['id'] ?? null, 'result' => $result]);
        }]);
    }
}
