<?php

namespace Tests\Feature;

use App\Integrations\Shopify\Contracts\ShopifyOrders;
use App\Models\IssueEntry;
use App\Models\McpAccessToken;
use App\Models\McpCatalogObservation;
use App\Models\McpConnection;
use App\Models\OperationalIssue;
use App\Models\OrderObservation;
use App\Models\PackingSession;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class McpServerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_bearer_tokens_scope_tool_reads_and_hide_writes_by_default(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $token = McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_test')]);
        $issue = OperationalIssue::factory()->for($store)->create(['title' => 'My case']);
        OperationalIssue::factory()->create(['title' => 'Other store secret']);
        $this->withToken('ops_test')->postJson('/mcp/ops', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertOk()->assertSee('issue-tools')->assertDontSee('update-issue-tool');
        $response = $this->withToken('ops_test')->postJson('/mcp/ops', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'issue-tools', 'arguments' => []]]);
        $response->assertOk()->assertSee('My case')->assertDontSee('Other store secret');
        $this->assertNotNull($token->fresh()->last_used_at);
        $this->assertSame(0, $issue->entries()->count());
    }

    public function test_operations_briefing_needs_no_arguments_and_scopes_workload_and_archive(): void
    {
        $this->travelTo('2026-10-28 22:30:00 UTC');
        Http::preventStrayRequests();
        [$operator, $store] = $this->userWithStore(true, ['shopify_timezone' => 'Europe/Sofia']);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_briefing')]);
        $oldest = OperationalIssue::factory()->for($store)->create([
            'due_date' => '2026-10-27', 'payload' => ['private' => 'Hidden field'],
        ]);
        OperationalIssue::factory()->for($store)->count(5)->create(['status' => 'in_progress', 'due_date' => '2026-10-28']);
        OperationalIssue::factory()->for($store)->create(['title' => 'Due today', 'due_date' => '2026-10-29']);
        OperationalIssue::factory()->for($store)->create(['title' => 'Resolved case', 'status' => 'resolved', 'due_date' => '2026-10-27']);
        OperationalIssue::factory()->create(['title' => 'Foreign case', 'due_date' => '2026-10-26']);

        $connection = McpConnection::factory()->for($store)->for($operator)->create([
            'account' => 'current', 'credentials' => ['authorization_id' => 'current-auth'],
        ]);
        $otherConnection = McpConnection::factory()->for($store)->create([
            'account' => 'other', 'credentials' => ['authorization_id' => 'other-auth'],
        ]);
        config(['mcp-archive.refresh_profiles' => [
            ['connection_id' => $connection->id, 'target' => 'current', 'tool' => 'get_campaign_report'],
            ['connection_id' => $otherConnection->id, 'target' => 'other', 'tool' => 'get_flow_report'],
        ]]);

        $this->withToken('ops_briefing')->postJson('/mcp/ops', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertOk()->assertSee('operations-briefing-tool');
        $response = $this->postJson('/mcp/ops', [
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
            'params' => ['name' => 'operations-briefing-tool'],
        ])->assertOk()->assertJsonPath('result.isError', false)
            ->assertDontSee('Hidden field')->assertDontSee('Foreign case')->assertDontSee('Resolved case')->assertDontSee('Due today');

        $briefing = json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([
            'start_date' => '2026-10-23', 'end_date' => '2026-10-29', 'timezone' => 'Europe/Sofia',
        ], $briefing['operations']['window']);
        $this->assertSame('local_records_only', $briefing['operations']['source_coverage']);
        $workload = $briefing['case_workload'];
        $this->assertSame(7, $workload['active_count']);
        $this->assertSame(6, $workload['overdue_count']);
        $this->assertCount(5, $workload['overdue_examples']);
        $this->assertSame($oldest->id, $workload['overdue_examples'][0]['id']);
        $this->assertSame(route('operational-issues.show', $oldest, absolute: false), $workload['overdue_examples'][0]['path']);
        $profiles = $briefing['archive_refresh']['profiles'];
        $this->assertSame(['get_campaign_report'], array_column($profiles, 'tool'));
        $this->assertSame('no_recorded_run', $profiles[0]['status']);
        $this->assertArrayNotHasKey('recent_attempts', $profiles[0]);
        Http::assertNothingSent();
    }

    public function test_order_operations_only_returns_matching_evidence_from_the_token_store(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_order')]);
        $issue = OperationalIssue::factory()->for($store)->create(['reference' => '#1001', 'title' => 'Matching audit case']);
        $shipmentIssue = OperationalIssue::factory()->for($store)->create([
            'source_tool' => 'shipstation_sync',
            'payload' => ['order_number' => '1001', 'findings' => ['Tracking mismatch'], 'tracking_number' => 'private-tracking'],
        ]);
        OperationalIssue::factory()->create(['title' => 'Foreign case', 'payload' => ['order_number' => '1001']]);
        OperationalIssue::factory()->for($store)->create(['title' => 'Similar order case', 'payload' => ['order_number' => '10012']]);
        $packing = PackingSession::factory()->for($store)->create(['order_number' => '1001', 'scan_tokens' => ['dedupe-token' => 'TEE']]);
        $other = PackingSession::factory()->create(['order_number' => '#1001']);
        activity('operator-actions')->performedOn($packing)->withProperties(['generation' => 1])->log('restart_packing_session');
        activity('operator-actions')->performedOn($other)->withProperties(['secret' => 'Foreign packing event'])->log('restart_packing_session');

        $this->withToken('ops_order')->postJson('/mcp/ops', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertOk()->assertSee('order-operations-tool');
        $response = $this->postJson('/mcp/ops', [
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
            'params' => ['name' => 'order-operations-tool', 'arguments' => ['order_number' => '#1001']],
        ])->assertOk()->assertJsonPath('result.isError', false);
        $evidence = json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([$shipmentIssue->id, $issue->id], array_column($evidence['issues'], 'id'));
        $this->assertSame(['findings' => ['Tracking mismatch']], $evidence['issues'][0]['evidence']);
        $this->assertArrayNotHasKey('payload', $evidence['issues'][0]);
        $this->assertSame(route('operational-issues.show', $issue, absolute: false), $evidence['issues'][1]['path']);
        $this->assertSame([$packing->order_gid], array_column($evidence['packing_sessions'], 'order_gid'));
        $this->assertSame([$packing->id], array_column($evidence['packing_history'], 'subject_id'));
        $this->assertArrayNotHasKey('scan_tokens', $evidence['packing_sessions'][0]);
    }

    public function test_issue_tool_filters_overdue_cases_and_reads_older_entries(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_cases')]);
        $issue = OperationalIssue::factory()->for($store)->create(['title' => 'Past due case', 'due_date' => today()->subDay()]);
        OperationalIssue::factory()->for($store)->create(['title' => 'Due today case', 'due_date' => today()]);
        OperationalIssue::factory()->for($store)->create(['title' => 'Closed case', 'status' => 'resolved', 'due_date' => today()->subDay()]);
        IssueEntry::factory()->for($issue, 'issue')->create(['body' => 'First comment']);
        IssueEntry::factory()->for($issue, 'issue')->count(30)->create(['body' => 'Recent comment']);
        $call = fn (array $arguments) => $this->withToken('ops_cases')->postJson('/mcp/ops', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'issue-tools', 'arguments' => $arguments],
        ]);

        $call(['overdue' => true])->assertOk()->assertSee('Past due case')->assertDontSee('Due today case')->assertDontSee('Closed case');
        $call(['issue_id' => $issue->id])->assertOk()->assertSee('Recent comment')->assertDontSee('First comment');
        $call(['issue_id' => $issue->id, 'page' => 2])->assertOk()->assertSee('First comment')->assertDontSee('Recent comment');
    }

    public function test_live_lookup_saves_a_reusable_order_observation_and_local_lookup_skips_shopify(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_lookup')]);
        OrderObservation::factory()->create(['summary' => ['financial_status' => 'Foreign status']]);
        $this->mock(ShopifyOrders::class)->shouldReceive('findByOrderNumber')->once()->withArgs(
            fn ($lookupStore, string $number): bool => $lookupStore->is($store) && $number === '1001',
        )->andReturn([['id' => '1001', 'name' => '#1001', 'financial_status' => 'paid']]);

        $call = fn (bool $localOnly) => $this->withToken('ops_lookup')->postJson('/mcp/ops', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'order-lookup-tool', 'arguments' => ['order_number' => '#1001', 'local_only' => $localOnly]],
        ]);

        $call(true)->assertOk()->assertDontSee('Foreign status');
        $call(false)->assertOk()->assertSee('paid');
        $call(true)->assertOk()->assertSee('paid')->assertSee('shopify_lookup')->assertDontSee('Foreign status');
        $this->assertSame(1, OrderObservation::query()->where('store_id', $store->id)->count());
    }

    public function test_failed_live_lookup_returns_a_generic_error_and_saves_no_observation(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_lookup')]);
        $this->mock(ShopifyOrders::class)->shouldReceive('findByOrderNumber')->once()->andThrow(new RuntimeException('Shopify rejected token shpat_secret_value'));

        $response = $this->withToken('ops_lookup')->postJson('/mcp/ops', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'order-lookup-tool', 'arguments' => ['order_number' => '#1001']],
        ]);

        $response->assertOk()->assertJsonPath('result.isError', true)
            ->assertSee('The order could not be loaded. Check the store integration and order number.')
            ->assertDontSee('shpat_secret_value');
        $this->assertSame(0, OrderObservation::query()->count());
    }

    public function test_local_orders_returns_latest_observation_per_order_and_filters_inside_the_token_store(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_archive')]);
        OrderObservation::factory()->for($store)->create(['observed_at' => today()->subDays(2)]);
        OrderObservation::factory()->for($store)->create([
            'observed_at' => today()->subDay(),
            'summary' => ['financial_status' => 'refunded'],
        ]);
        OrderObservation::factory()->for($store)->create(['shopify_id' => '2002', 'order_number' => '2002', 'observed_at' => today()->subDays(2)]);
        OrderObservation::factory()->create(['order_number' => 'foreign-order']);

        $call = function (array $arguments): array {
            $response = $this->withToken('ops_archive')->postJson('/mcp/ops', [
                'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
                'params' => ['name' => 'local-orders-tool', 'arguments' => $arguments],
            ])->assertOk()->assertJsonPath('result.isError', false);

            return json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR)['orders'];
        };

        $this->assertSame(['1001', '2002'], array_column($call([]), 'order_number'));
        $this->assertSame(['refunded'], array_column($call(['order_number' => '#1001', 'observed_since' => today()->subDay()->toDateString()]), 'financial_status'));
        $this->assertSame(['2002'], array_column($call(['shopify_id' => '2002']), 'order_number'));
        $this->assertSame([], $call(['observed_since' => today()->toDateString()]));
    }

    public function test_order_timeline_merges_sources_paginates_globally_and_reports_local_freshness(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_timeline')]);
        $issue = OperationalIssue::factory()->for($store)->create([
            'reference' => '#1001', 'first_seen_at' => now()->subDays(3), 'last_seen_at' => now()->subDays(2),
        ]);
        OrderObservation::factory()->for($store)->create(['first_observed_at' => now()->subDays(4), 'observed_at' => now()]);
        OrderObservation::factory()->create(['source' => 'foreign_source']);
        $store->pushLogs()->create(['order_number' => '1001', 'shopify_id' => '1001', 'shipstation_order_id' => '2001',
            'pushed_at' => now()->subDay(), 'status' => 'success']);
        IssueEntry::factory()->for($issue, 'issue')->count(30)->create(['kind' => 'comment', 'body' => 'Private note']);
        $call = function (int $page): array {
            $response = $this->withToken('ops_timeline')->postJson('/mcp/ops', [
                'jsonrpc' => '2.0', 'id' => $page, 'method' => 'tools/call',
                'params' => ['name' => 'order-timeline-tool', 'arguments' => ['order_number' => '#1001', 'page' => $page]],
            ])->assertOk()->assertJsonPath('result.isError', false)->assertDontSee('Private note')->assertDontSee('foreign_source');

            return json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
        };

        $first = $call(1);
        $second = $call(2);
        $this->assertSame(array_fill(0, 30, 'case_entry'), array_column($first['events'], 'source'));
        $this->assertTrue($first['has_more']);
        $this->assertSame(['shipstation_push', 'case', 'shopify'], array_column($second['events'], 'source'));
        $this->assertFalse($second['has_more']);
        $freshness = array_column($first['freshness'], null, 'source');
        $this->assertSame(now()->toDateTimeString(), $freshness['shopify']['latest_observed_at']);
        $this->assertSame('no_local_record', $freshness['shipment_movement']['status']);
        $this->assertSame($first['freshness'], $second['freshness']);
    }

    public function test_local_changes_compares_catalog_versions_only_in_scope_and_reports_new_shipment_cases(): void
    {
        [$operator, $store] = $this->userWithStore(true, ['shopify_store' => 'example']);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_changes')]);
        config(['services.shopify.catalog_archive_stores' => 'example']);
        $connection = McpConnection::factory()->for($store)->for($operator)->create(['provider' => 'shopify_catalog']);
        $create = function (int $daysAgo, string $scope, int $price, string $currency, bool $available, string $title) use ($connection): void {
            McpCatalogObservation::factory()->create([
                'mcp_connection_id' => $connection->id,
                'scope_hash' => $scope,
                'first_observed_at' => today()->subDays($daysAgo),
                'observed_at' => today()->subDays($daysAgo),
                'summary' => ['title' => $title, 'variants' => [[
                    'id' => 'gid://shopify/ProductVariant/1', 'sku' => 'TEE', 'amount_minor' => $price, 'currency' => $currency, 'available' => $available,
                ]]],
            ]);
        };
        $create(3, 'market-us', 1000, 'USD', true, 'Tee');
        $create(2, 'market-us', 1200, 'USD', true, 'Tee');
        $create(1, 'market-us', 1500, 'USD', false, 'Tee');
        $create(1, 'market-eu', 5000, 'EUR', false, 'Unmatched market');
        $create(2, 'mixed-currency', 1000, 'USD', true, 'Currency changed');
        $create(1, 'mixed-currency', 1500, 'EUR', true, 'Currency changed');
        McpCatalogObservation::factory()->create(['summary' => ['title' => 'Foreign product']]);

        $issue = OperationalIssue::factory()->for($store)->create([
            'source_tool' => 'shipment_movement', 'reference' => '#1001',
            'payload' => ['shipment_id' => '2001', 'classification' => 'carrier_exception', 'tracking_number' => 'private-tracking'],
        ]);
        IssueEntry::factory()->for($issue, 'issue')->create(['kind' => 'opened', 'created_at' => today()->subDay()->endOfDay()]);
        IssueEntry::factory()->for($issue, 'issue')->create(['kind' => 'comment']);
        $foreign = OperationalIssue::factory()->create(['source_tool' => 'shipment_movement', 'reference' => 'foreign-shipment']);
        IssueEntry::factory()->for($foreign, 'issue')->create(['kind' => 'opened']);

        $response = $this->withToken('ops_changes')->postJson('/mcp/ops', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'local-changes-tool', 'arguments' => ['until' => today()->subDay()->toDateString()]],
        ])->assertOk()->assertJsonPath('result.isError', false)->assertDontSee('foreign-shipment')->assertDontSee('private-tracking');
        $result = json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('local_records_only', $result['coverage']);
        $this->assertSame(['Tee'], array_column($result['catalog']['changes'], 'title'));
        $this->assertSame([
            'price' => ['before_minor' => 1200, 'after_minor' => 1500, 'currency' => 'USD'],
            'availability' => ['before' => true, 'after' => false],
        ], $result['catalog']['changes'][0]['variants'][0]['fields']);
        $this->assertSame([$issue->id], array_column($result['shipments']['changes'], 'issue_id'));
        $this->assertSame(route('operational-issues.show', $issue, absolute: false), $result['shipments']['changes'][0]['path']);
    }

    public function test_write_tool_previews_then_confirms_and_refuses_stale_or_cross_store_cases(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_write'), 'can_write' => true]);
        $issue = OperationalIssue::factory()->for($store)->create();
        $args = ['issue_id' => $issue->id, 'status' => 'resolved', 'expected_revision' => $issue->revision(), 'confirm' => false];
        $call = fn (array $arguments) => $this->withToken('ops_write')->postJson('/mcp/ops', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'update-issue-tool', 'arguments' => $arguments]]);
        $call($args)->assertOk()->assertSee('confirmation_required');
        $this->assertSame('open', $issue->fresh()->status->value);
        $this->travel(1)->second();
        $call([...$args, 'confirm' => true])->assertOk()->assertSee('resolved');
        $this->assertSame('resolved', $issue->fresh()->status->value);
        $this->assertSame(1, $issue->entries()->where('kind', 'resolved')->count());
        $call([...$args, 'confirm' => true, 'status' => 'open'])->assertSee('The case changed.');
        $other = OperationalIssue::factory()->create();
        $call([...$args, 'issue_id' => $other->id, 'confirm' => true])->assertDontSee($other->title);
        $this->assertSame('open', $other->fresh()->status->value);
    }

    public function test_invalid_expired_and_removed_store_access_tokens_are_refused(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $token = McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', 'ops_expired'), 'expires_at' => now()->subMinute()]);
        $message = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];
        $this->postJson('/mcp/ops', $message)->assertUnauthorized();
        $this->withToken('ops_expired')->postJson('/mcp/ops', $message)->assertUnauthorized();
        $token->update(['expires_at' => now()->addDay()]);
        $this->withToken('ops_expired')->postJson('/mcp/ops', $message)->assertOk();
        $store->users()->detach($operator);
        $this->withToken('ops_expired')->postJson('/mcp/ops', $message)->assertUnauthorized();
    }

    public function test_personal_tokens_are_hashed_revokeable_and_not_accessible_to_other_users(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $response = $this->actingAs($operator)->withSession(['auth.password_confirmed_at' => now()->timestamp])->post(route('mcp-settings.tokens.store'), ['name' => 'Codex', 'can_write' => '0', 'expires_days' => '30']);
        $response->assertRedirect(route('mcp-settings.index'))->assertSessionMissing('mcp_plain_token');
        $token = $store->mcpAccessTokens()->firstOrFail();
        $this->assertTrue(now()->addDays(30)->equalTo($token->expires_at));
        $ciphertext = session('mcp_token_ciphertext');
        $this->assertIsString($ciphertext);
        $this->assertStringNotContainsString('ops_', $ciphertext);
        $settings = $this->get(route('mcp-settings.index'))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $plain = $settings->viewData('plainToken');
        $this->assertIsString($plain);
        $settings->assertSee($plain)->assertSee('data-confirm="Revoke this MCP token? Clients using it will lose access immediately."', false);
        $this->assertNotSame($ciphertext, $plain);
        $this->assertNotContains($plain, Arr::flatten(session()->all()));
        $this->assertSame(hash('sha256', $plain), $token->token_hash);
        $this->assertArrayNotHasKey('token_hash', $token->toArray());
        $this->get(route('mcp-settings.index'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertViewHas('plainToken', null)->assertDontSee($plain);
        $this->assertSame(1, $store->mcpAccessTokens()->count());
        $this->delete(route('mcp-settings.tokens.destroy', $token))->assertRedirect();
        $this->assertDatabaseMissing('mcp_access_tokens', ['id' => $token->id]);
    }

    public function test_token_creation_requires_a_recent_password_confirmation(): void
    {
        [$operator, $store] = $this->userWithStore(true);

        $this->actingAs($operator)->from(route('mcp-settings.index'))->post(route('mcp-settings.tokens.store'), ['name' => 'Codex', 'can_write' => 1, 'expires_days' => 30])
            ->assertRedirect(route('password.confirm'));

        $this->assertSame(route('mcp-settings.index'), session('url.intended'));
        $this->assertSame(0, $store->mcpAccessTokens()->count());
    }
}
