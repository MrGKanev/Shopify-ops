<?php

namespace Tests\Feature\Console\Commands;

use App\Models\McpConnection;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RefreshMcpArchiveTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @return array<string, array{mixed}> */
    public static function malformedProfileLists(): array
    {
        return ['not decoded' => [null], 'a map instead of a list' => [['first' => ['connection_id' => 1]]], 'text' => ['[]']];
    }

    #[DataProvider('malformedProfileLists')]
    public function test_a_profile_setting_that_is_not_a_list_is_refused(mixed $profiles): void
    {
        config(['mcp-archive.refresh_profiles' => $profiles]);

        $this->artisan('mcp:refresh-archive')
            ->expectsOutput('MCP archive refresh profiles must be a JSON list.')
            ->assertExitCode(2);
    }

    public function test_no_configured_profiles_is_a_successful_no_op(): void
    {
        config(['mcp-archive.refresh_profiles' => []]);

        $this->artisan('mcp:refresh-archive')->assertSuccessful();
        Http::assertNothingSent();
    }

    /** @return array<string, array{string}> */
    public static function invalidBackfills(): array
    {
        return [
            'index out of range' => ['--backfill=1'],
            'negative index' => ['--backfill=-1'],
            'not a number' => ['--backfill=first'],
            'combined with status' => ['--backfill=0 --status'],
        ];
    }

    #[DataProvider('invalidBackfills')]
    public function test_a_backfill_must_name_one_configured_profile(string $options): void
    {
        config(['mcp-archive.refresh_profiles' => [['connection_id' => 1, 'tool' => 'search_catalog', 'target' => 'example']]]);

        $this->artisan('mcp:refresh-archive '.$options)
            ->expectsOutput('Select a configured profile index for backfill.')
            ->assertExitCode(2);
        Http::assertNothingSent();
    }

    public function test_an_invalid_profile_fails_the_run_without_stopping_the_next_profile(): void
    {
        $connection = $this->catalogConnection();
        config(['mcp-archive.refresh_profiles' => [
            ['connection_id' => $connection->id, 'tool' => 'search_catalog', 'target' => 'example', 'interval_hours' => 0],
            ['connection_id' => $connection->id, 'tool' => 'search_catalog', 'target' => 'example'],
        ]]);

        $this->artisan('mcp:refresh-archive --status')
            ->expectsOutput('Invalid MCP archive refresh profile.')
            ->expectsOutputToContain($connection->id.' search_catalog: {"status":"no_recorded_run"')
            ->assertFailed();
    }

    public function test_an_unavailable_connection_is_reported_and_not_called(): void
    {
        $connection = $this->catalogConnection();
        config(['services.shopify.catalog_archive_stores' => '', 'mcp-archive.refresh_profiles' => [
            ['connection_id' => $connection->id, 'tool' => 'search_catalog', 'target' => 'example'],
        ]]);

        $this->artisan('mcp:refresh-archive')
            ->expectsOutput("MCP connection {$connection->id} is unavailable for this refresh.")
            ->assertFailed();
        Http::assertNothingSent();
    }

    public function test_status_reports_each_profile_without_calling_the_provider(): void
    {
        $connection = $this->catalogConnection();
        config(['mcp-archive.refresh_profiles' => [['connection_id' => $connection->id, 'tool' => 'search_catalog', 'target' => 'example']]]);

        $this->artisan('mcp:refresh-archive --status')
            ->expectsOutput($connection->id.' search_catalog: {"status":"no_recorded_run","checkpointed_archived_rows":0,"checkpointed_rows":0,"checkpointed_pages":0,"has_pending_page":false}')
            ->assertSuccessful();
        Http::assertNothingSent();
        $this->assertDatabaseCount('mcp_archive_refresh_attempts', 0);
    }

    private function catalogConnection(): McpConnection
    {
        [$operator, $store] = $this->userWithStore(true, ['shopify_store' => 'example']);
        config(['services.shopify.catalog_archive_stores' => 'example']);

        return McpConnection::factory()->for($store)->for($operator)->create(['provider' => 'shopify_catalog']);
    }
}
