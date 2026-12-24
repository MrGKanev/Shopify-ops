<?php

namespace Tests\Feature\Console\Commands;

use App\Application\Reports\LocalOperationsRollups;
use App\Models\LoginAttempt;
use App\Models\Store;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DestructiveCommandConfirmationTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @return array<string, array{string, string, array{login_attempts: int, orphan_files: int, rollups: int}}> */
    public static function pruningCommands(): array
    {
        return [
            'operational data' => ['ops:prune-data', 'This permanently deletes old operational history and clears old webhook payloads. Continue?', ['login_attempts' => 0, 'orphan_files' => 1, 'rollups' => 2]],
            'orphan claim files' => ['claims:prune-orphan-files', 'This permanently deletes carrier-claim files that no claim references. Continue?', ['login_attempts' => 1, 'orphan_files' => 0, 'rollups' => 2]],
            'mcp archive' => ['mcp:refresh-archive --prune', 'This permanently deletes expired MCP archive records. Continue?', ['login_attempts' => 1, 'orphan_files' => 1, 'rollups' => 1]],
        ];
    }

    /** @param  array{login_attempts: int, orphan_files: int, rollups: int}  $afterPruning */
    #[DataProvider('pruningCommands')]
    public function test_a_production_run_keeps_data_when_the_confirmation_is_declined(string $command, string $question, array $afterPruning): void
    {
        $this->seedExpiredData();
        $this->app->detectEnvironment(fn (): string => 'production');

        $this->artisan($command)
            ->expectsConfirmation($question, 'no')
            ->assertFailed();

        $this->assertSame(['login_attempts' => 1, 'orphan_files' => 1, 'rollups' => 2], $this->remainingData());
    }

    /** @param  array{login_attempts: int, orphan_files: int, rollups: int}  $afterPruning */
    #[DataProvider('pruningCommands')]
    public function test_a_forced_production_run_deletes_without_a_prompt(string $command, string $question, array $afterPruning): void
    {
        $this->seedExpiredData();
        $this->app->detectEnvironment(fn (): string => 'production');

        $this->artisan($command.' --force')->assertSuccessful();

        $this->assertSame($afterPruning, $this->remainingData());
    }

    public function test_dry_runs_never_ask_for_confirmation_in_production(): void
    {
        $this->seedExpiredData();
        $this->app->detectEnvironment(fn (): string => 'production');

        $this->artisan('ops:prune-data --dry-run')->assertSuccessful();
        $this->artisan('claims:prune-orphan-files --dry-run')->assertSuccessful();
        $this->artisan('mcp:refresh-archive --preview-retention')->assertSuccessful();

        $this->assertSame(['login_attempts' => 1, 'orphan_files' => 1, 'rollups' => 2], $this->remainingData());
    }

    private function seedExpiredData(): void
    {
        $this->travelTo('2026-10-25 12:00:00 UTC');
        $attempt = LoginAttempt::create(['ip' => '203.0.113.9', 'attempts' => 3, 'first_attempt_at' => now()->subDays(200)]);
        $attempt->forceFill(['updated_at' => now()->subDays(200)])->saveQuietly();

        Storage::fake('local');
        Storage::disk('local')->put('carrier-claims/999/888/lost.pdf', 'x');

        config(['mcp-archive.daily_rollup_retention_days' => 30]);
        $rollups = app(LocalOperationsRollups::class);
        $store = Store::factory()->create();
        $rollups->refresh($store, Carbon::parse('2026-09-01'));
        $rollups->refresh($store, Carbon::parse('2026-10-01'));
    }

    /** @return array{login_attempts: int, orphan_files: int, rollups: int} */
    private function remainingData(): array
    {
        return [
            'login_attempts' => LoginAttempt::query()->count(),
            'orphan_files' => count(Storage::disk('local')->allFiles('carrier-claims')),
            'rollups' => DB::table('local_operations_daily_rollups')->count(),
        ];
    }
}
