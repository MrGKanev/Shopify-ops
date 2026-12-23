<?php

namespace Tests\Feature\Integrations\Concerns;

use App\Integrations\Exceptions\RateLimited;
use App\Integrations\Exceptions\UnexpectedResponse;
use App\Integrations\ShipStation\ShipStationClient;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RetriesTransientRequestsTest extends TestCase
{
    private const string ORDERS_URL = 'https://ssapi.shipstation.com/orders*';

    private function client(): ShipStationClient
    {
        return new ShipStationClient('retry-key-'.$this->name(), 'secret');
    }

    public function test_server_errors_are_retried_with_increasing_backoff_until_a_success(): void
    {
        Http::fake([self::ORDERS_URL => Http::sequence()->push([], 503)->push([], 502)->push(['orders' => []])]);

        $this->client()->healthCheck();

        Http::assertSentCount(3);
        Sleep::assertSequence([Sleep::for(100)->milliseconds(), Sleep::for(500)->milliseconds()]);
    }

    public function test_connection_failures_are_retried(): void
    {
        Http::fake([self::ORDERS_URL => Http::sequence()->pushFailedConnection()->push(['orders' => []])]);

        $this->client()->healthCheck();

        Http::assertSentCount(2);
        Sleep::assertSequence([Sleep::for(100)->milliseconds()]);
    }

    public function test_four_attempts_are_made_before_a_persistent_server_error_is_surfaced(): void
    {
        Http::fake([self::ORDERS_URL => Http::response([], 500)]);

        try {
            $this->client()->healthCheck();
            $this->fail('A persistent server error must be surfaced.');
        } catch (UnexpectedResponse $exception) {
            $this->assertSame(500, $exception->status);
        }

        Http::assertSentCount(4);
        Sleep::assertSequence([Sleep::for(100)->milliseconds(), Sleep::for(500)->milliseconds(), Sleep::for(1000)->milliseconds()]);
    }

    public function test_client_errors_are_not_retried(): void
    {
        Http::fake([self::ORDERS_URL => Http::response([], 404)]);

        try {
            $this->client()->healthCheck();
            $this->fail('A client error must be surfaced.');
        } catch (UnexpectedResponse $exception) {
            $this->assertSame(404, $exception->status);
        }

        Http::assertSentCount(1);
        Sleep::assertNeverSlept();
    }

    /** @return array<string, array{0: array<string, string>, 1: int}> */
    public static function rateLimitHeaders(): array
    {
        return [
            'reset header in seconds' => [['X-Rate-Limit-Reset' => '7'], 7000],
            'fractional reset rounds up' => [['X-Rate-Limit-Reset' => '2.2'], 3000],
            'zero reset waits at least one second' => [['X-Rate-Limit-Reset' => '0'], 1000],
            'reset wins over retry-after' => [['X-Rate-Limit-Reset' => '4', 'Retry-After' => '9'], 4000],
            'retry-after used without reset' => [['Retry-After' => '9'], 9000],
            'long waits are capped at one minute' => [['X-Rate-Limit-Reset' => '600'], 60000],
            'non-numeric headers fall back to backoff' => [['Retry-After' => 'Wed, 21 Oct 2026 07:28:00 GMT'], 100],
            'no headers fall back to backoff' => [[], 100],
        ];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('rateLimitHeaders')]
    public function test_rate_limited_responses_wait_as_long_as_the_provider_asks(array $headers, int $expectedMilliseconds): void
    {
        Http::fake([self::ORDERS_URL => Http::sequence()->push([], 429, $headers)->push(['orders' => []])]);

        $this->client()->healthCheck();

        Http::assertSentCount(2);
        Sleep::assertSequence([Sleep::for($expectedMilliseconds)->milliseconds()]);
    }

    public function test_exhausted_rate_limit_retries_surface_the_provider_wait(): void
    {
        Http::fake([self::ORDERS_URL => Http::response([], 429, ['Retry-After' => '5'])]);

        try {
            $this->client()->healthCheck();
            $this->fail('A persistent rate limit must be surfaced.');
        } catch (RateLimited $exception) {
            $this->assertSame(5, $exception->retryAfter);
        }

        Http::assertSentCount(4);
        Sleep::assertSleptTimes(3);
    }

    public function test_writes_are_never_retried_after_a_server_error(): void
    {
        Http::fake(['https://ssapi.shipstation.com/orders/restorefromhold' => Http::response([], 503)]);

        try {
            $this->client()->restoreOrder(7);
            $this->fail('A failed write must be surfaced.');
        } catch (UnexpectedResponse $exception) {
            $this->assertSame(503, $exception->status);
        }

        Http::assertSentCount(1);
        Sleep::assertNeverSlept();
    }
}
