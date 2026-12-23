<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TrustedProxiesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/_test/client', fn (Request $request): array => ['ip' => $request->ip(), 'secure' => $request->isSecure()]);
    }

    public function test_listed_proxy_from_config_resolves_the_forwarded_client_ip_and_scheme(): void
    {
        config(['security.trusted_proxies' => ['10.0.0.0/8']]);

        $this->viaProxy('10.1.2.3')->assertExactJson(['ip' => '203.0.113.9', 'secure' => true]);
    }

    public function test_proxies_outside_the_configured_list_are_not_trusted(): void
    {
        config(['security.trusted_proxies' => ['10.0.0.0/8']]);

        $this->viaProxy('192.0.2.50')->assertExactJson(['ip' => '192.0.2.50', 'secure' => false]);
    }

    public function test_wildcard_trusts_the_calling_proxy(): void
    {
        config(['security.trusted_proxies' => ['*']]);

        $this->viaProxy('192.0.2.50')->assertExactJson(['ip' => '203.0.113.9', 'secure' => true]);
    }

    public function test_no_configured_proxies_ignores_forwarded_headers(): void
    {
        config(['security.trusted_proxies' => []]);

        $this->viaProxy('10.1.2.3')->assertExactJson(['ip' => '10.1.2.3', 'secure' => false]);
    }

    private function viaProxy(string $proxyIp): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $proxyIp])
            ->withHeaders(['X-Forwarded-For' => '203.0.113.9', 'X-Forwarded-Proto' => 'https'])
            ->getJson('/_test/client')
            ->assertOk();
    }
}
