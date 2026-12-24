<?php

namespace Tests\Feature\Middleware;

use App\Enums\UserRole;
use App\Models\McpAccessToken;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AuthenticateMcpTokenTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_a_valid_token_reaches_the_server_and_records_its_use(): void
    {
        $token = $this->token('ops_valid');

        $this->listTools('ops_valid')->assertOk()->assertJsonPath('jsonrpc', '2.0');

        $this->assertTrue($token->fresh()->last_used_at->equalTo(now()));
    }

    public function test_a_missing_token_returns_401_with_a_generic_message(): void
    {
        $this->postJson('/mcp/ops', $this->message())
            ->assertUnauthorized()
            ->assertExactJson(['error' => 'Invalid or expired MCP token.']);
    }

    public function test_a_token_without_the_ops_prefix_returns_401_even_when_its_hash_matches(): void
    {
        $this->token('legacy_token');

        $this->listTools('legacy_token')->assertUnauthorized();
    }

    public function test_an_unknown_token_returns_401(): void
    {
        $this->token('ops_valid');

        $this->listTools('ops_other')->assertUnauthorized();
    }

    public function test_a_token_expiring_this_instant_returns_401(): void
    {
        $token = $this->token('ops_expiring', ['expires_at' => now()]);

        $this->listTools('ops_expiring')->assertUnauthorized();
        $this->assertNull($token->fresh()->last_used_at);
    }

    public function test_a_token_whose_owner_was_detached_from_the_store_returns_401(): void
    {
        $token = $this->token('ops_detached');
        $token->user->stores()->detach($token->store_id);

        $this->listTools('ops_detached')->assertUnauthorized();
    }

    public function test_a_token_for_a_store_its_owner_never_had_returns_401(): void
    {
        $owner = User::factory()->operator()->create();
        $owner->stores()->attach(Store::factory()->create());
        McpAccessToken::factory()->for($owner)->for(Store::factory())->create(['token_hash' => hash('sha256', 'ops_foreign')]);

        $this->listTools('ops_foreign')->assertUnauthorized();
    }

    public function test_a_token_of_a_user_demoted_to_viewer_returns_401(): void
    {
        $token = $this->token('ops_demoted');
        $token->user->forceFill(['role' => UserRole::Viewer])->save();

        $this->listTools('ops_demoted')->assertUnauthorized();
    }

    public function test_an_admin_token_is_accepted(): void
    {
        $admin = User::factory()->admin()->create();
        $store = Store::factory()->create();
        $admin->stores()->attach($store);
        McpAccessToken::factory()->for($store)->for($admin)->create(['token_hash' => hash('sha256', 'ops_admin')]);

        $this->listTools('ops_admin')->assertOk();
    }

    /** @param array<string, mixed> $attributes */
    private function token(string $plain, array $attributes = []): McpAccessToken
    {
        [$operator, $store] = $this->userWithStore(true);

        return McpAccessToken::factory()->for($store)->for($operator)->create(['token_hash' => hash('sha256', $plain), ...$attributes]);
    }

    private function listTools(string $token): TestResponse
    {
        return $this->withToken($token)->postJson('/mcp/ops', $this->message());
    }

    /** @return array<string, mixed> */
    private function message(): array
    {
        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];
    }
}
