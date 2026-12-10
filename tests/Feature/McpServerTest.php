<?php

namespace Tests\Feature;

use App\Models\McpAccessToken;
use App\Models\OperationalIssue;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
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
        $store->users()->detach($operator);
        $this->postJson('/mcp/ops', $message)->assertUnauthorized();
    }

    public function test_personal_tokens_are_hashed_revokeable_and_not_accessible_to_other_users(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $response = $this->actingAs($operator)->from(route('mcp-settings.index'))->post(route('mcp-settings.tokens.store'), ['name' => 'Codex', 'can_write' => 0, 'expires_days' => 30]);
        $response->assertSessionHas('mcp_plain_token');
        $plain = session('mcp_plain_token');
        $token = $store->mcpAccessTokens()->firstOrFail();
        $this->assertSame(hash('sha256', $plain), $token->token_hash);
        $this->assertArrayNotHasKey('token_hash', $token->toArray());
        $this->get(route('mcp-settings.index'))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->delete(route('mcp-settings.tokens.destroy', $token))->assertRedirect();
        $this->assertDatabaseMissing('mcp_access_tokens', ['id' => $token->id]);
    }
}
