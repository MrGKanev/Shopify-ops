<?php

namespace Tests\Feature\Http;

use App\Integrations\Mcp\RemoteMcpClient;
use App\Models\McpConnection;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\RedirectResponse;
use Laravel\Mcp\Client\Exceptions\OAuthException;
use Laravel\Mcp\Client\OAuth\OAuthClient;
use Laravel\Mcp\Client\OAuth\TokenSet;
use Laravel\Mcp\WebClient;
use Mockery;
use Tests\TestCase;

class McpOAuthConnectTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function fakeAuthorization(OAuthClient $oauth, int $times = 1): void
    {
        $web = Mockery::mock(WebClient::class);
        $web->shouldReceive('oAuthClient')->times($times)->andReturn($oauth);
        $service = Mockery::mock(RemoteMcpClient::class)->makePartial();
        $service->shouldReceive('authorizationClient')->times($times)->andReturn($web);
        $this->app->instance(RemoteMcpClient::class, $service);
    }

    public function test_klaviyo_connect_redirects_to_the_provider_and_binds_the_callback_to_this_user_store_and_endpoint(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $connection = McpConnection::factory()->for($store)->for($operator)->create();
        $oauth = Mockery::mock(OAuthClient::class);
        $oauth->shouldReceive('redirect')->once()->andReturn(new RedirectResponse('https://auth.klaviyo.test/authorize?state=abc'));
        $oauth->shouldReceive('exchangeCallback')->once()->andReturn(new TokenSet('access-from-connect', 'refresh-from-connect', now()->addHour()->timestamp));
        $this->fakeAuthorization($oauth, 2);

        $this->actingAs($operator)->post(route('mcp-client.connect', $connection))
            ->assertRedirect('https://auth.klaviyo.test/authorize?state=abc')
            ->assertSessionHas('mcp_oauth_binding', [
                'connection' => $connection->id, 'user' => $operator->id, 'store' => $store->id,
                'endpoint' => $connection->endpoint(), 'until' => now()->addMinutes(10)->timestamp,
            ]);
        $this->get(route('mcp-client.callback', $connection))->assertRedirect(route('mcp-client.show', $connection));

        $this->assertSame('access-from-connect', $connection->fresh()->credentials['access_token']);
    }

    public function test_the_binding_from_connect_expires_after_ten_minutes(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $connection = McpConnection::factory()->for($store)->for($operator)->create();
        $oauth = Mockery::mock(OAuthClient::class);
        $oauth->shouldReceive('redirect')->once()->andReturn(new RedirectResponse('https://auth.klaviyo.test/authorize'));
        $oauth->shouldNotReceive('exchangeCallback');
        $this->fakeAuthorization($oauth);

        $this->actingAs($operator)->post(route('mcp-client.connect', $connection))->assertRedirect('https://auth.klaviyo.test/authorize');
        $this->travel(11)->minutes();

        $this->get(route('mcp-client.callback', $connection))->assertForbidden();
        $this->assertNull($connection->fresh()->credentials);
    }

    public function test_catalog_connections_cannot_start_oauth_and_return_404(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $connection = McpConnection::factory()->for($store)->for($operator)->create(['provider' => 'shopify_catalog']);
        $this->mock(RemoteMcpClient::class)->shouldNotReceive('authorizationClient');

        $this->actingAs($operator)->post(route('mcp-client.connect', $connection))
            ->assertNotFound()
            ->assertSessionMissing('mcp_oauth_binding');
    }

    public function test_connecting_another_users_or_another_stores_connection_returns_404(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $colleaguesConnection = McpConnection::factory()->for($store)->create();
        $otherStoresConnection = McpConnection::factory()->for($operator)->create();
        $this->mock(RemoteMcpClient::class)->shouldNotReceive('authorizationClient');

        $this->actingAs($operator)->post(route('mcp-client.connect', $colleaguesConnection))->assertNotFound();
        $this->post(route('mcp-client.connect', $otherStoresConnection))->assertNotFound();

        $this->assertNull(session('mcp_oauth_binding'));
    }

    public function test_guests_are_redirected_to_login_and_viewers_are_forbidden(): void
    {
        [$viewer, $store] = $this->userWithStore();
        $connection = McpConnection::factory()->for($store)->for($viewer)->create();
        $this->mock(RemoteMcpClient::class)->shouldNotReceive('authorizationClient');

        $this->post(route('mcp-client.connect', $connection))->assertRedirect(route('login'));
        $this->actingAs($viewer)->post(route('mcp-client.connect', $connection))->assertForbidden();
    }

    public function test_a_provider_discovery_failure_returns_to_the_previous_page_with_an_error(): void
    {
        [$operator, $store] = $this->userWithStore(true);
        $connection = McpConnection::factory()->for($store)->for($operator)->create();
        $oauth = Mockery::mock(OAuthClient::class);
        $oauth->shouldReceive('redirect')->once()->andThrow(new OAuthException('Authorization server metadata missing.'));
        $this->fakeAuthorization($oauth);

        $this->actingAs($operator)->from(route('mcp-settings.index'))->post(route('mcp-client.connect', $connection))
            ->assertRedirect(route('mcp-settings.index'))
            ->assertSessionHasErrors(['mcp' => 'OAuth could not be started. Check the application URL and try again.']);
        $this->assertNull($connection->fresh()->credentials);
    }
}
