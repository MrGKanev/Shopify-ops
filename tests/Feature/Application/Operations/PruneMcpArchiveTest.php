<?php

namespace Tests\Feature\Application\Operations;

use App\Application\Operations\PruneMcpArchive;
use App\Models\McpCatalogObservation;
use App\Models\McpConnection;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

class PruneMcpArchiveTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-20 12:00:00 UTC');
        config([
            'mcp-archive.retention_days' => 30,
            'mcp-archive.attempt_retention_days' => null,
            'mcp-archive.catalog_transition_retention_days' => null,
            'mcp-archive.shipment_transition_retention_days' => null,
            'mcp-archive.daily_rollup_retention_days' => null,
        ]);
    }

    private function observation(McpConnection $connection, int $ageInDays): McpCatalogObservation
    {
        return McpCatalogObservation::factory()->create([
            'mcp_connection_id' => $connection->id,
            'first_observed_at' => now()->subDays($ageInDays),
            'observed_at' => now()->subDays($ageInDays),
        ]);
    }

    private function transition(McpConnection $connection, McpCatalogObservation $before, McpCatalogObservation $after, int $ageInDays): void
    {
        DB::table('mcp_catalog_transitions')->insert([
            'mcp_connection_id' => $connection->id, 'shop' => 'example', 'product_id' => $before->product_id,
            'scope_hash' => $before->scope_hash, 'before_id' => $before->id, 'after_id' => $after->id,
            'observed_at' => now()->subDays($ageInDays),
        ]);
    }

    public function test_preview_counts_expired_records_without_deleting_them(): void
    {
        $connection = McpConnection::factory()->create(['provider' => 'shopify_catalog']);
        $expired = $this->observation($connection, 31);
        $recent = $this->observation($connection, 29);
        $this->transition($connection, $expired, $recent, 1);

        $counts = app(PruneMcpArchive::class)->preview();

        $this->assertSame(1, $counts['cascaded_catalog_transitions']);
        $this->assertSame(1, $counts['tables']['mcp_catalog_observations']);
        $this->assertSame(0, $counts['tables']['mcp_klaviyo_observations']);
        $this->assertSame(0, $counts['tables']['mcp_archive_refresh_attempts'], 'Attempts fall back to the observation period.');
        $this->assertNull($counts['tables']['mcp_catalog_transitions']);
        $this->assertNull($counts['tables']['shipment_movement_transitions']);
        $this->assertNull($counts['tables']['local_operations_daily_rollups']);
        $this->assertDatabaseCount('mcp_catalog_observations', 2);
        $this->assertDatabaseCount('mcp_catalog_transitions', 1);
    }

    public function test_cascaded_transitions_already_expired_on_their_own_are_not_counted_twice(): void
    {
        config(['mcp-archive.catalog_transition_retention_days' => 10]);
        $connection = McpConnection::factory()->create(['provider' => 'shopify_catalog']);
        $expired = $this->observation($connection, 31);
        $recent = $this->observation($connection, 29);
        $this->transition($connection, $expired, $recent, 11);
        $this->transition($connection, $recent, $expired, 1);

        $counts = app(PruneMcpArchive::class)->preview();

        $this->assertSame(1, $counts['cascaded_catalog_transitions']);
        $this->assertSame(1, $counts['tables']['mcp_catalog_transitions']);
    }

    public function test_without_an_observation_period_nothing_cascades(): void
    {
        config(['mcp-archive.retention_days' => null]);

        $counts = app(PruneMcpArchive::class)->preview();

        $this->assertNull($counts['cascaded_catalog_transitions']);
        $this->assertNull($counts['tables']['mcp_catalog_observations']);
    }

    public function test_prune_deletes_only_expired_records_and_their_transitions(): void
    {
        $connection = McpConnection::factory()->create(['provider' => 'shopify_catalog']);
        $expired = $this->observation($connection, 31);
        $recent = $this->observation($connection, 29);
        $kept = $this->observation($connection, 1);
        $this->transition($connection, $expired, $recent, 1);
        $this->transition($connection, $recent, $kept, 1);

        app(PruneMcpArchive::class)->prune();

        $this->assertModelMissing($expired);
        $this->assertModelExists($recent);
        $this->assertModelExists($kept);
        $this->assertSame([$recent->id], DB::table('mcp_catalog_transitions')->pluck('before_id')->all());
    }

    public function test_an_invalid_retention_period_is_rejected_before_anything_is_deleted(): void
    {
        config(['mcp-archive.shipment_transition_retention_days' => '0']);
        $connection = McpConnection::factory()->create(['provider' => 'shopify_catalog']);
        $this->observation($connection, 31);

        try {
            app(PruneMcpArchive::class)->prune();
            $this->fail('An invalid retention period must be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Set retention periods to whole numbers of at least one day.', $exception->getMessage());
        }

        $this->assertDatabaseCount('mcp_catalog_observations', 1);
    }

    public function test_the_command_reports_an_invalid_retention_period(): void
    {
        config(['mcp-archive.daily_rollup_retention_days' => 'monthly']);

        $this->artisan('mcp:refresh-archive --preview-retention')
            ->expectsOutput('Set retention periods to whole numbers of at least one day.')
            ->assertExitCode(2);
    }
}
