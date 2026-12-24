<?php

namespace Tests\Feature;

use App\Integrations\Mcp\ArchiveCatalogSearch;
use App\Integrations\Mcp\ArchiveKlaviyoResult;
use App\Integrations\Mcp\ArchiveRefreshState;
use App\Integrations\Mcp\RemoteMcpClient;
use App\Models\McpAccessToken;
use App\Models\McpCatalogObservation;
use App\Models\McpConnection;
use App\Models\McpKlaviyoObservation;
use App\Models\OrderObservation;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Client\Exceptions\OAuthException;
use Laravel\Mcp\Client\OAuth\OAuthClient;
use Laravel\Mcp\Client\OAuth\TokenSet;
use Laravel\Mcp\Client\Primitives\Tool;
use Laravel\Mcp\Client\Schema\ToolResult;
use Laravel\Mcp\WebClient;
use Mockery;
use Tests\TestCase;

class McpClientTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_archive_status_reports_freshness_only_for_accessible_current_observations(): void
    {
        Http::preventStrayRequests();
        [$operator, $store] = $this->userWithStore(true, ['shopify_store' => 'example']);
        $catalog = McpConnection::factory()->for($store)->for($operator)->create(['provider' => 'shopify_catalog']);
        $klaviyo = McpConnection::factory()->for($store)->for($operator)->create(['provider' => 'klaviyo', 'credentials' => ['authorization_id' => 'current']]);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_freshness')]);
        config(['services.shopify.catalog_archive_stores' => 'example']);
        foreach (['2026-12-01 10:00:00', '2026-12-05 10:00:00'] as $date) {
            McpCatalogObservation::factory()->create(['mcp_connection_id' => $catalog->id, 'shop' => 'example', 'observed_at' => $date]);
        }
        McpCatalogObservation::factory()->create(['mcp_connection_id' => $catalog->id, 'shop' => 'other', 'observed_at' => '2025-01-01 00:00:00']);
        McpCatalogObservation::factory()->create(['shop' => 'example', 'observed_at' => '2027-01-01 00:00:00']);
        foreach ([['current', '2026-12-03 12:00:00'], ['old', '2025-01-01 00:00:00']] as [$authorization, $date]) {
            McpKlaviyoObservation::create([
                'mcp_connection_id' => $klaviyo->id, 'authorization_id' => $authorization, 'tool' => 'get_flow_report',
                'scope_hash' => hash('sha256', $authorization), 'version_hash' => hash('sha256', $date), 'summary' => [],
                'first_observed_at' => $date, 'observed_at' => $date,
            ]);
        }

        $response = $this->withToken('ops_freshness')->postJson('/mcp/ops', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'archive-refresh-status-tool', 'arguments' => []],
        ])->assertOk()->assertJsonPath('result.isError', false);

        $status = json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(2, $status['coverage']['catalog_observations']);
        $this->assertSame(1, $status['coverage']['klaviyo_observations']);
        $this->assertSame([
            'catalog' => ['oldest_observed_at' => '2026-12-01T10:00:00+00:00', 'newest_observed_at' => '2026-12-05T10:00:00+00:00'],
            'klaviyo' => ['oldest_observed_at' => '2026-12-03T12:00:00+00:00', 'newest_observed_at' => '2026-12-03T12:00:00+00:00'],
        ], $status['observation_freshness']);
    }

    public function test_archive_status_does_not_expose_disabled_catalog_or_empty_klaviyo_freshness(): void
    {
        [$operator, $store] = $this->userWithStore(true, ['shopify_store' => 'example']);
        $catalog = McpConnection::factory()->for($store)->for($operator)->create(['provider' => 'shopify_catalog']);
        McpCatalogObservation::factory()->create(['mcp_connection_id' => $catalog->id, 'shop' => 'example']);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_empty_freshness')]);
        config(['services.shopify.catalog_archive_stores' => '']);

        $response = $this->withToken('ops_empty_freshness')->postJson('/mcp/ops', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'archive-refresh-status-tool', 'arguments' => []],
        ])->assertOk()->assertJsonPath('result.isError', false);

        $status = json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([
            'catalog' => ['oldest_observed_at' => null, 'newest_observed_at' => null],
            'klaviyo' => ['oldest_observed_at' => null, 'newest_observed_at' => null],
        ], $status['observation_freshness']);
        $this->assertSame(0, $status['coverage']['catalog_observations']);
    }

    public function test_catalog_tools_require_an_exact_one_time_preview_before_execution(): void
    {
        [$operator, $store] = $this->userWithStore(true, ['shopify_store' => 'example']);
        $connection = McpConnection::factory()->for($store)->for($operator)->create(['provider' => 'shopify_catalog']);
        $this->fakeCatalog([['id' => 'gid://shopify/Product/101', 'title' => 'Archiving disabled']]);
        $this->actingAs($operator)->get(route('mcp-client.show', $connection))->assertOk()->assertSeeText('Search catalog')->assertDontSeeText('Update cart');
        $response = $this->post(route('mcp-client.preview', $connection), ['tool' => 'search_catalog', 'arguments' => '{"query":"shirt"}']);
        $response->assertOk()->assertSeeText('Confirm tool execution');
        $preview = $response->viewData('preview');
        Http::assertNotSent(fn (Request $request): bool => $request['method'] === 'tools/call');
        $this->post(route('mcp-client.call', $connection), ['preview_id' => $preview['id'], 'confirm' => 1])->assertOk()->assertSeeText('Catalog result');
        $this->post(route('mcp-client.call', $connection), ['preview_id' => $preview['id'], 'confirm' => 1])->assertForbidden();
        $calls = Http::recorded(fn (Request $request): bool => $request['method'] === 'tools/call');
        $this->assertCount(1, $calls);
        $this->assertDatabaseCount('mcp_catalog_observations', 0);
        $this->assertSame(['query' => 'shirt', 'meta' => ['ucp-agent' => ['profile' => 'https://ops.example.org/mcp/agent-profile.json']]], $calls->first()[0]['params']['arguments']);
        $this->post(route('mcp-client.preview', $connection), ['tool' => 'update_cart', 'arguments' => '{}'])->assertSessionHasErrors('tool');
    }

    public function test_catalog_results_are_reusable_locally_with_versions_and_store_isolation(): void
    {
        [$operator, $store] = $this->userWithStore(true, ['shopify_store' => 'example']);
        [$otherOperator, $otherStore] = $this->userWithStore(true, ['shopify_store' => 'other']);
        $connection = McpConnection::factory()->for($store)->for($operator)->create(['provider' => 'shopify_catalog']);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_archive')]);
        McpAccessToken::factory()->for($otherStore)->for($otherOperator)->create(['token_hash' => hash('sha256', 'ops_other')]);
        config(['services.shopify.catalog_archive_stores' => 'example,other']);
        $this->actingAs($operator);
        $fetch = function (array $products) use ($connection): void {
            Http::swap(new Factory);
            $this->fakeCatalog($products);
            $preview = $this->post(route('mcp-client.preview', $connection), [
                'tool' => 'search_catalog', 'arguments' => '{"catalog":{"query":"shirts","context":{"currency":"USD"}}}',
            ])->assertOk()->viewData('preview');
            $this->post(route('mcp-client.call', $connection), ['preview_id' => $preview['id'], 'confirm' => 1])->assertOk();
        };
        $product = [
            'id' => 'gid://shopify/Product/101', 'title' => 'Blue oxford', 'description' => ['html' => 'excluded body'],
            'variants' => [['id' => 'gid://shopify/ProductVariant/201', 'sku' => 'OXFORD-1', 'price' => ['amount' => 7500, 'currency' => 'USD']]],
        ];
        $fetch([$product]);
        $this->travel(1)->minute();
        $fetch([$product]);
        $stable = McpCatalogObservation::query()->sole();
        $this->assertTrue($stable->observed_at->gt($stable->first_observed_at));
        $this->assertArrayNotHasKey('description', $stable->summary);
        $this->assertStringNotContainsString('Blue oxford', $stable->getRawOriginal('summary'));

        $this->travel(1)->minute();
        $product['variants'][0]['price']['amount'] = 8000;
        $fetch([$product]);
        $fetch([]);
        $this->assertDatabaseCount('mcp_catalog_observations', 2);

        $httpCount = Http::recorded()->count();
        $message = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => 'local-catalog-tool', 'arguments' => ['product_id' => $product['id']],
        ]];
        $read = $this->withToken('ops_archive')->postJson('/mcp/ops', $message)->assertOk()->assertJsonPath('result.isError', false);
        $payload = json_decode($read->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([8000, 7500], array_map(fn (array $row) => $row['summary']['variants'][0]['amount_minor'], $payload['observations']));
        $this->assertSame('partial_search_observation', $payload['coverage']);
        $this->assertSame(7500, $payload['comparison']['changed_variants'][0]['before']['amount_minor']);
        $this->assertSame(8000, $payload['comparison']['changed_variants'][0]['after']['amount_minor']);
        OrderObservation::factory()->for($store)->create(['summary' => ['line_items' => [['variant_id' => 201]]]]);
        $byProduct = $message;
        foreach ([['sku' => 'OXFORD-1'], ['variant_id' => 'gid://shopify/ProductVariant/201'], ['order_number' => '#1001']] as $arguments) {
            $message['params']['arguments'] = $arguments;
            $this->withToken('ops_archive')->postJson('/mcp/ops', $message)->assertOk()->assertSee('Blue oxford');
        }
        $message = $byProduct;
        $this->withToken('ops_other')->postJson('/mcp/ops', $message)->assertOk()->assertDontSee('Blue oxford');
        $this->assertCount($httpCount, Http::recorded());

        $connection->delete();
        $this->assertDatabaseCount('mcp_catalog_observations', 0);
    }

    public function test_catalog_lookup_and_product_details_are_archived_without_guessing_an_ambiguous_sku(): void
    {
        [$operator, $store] = $this->userWithStore(true, ['shopify_store' => 'example']);
        $connection = McpConnection::factory()->for($store)->for($operator)->create(['provider' => 'shopify_catalog']);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_product')]);
        config(['services.shopify.catalog_archive_stores' => 'example']);
        $archive = app(ArchiveCatalogSearch::class);
        $product = fn (int $id): array => [
            'id' => "gid://shopify/Product/{$id}", 'title' => "Product {$id}",
            'variants' => [['id' => "gid://shopify/ProductVariant/{$id}", 'sku' => 'SHARED']],
        ];
        $archive->handle($connection, 'lookup_catalog', [], new ToolResult([], false, ['products' => [$product(101)]]));
        $archive->handle($connection, 'get_product', [], new ToolResult([], false, ['product' => $product(102)]));
        $this->assertDatabaseCount('mcp_catalog_observations', 2);
        $response = $this->withToken('ops_product')->postJson('/mcp/ops', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'local-catalog-tool', 'arguments' => ['sku' => 'SHARED']],
        ])->assertOk()->assertJsonPath('result.isError', false);
        $result = json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($result['ambiguous_match']);
        $this->assertSame([], $result['observations']);
    }

    public function test_catalog_archive_records_reversion_and_ignores_a_repeated_observation(): void
    {
        [$operator, $store] = $this->userWithStore(true, ['shopify_store' => 'example']);
        $connection = McpConnection::factory()->for($store)->for($operator)->create(['provider' => 'shopify_catalog']);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_transitions')]);
        config(['services.shopify.catalog_archive_stores' => 'example']);
        $archive = app(ArchiveCatalogSearch::class);
        foreach ([1000, 1200, 1000, 1000] as $price) {
            $archive->handle($connection, 'search_catalog', [], new ToolResult([], false, ['products' => [[
                'id' => 'gid://shopify/Product/101',
                'variants' => [['id' => 'gid://shopify/ProductVariant/201', 'price' => ['currency' => 'USD', 'amount' => $price]]],
            ]]]));
        }

        $this->assertDatabaseCount('mcp_catalog_observations', 2);
        $this->assertDatabaseCount('mcp_catalog_transitions', 2);
        $response = $this->withToken('ops_transitions')->postJson('/mcp/ops', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'local-changes-tool', 'arguments' => []],
        ])->assertOk()->assertJsonPath('result.isError', false);
        $data = json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
        $deltas = array_map(fn (array $change): array => $change['variants'][0]['fields']['price'], $data['catalog_transitions']['changes']);
        $this->assertSame([1200, 1000], array_column($deltas, 'before_minor'));
        $this->assertSame([1000, 1200], array_column($deltas, 'after_minor'));
    }

    public function test_klaviyo_aggregates_are_versioned_and_previous_authorizations_are_inaccessible(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $connection = McpConnection::factory()->for($store)->for($operator)->create([
            'provider' => 'klaviyo', 'account' => 'brand', 'credentials' => ['authorization_id' => 'authorization-1'],
        ]);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_reporting')]);
        $archive = app(ArchiveKlaviyoResult::class);
        $arguments = ['timeframe' => ['start' => '2026-10-01', 'end' => '2026-10-31'], 'currency' => 'USD'];
        $report = ['results' => [[
            'groupings' => ['campaign_id' => 'campaign-one', 'email' => 'private@example.test'],
            'statistics' => ['delivered' => 20, 'private_metric' => 55],
        ]]];
        $archive->handle($connection, 'get_campaign_report', $arguments, new ToolResult([], false, $report));
        $archive->handle($connection, 'get_campaign_report', $arguments, new ToolResult([], false, $report));
        $this->assertDatabaseCount('mcp_klaviyo_observations', 1);
        $report['results'][0]['statistics']['delivered'] = 22;
        $archive->handle($connection, 'get_campaign_report', $arguments, new ToolResult([], false, $report));
        $archive->handle($connection, 'get_campaign_report', [...$arguments, 'currency' => 'EUR'], new ToolResult([], false, $report));
        $this->assertDatabaseCount('mcp_klaviyo_observations', 3);
        $this->assertSame(2, McpKlaviyoObservation::query()->distinct()->count('scope_hash'));
        $message = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => 'local-klaviyo-tool', 'arguments' => ['tool' => 'get_campaign_report'],
        ]];
        $this->withToken('ops_reporting')->postJson('/mcp/ops', $message)->assertOk()
            ->assertSee('campaign-one')->assertSee('delivered')->assertDontSee('private@example.test')->assertDontSee('private_metric');

        $connection->update(['credentials' => ['authorization_id' => 'authorization-2']]);
        $this->postJson('/mcp/ops', $message)->assertOk()->assertDontSee('campaign-one');
    }

    public function test_refresh_archive_rolls_back_page_and_checkpoint_together_and_reclaims_expired_attempts(): void
    {
        [$operator, $store] = $this->userWithStore(true, ['shopify_store' => 'example']);
        $connection = McpConnection::factory()->for($store)->for($operator)->create(['provider' => 'shopify_catalog']);
        $states = app(ArchiveRefreshState::class);
        $key = $states->key($connection, 'example', 'search_catalog', []);
        Cache::store('database')->put($key, ['cursor' => 'legacy-cursor', 'pages' => 1], 60);
        $attempt = $states->claim($connection, $key);
        $this->assertSame('legacy-cursor', $attempt['state']['cursor']);
        $this->assertNull($states->claim($connection, $key));
        try {
            $states->finish($connection, $key, $attempt['id'], ['status' => 'complete'], 1, function () use ($connection): int {
                McpCatalogObservation::factory()->create(['mcp_connection_id' => $connection->id]);
                throw new \RuntimeException('simulated interruption during commit');
            });
            $this->fail('The archive transaction should fail.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('simulated interruption during commit', $exception->getMessage());
        }
        $this->assertDatabaseCount('mcp_catalog_observations', 0);
        $this->assertSame('running', $states->get($key)['status']);
        $this->assertSame('legacy-cursor', $states->get($key)['cursor']);
        Cache::store('database')->forget($key);

        $this->travel(11)->minutes();
        $this->assertSame('stale', $states->get($key)['status']);
        $retry = $states->claim($connection, $key);
        $this->assertSame('legacy-cursor', $retry['state']['cursor']);
        $this->assertSame(['running', 'stale'], array_column($states->recentAttempts($key), 'status'));
        $this->expectExceptionMessage('MCP archive run no longer holds the checkpoint lease.');
        $states->finish($connection, $key, $attempt['id'], ['status' => 'complete'], 1);
    }

    public function test_retention_preview_counts_a_cascading_catalog_transition_once(): void
    {
        $this->travelTo('2026-11-20 12:00:00 UTC');
        config(['mcp-archive.retention_days' => 30, 'mcp-archive.catalog_transition_retention_days' => 30]);
        $connection = McpConnection::factory()->create(['provider' => 'shopify_catalog']);
        [$before, $after] = McpCatalogObservation::factory()->count(2)->create([
            'mcp_connection_id' => $connection->id, 'scope_hash' => hash('sha256', 'catalog-scope'),
            'first_observed_at' => now()->subDays(31), 'observed_at' => now()->subDays(31),
        ]);
        DB::table('mcp_catalog_transitions')->insert([
            'mcp_connection_id' => $connection->id, 'shop' => 'example', 'product_id' => $before->product_id,
            'scope_hash' => $before->scope_hash, 'before_id' => $before->id, 'after_id' => $after->id,
            'observed_at' => now()->subDays(29),
        ]);

        $this->artisan('mcp:refresh-archive --preview-retention')
            ->expectsOutput('mcp_catalog_transitions: 1 additionally eligible through catalog observation deletion')
            ->expectsOutput('mcp_catalog_transitions: 0 directly eligible')->assertSuccessful();
        $this->assertDatabaseCount('mcp_catalog_transitions', 1);
        $this->artisan('mcp:refresh-archive --prune')->assertSuccessful();
        $this->assertDatabaseCount('mcp_catalog_transitions', 0);
    }

    public function test_scheduled_catalog_refresh_resumes_one_page_at_a_time_after_a_failure(): void
    {
        [$operator, $store] = $this->userWithStore(true, ['shopify_store' => 'example']);
        $connection = McpConnection::factory()->for($store)->for($operator)->create(['provider' => 'shopify_catalog']);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_refresh')]);
        [$otherOperator, $otherStore] = $this->userWithStore(true, ['shopify_store' => 'another']);
        McpAccessToken::factory()->for($otherStore)->for($otherOperator)->create(['token_hash' => hash('sha256', 'ops_other_refresh')]);
        $status = function (string $token): array {
            $response = $this->withToken($token)->postJson('/mcp/ops', [
                'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
                'params' => ['name' => 'archive-refresh-status-tool', 'arguments' => []],
            ])->assertOk()->assertJsonPath('result.isError', false)->assertDontSee('page-two');

            return json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
        };
        config([
            'services.shopify.catalog_archive_stores' => 'example',
            'mcp-archive.refresh_profiles' => [[
                'connection_id' => $connection->id, 'target' => 'example', 'tool' => 'search_catalog',
                'arguments' => ['catalog' => ['query' => 'shirt']], 'interval_hours' => 24,
            ]],
        ]);
        $this->fakeCatalog([['id' => 'gid://shopify/Product/101']], ['has_next_page' => true, 'cursor' => 'page-two']);
        $this->artisan('mcp:refresh-archive')->expectsOutput("{$connection->id} search_catalog: partial")->assertSuccessful();
        $this->assertDatabaseCount('mcp_catalog_observations', 1);
        $this->assertSame('partial', $status('ops_refresh')['profiles'][0]['status']);
        $this->assertTrue($status('ops_refresh')['profiles'][0]['has_pending_page']);
        $this->assertSame([], $status('ops_other_refresh')['profiles']);
        $this->assertSame(0, $status('ops_other_refresh')['coverage']['catalog_observations']);
        $this->assertSame([
            'catalog_observations' => 1, 'klaviyo_observations' => 0, 'configured_profiles' => 1,
            'profiles_without_success' => 1, 'profiles_with_pending_pages' => 1,
        ], $status('ops_refresh')['coverage']);

        $this->travel(1)->hour();
        Http::swap(new Factory);
        $this->fakeCatalog([], null, true);
        $this->artisan('mcp:refresh-archive')->expectsOutput("{$connection->id} search_catalog: failed")->assertFailed();
        $this->assertDatabaseCount('mcp_catalog_observations', 1);

        $this->travel(2)->hours();
        Http::swap(new Factory);
        $this->fakeCatalog([['id' => 'gid://shopify/Product/999']], ['has_next_page' => 'true', 'cursor' => 'page-three']);
        $this->artisan('mcp:refresh-archive')->expectsOutput("{$connection->id} search_catalog: failed")->assertFailed();
        $this->assertDatabaseCount('mcp_catalog_observations', 1);
        $this->assertSame('schema_mismatch', $status('ops_refresh')['profiles'][0]['last_failure_category']);
        $this->assertTrue($status('ops_refresh')['profiles'][0]['has_pending_page']);

        $this->travel(2)->hours();
        Http::swap(new Factory);
        $this->fakeCatalog([['id' => 'gid://shopify/Product/102']]);
        $this->artisan('mcp:refresh-archive')->expectsOutput("{$connection->id} search_catalog: complete")->assertSuccessful();
        Http::assertSent(fn (Request $request): bool => $request['method'] === 'tools/call'
            && $request['params']['arguments']['catalog']['pagination']['cursor'] === 'page-two');
        $this->assertDatabaseCount('mcp_catalog_observations', 2);
        $profile = $status('ops_refresh')['profiles'][0];
        $this->assertSame('complete', $profile['status']);
        $this->assertSame(2, $profile['last_completed_pages']);
        $this->assertSame(2, $profile['last_completed_rows']);
        $this->assertSame(2, $profile['last_completed_archived_rows']);
        $this->assertSame(['complete', 'failed', 'failed', 'partial'], array_column($profile['recent_attempts'], 'status'));
        $this->assertFalse($profile['has_pending_page']);

        Http::swap(new Factory);
        $this->fakeCatalog([['id' => 'gid://shopify/Product/103']], ['has_next_page' => true]);
        $this->artisan('mcp:refresh-archive --backfill=0')->expectsOutput("{$connection->id} search_catalog: failed")->assertFailed();
        $this->assertDatabaseCount('mcp_catalog_observations', 2);
        $afterFailure = $status('ops_refresh')['profiles'][0];
        $this->assertSame('invalid_cursor', $afterFailure['last_failure_category']);
        $this->assertSame($profile['last_success_at'], $afterFailure['last_success_at']);

        config(['mcp-archive.attempt_retention_days' => 180]);
        $this->travel(181)->days();
        $this->artisan('mcp:refresh-archive --prune')->assertSuccessful();
        $this->assertDatabaseCount('mcp_archive_refresh_attempts', 0);
        $this->assertDatabaseCount('mcp_archive_checkpoints', 1);
        $this->assertDatabaseCount('mcp_catalog_observations', 2);
        $states = app(ArchiveRefreshState::class);
        $key = $states->key($connection, 'example', 'search_catalog', ['catalog' => ['query' => 'shirt']]);
        $this->assertSame($profile['last_success_at'], $states->summary($states->get($key))['last_success_at']);

        $this->travel(185)->days();
        $this->artisan('mcp:refresh-archive --prune')->assertSuccessful();
        $this->assertDatabaseCount('mcp_catalog_observations', 0);
    }

    public function test_connections_are_personal_and_store_scoped_and_external_writes_require_admin(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $other = McpConnection::factory()->create();
        $this->actingAs($operator)->get(route('mcp-client.show', $other))->assertNotFound();
        $this->delete(route('mcp-client.destroy', $other))->assertNotFound();
        $this->post(route('mcp-client.store'), ['provider' => 'klaviyo', 'allow_writes' => 1])->assertForbidden();
        $this->post(route('mcp-client.store'), ['provider' => 'http://127.0.0.1', 'allow_writes' => 0])->assertSessionHasErrors('provider');
        $this->post(route('mcp-client.store'), ['provider' => 'klaviyo', 'allow_writes' => 0, 'account' => 'our-store'])->assertSessionHasNoErrors();
        $connection = $store->mcpConnections()->firstOrFail();
        $this->assertSame($operator->id, $connection->user_id);
        $this->assertStringContainsString('read-only=true', $connection->endpoint());
        $this->assertStringContainsString('company=our-store', $connection->endpoint());
        $this->assertStringStartsWith('https://mcp.klaviyo.com/mcp?', $connection->endpoint());
        [$viewer] = $this->userWithStore();
        $this->actingAs($viewer)->get(route('mcp-settings.index'))->assertForbidden();
    }

    public function test_disconnecting_removes_the_connection_and_its_archived_results_but_not_other_connections(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $connection = McpConnection::factory()->for($store)->for($operator)->create(['provider' => 'shopify_catalog']);
        McpCatalogObservation::factory()->create(['mcp_connection_id' => $connection->id]);
        $kept = McpCatalogObservation::factory()->create();

        $this->actingAs($operator)->delete(route('mcp-client.destroy', $connection))->assertRedirect(route('mcp-settings.index'));

        $this->assertModelMissing($connection);
        $this->assertSame([$kept->id], McpCatalogObservation::query()->pluck('id')->all());
        $this->assertDatabaseHas('activity_log', ['description' => 'disconnect_mcp_connection', 'subject_id' => $connection->id]);
    }

    public function test_klaviyo_oauth_saves_encrypted_credentials_and_binds_the_callback_to_the_user_and_store(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $connection = McpConnection::factory()->for($store)->for($operator)->create();
        $oauth = Mockery::mock(OAuthClient::class);
        $oauth->shouldReceive('exchangeCallback')->once()->andReturn(new TokenSet('private-access-token', 'private-refresh-token', now()->addHour()->timestamp));
        $web = Mockery::mock(WebClient::class);
        $web->shouldReceive('oAuthClient')->once()->andReturn($oauth);
        $service = Mockery::mock(RemoteMcpClient::class)->makePartial();
        $service->shouldReceive('authorizationClient')->once()->andReturn($web);
        $this->app->instance(RemoteMcpClient::class, $service);
        $this->actingAs($operator)->withSession(['mcp_oauth_binding' => ['connection' => $connection->id, 'user' => $operator->id, 'store' => $store->id, 'endpoint' => $connection->endpoint(), 'until' => now()->addMinutes(10)->timestamp]])
            ->get(route('mcp-client.callback', $connection))->assertRedirect(route('mcp-client.show', $connection));
        $this->assertSame('private-access-token', $connection->fresh()->credentials['access_token']);
        $this->assertStringNotContainsString('private-access-token', $connection->fresh()->getRawOriginal('credentials'));
        $this->assertArrayNotHasKey('credentials', $connection->fresh()->toArray());
        $this->get(route('mcp-client.callback', $connection))->assertForbidden();
        $this->get(route('mcp-settings.index'))->assertDontSee('private-access-token');
    }

    public function test_changed_connection_invalidates_tool_preview_and_bad_json_is_refused(): void
    {
        [$operator, $store] = $this->userWithStore(true, ['shopify_store' => 'example']);
        $connection = McpConnection::factory()->for($store)->for($operator)->create(['provider' => 'shopify_catalog']);
        $this->fakeCatalog();
        $this->actingAs($operator)->post(route('mcp-client.preview', $connection), ['tool' => 'search_catalog', 'arguments' => '[]'])->assertSessionHasErrors('arguments');
        $response = $this->post(route('mcp-client.preview', $connection), ['tool' => 'search_catalog', 'arguments' => '{}']);
        $preview = $response->viewData('preview');
        $connection->update(['credentials' => ['changed' => true]]);
        $this->post(route('mcp-client.call', $connection), ['preview_id' => $preview['id'], 'confirm' => 1])->assertSessionHasErrors('mcp');
        Http::assertNotSent(fn (Request $request): bool => $request['method'] === 'tools/call');
    }

    public function test_expired_oauth_tokens_are_refreshed_and_the_new_token_is_used(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $connection = McpConnection::factory()->for($store)->for($operator)->create(['credentials' => [
            'access_token' => 'old-access', 'refresh_token' => 'old-refresh', 'expires_at' => now()->subMinute()->timestamp,
        ]]);
        $oauth = Mockery::mock(OAuthClient::class);
        $oauth->shouldReceive('refreshCredentials')->once()->with('old-refresh', null, null, null)
            ->andReturn(new TokenSet('renewed-access', 'renewed-refresh', now()->addHour()->timestamp));
        $web = Mockery::mock(WebClient::class);
        $web->shouldReceive('oAuthClient')->once()->andReturn($oauth);
        $service = Mockery::mock(RemoteMcpClient::class)->makePartial();
        $service->shouldReceive('authorizationClient')->once()->andReturn($web);
        $client = $service->client($connection);

        $this->assertSame('renewed-access', $connection->fresh()->credentials['access_token']);
        $this->assertSame('renewed-refresh', $connection->fresh()->credentials['refresh_token']);
        $this->assertSame('renewed-access', $client->__serialize()['transport']['token']);
    }

    public function test_remote_failures_are_reported_without_exposing_credentials(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $connection = McpConnection::factory()->for($store)->for($operator)->create(['credentials' => ['access_token' => 'super-private']]);
        Http::fake(['https://mcp.klaviyo.com/*' => Http::response('', 503)]);
        $this->actingAs($operator)->get(route('mcp-client.show', $connection))->assertOk()->assertSeeText('Tools could not be loaded.')->assertDontSee('super-private');
    }

    public function test_catalog_profile_is_public_and_invalid_profile_urls_and_metadata_are_refused(): void
    {
        $this->get(route('mcp.agent-profile'))->assertOk()->assertJsonPath('ucp.version', '2026-08-25')
            ->assertJsonFragment(['dev.ucp.shopping.catalog.search' => [['version' => '2026-08-25']]]);
        [$operator, $store] = $this->userWithStore(true);
        $connection = McpConnection::factory()->for($store)->for($operator)->create(['provider' => 'shopify_catalog']);
        config(['app.url' => 'http://localhost']);
        $this->actingAs($operator)->post(route('mcp-client.preview', $connection), ['tool' => 'search_catalog', 'arguments' => '{}'])->assertSessionHasErrors('mcp');
        config(['app.url' => 'https://ops.example.org']);
        $this->post(route('mcp-client.preview', $connection), ['tool' => 'search_catalog', 'arguments' => '{"meta":"invalid"}'])->assertSessionHasErrors('arguments');
        Http::assertNothingSent();
    }

    public function test_read_only_connections_refuse_write_tools_even_if_the_provider_lists_them(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $connection = McpConnection::factory()->for($store)->for($operator)->create(['allow_writes' => false]);
        $tools = collect([
            'read_campaigns' => Tool::from(null, ['name' => 'read_campaigns', 'annotations' => ['readOnlyHint' => true]]),
            'send_campaign' => Tool::from(null, ['name' => 'send_campaign', 'annotations' => ['readOnlyHint' => false]]),
        ]);
        $web = Mockery::mock(WebClient::class);
        $web->shouldReceive('tools')->twice()->with(200)->andReturn($tools);
        $web->shouldNotReceive('callTool');
        $this->mock(RemoteMcpClient::class, function ($mock) use ($web): void {
            $mock->shouldReceive('client')->twice()->andReturn($web);
            $mock->shouldReceive('arguments')->once()->andReturn([]);
        });

        $this->actingAs($operator)->get(route('mcp-client.show', $connection))->assertSeeText('read_campaigns')->assertDontSeeText('send_campaign');
        $this->post(route('mcp-client.preview', $connection), ['tool' => 'send_campaign', 'arguments' => '{}'])->assertSessionHasErrors('tool');
    }

    public function test_reconnecting_does_not_inherit_the_previous_accounts_refresh_token(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $connection = McpConnection::factory()->for($store)->for($operator)->create(['credentials' => [
            'access_token' => 'old-access', 'refresh_token' => 'old-account-refresh', 'client_id' => 'old-client', 'scope' => 'old-scope',
        ]]);

        app(RemoteMcpClient::class)->saveToken($connection, new TokenSet('new-account-access'));

        $credentials = $connection->fresh()->credentials;
        $this->assertSame('new-account-access', $credentials['access_token']);
        $this->assertNull($credentials['refresh_token']);
        $this->assertNull($credentials['client_id']);
        $this->assertNull($credentials['scope']);
    }

    public function test_refreshing_can_preserve_a_refresh_token_that_was_not_rotated(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $connection = McpConnection::factory()->for($store)->for($operator)->create(['credentials' => [
            'access_token' => 'expired', 'refresh_token' => 'still-valid-refresh', 'client_id' => 'registered-client',
        ]]);

        app(RemoteMcpClient::class)->saveToken($connection, new TokenSet('renewed-access'), refreshing: true);

        $this->assertSame('still-valid-refresh', $connection->fresh()->credentials['refresh_token']);
        $this->assertSame('registered-client', $connection->fresh()->credentials['client_id']);
    }

    public function test_clients_use_current_connection_settings_after_loading_credentials(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $connection = McpConnection::factory()->for($store)->for($operator)->create(['account' => 'old-account']);
        $connection->fresh()->update(['account' => 'new-account', 'credentials' => ['access_token' => 'new-access']]);

        $client = app(RemoteMcpClient::class)->client($connection);

        $transport = $client->__serialize()['transport'];
        $this->assertStringContainsString('company=new-account', $transport['url']);
        $this->assertSame('new-access', $transport['token']);
    }

    public function test_a_delayed_refresh_cannot_replace_a_newer_authorization(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $connection = McpConnection::factory()->for($store)->for($operator)->create(['credentials' => ['access_token' => 'old-access', 'refresh_token' => 'old-refresh']]);
        $connection->fresh()->update(['credentials' => ['access_token' => 'new-login', 'refresh_token' => 'new-refresh']]);
        $this->expectException(OAuthException::class);

        try {
            app(RemoteMcpClient::class)->saveToken($connection, new TokenSet('delayed-access'), refreshing: true);
        } finally {
            $this->assertSame('new-login', $connection->fresh()->credentials['access_token']);
        }
    }

    public function test_oauth_tokens_are_not_saved_after_the_connection_settings_change(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $connection = McpConnection::factory()->for($store)->for($operator)->create(['account' => 'old-account']);
        $connection->fresh()->update(['account' => 'different-account']);
        $this->expectException(OAuthException::class);

        try {
            app(RemoteMcpClient::class)->saveToken($connection, new TokenSet('old-account-token'));
        } finally {
            $this->assertNull($connection->fresh()->credentials);
        }
    }

    private function fakeCatalog(?array $products = null, ?array $pagination = null, bool $isError = false): void
    {
        config(['app.url' => 'https://ops.example.org']);
        Http::fake(['https://example.myshopify.com/api/ucp/mcp' => function (Request $request) use ($products, $pagination, $isError) {
            $this->assertSame('https://ops.example.org/mcp/agent-profile.json', $request['params']['arguments']['meta']['ucp-agent']['profile']);
            $id = $request['id'] ?? null;
            $result = match ($request['method']) {
                'initialize' => ['protocolVersion' => '2025-11-25', 'capabilities' => ['tools' => new \stdClass], 'serverInfo' => ['name' => 'Catalog', 'version' => '1.0']],
                'tools/list' => ['tools' => [
                    ['name' => 'search_catalog', 'title' => 'Search catalog', 'inputSchema' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string']]]],
                    ['name' => 'update_cart', 'title' => 'Update cart', 'inputSchema' => ['type' => 'object']],
                ]],
                'tools/call' => ['content' => [['type' => 'text', 'text' => 'Catalog result']], 'isError' => $isError, 'structuredContent' => $products === null ? null : ['products' => $products, 'pagination' => $pagination]],
                default => null,
            };
            if ($request['method'] === 'notifications/initialized') {
                return Http::response('', 202);
            }

            return Http::response($result === null ? ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => 'Method not found']] : ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
        }]);
    }
}
