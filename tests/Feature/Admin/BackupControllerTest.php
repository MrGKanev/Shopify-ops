<?php

namespace Tests\Feature\Admin;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BackupControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withSession(['auth.password_confirmed_at' => now()->timestamp]);
    }

    public function test_only_an_admin_can_view_or_download_backups(): void
    {
        Storage::fake('backups');
        $folder = (string) config('backup.backup.name');
        Storage::disk('backups')->put("{$folder}/2026-09-11-00-00-00.zip", 'zip-bytes');

        $this->get(route('admin.backups.index'))->assertRedirect(route('login'));
        [$operator] = $this->makeUserAndStore(false);
        $this->actingAs($operator)->get(route('admin.backups.index'))->assertForbidden();
        $this->actingAs($operator)->get(route('admin.backups.download', ["{$folder}/2026-09-11-00-00-00.zip"]))->assertForbidden();
    }

    public function test_admin_sees_backup_file_name_and_size(): void
    {
        Storage::fake('backups');
        $folder = (string) config('backup.backup.name');
        Storage::disk('backups')->put("{$folder}/2026-09-11-00-00-00.zip", 'zip-bytes');
        [$admin] = $this->makeUserAndStore(true);

        $this->actingAs($admin)->get(route('admin.backups.index'))
            ->assertOk()
            ->assertSeeText('2026-09-11-00-00-00.zip');
    }

    public function test_admin_can_download_a_backup(): void
    {
        Storage::fake('backups');
        $folder = (string) config('backup.backup.name');
        Storage::disk('backups')->put("{$folder}/2026-09-11-00-00-00.zip", 'zip-bytes');
        [$admin] = $this->makeUserAndStore(true);

        $response = $this->actingAs($admin)->get(route('admin.backups.download', ["{$folder}/2026-09-11-00-00-00.zip"]));

        $response->assertOk();
        $this->assertSame('zip-bytes', $response->streamedContent());
    }

    public function test_it_refuses_to_download_a_path_outside_the_backup_listing(): void
    {
        Storage::fake('backups');
        [$admin] = $this->makeUserAndStore(true);

        $this->actingAs($admin)->get(route('admin.backups.download', ['../../.env']))->assertNotFound();
    }

    public function test_admin_can_create_a_database_backup_on_demand(): void
    {
        [$admin] = $this->makeUserAndStore(true);
        Artisan::shouldReceive('call')->once()->with('backup:run', ['--isolated' => true, '--disable-notifications' => true, '--only-db' => true])->andReturn(0);

        $this->actingAs($admin)->post(route('admin.backups.store'), ['scope' => 'database'])
            ->assertSessionHas('status', 'The database backup was created.');
    }

    /** @return array{User, Store} */
    private function makeUserAndStore(bool $admin): array
    {
        $user = $admin ? User::factory()->admin()->create() : User::factory()->operator()->create();
        $store = Store::factory()->create();
        $user->stores()->attach($store);

        return [$user, $store];
    }

    public function test_backup_download_requires_a_recent_password_confirmation(): void
    {
        $this->flushSession();
        Storage::fake('backups');
        $folder = config('backup.backup.name');
        Storage::disk('backups')->put("{$folder}/2026-09-11-00-00-00.zip", 'archive');
        $admin = User::factory()->admin()->create();
        $store = Store::factory()->create();
        $admin->stores()->attach($store);
        $url = route('admin.backups.download', ["{$folder}/2026-09-11-00-00-00.zip"]);

        $this->actingAs($admin)->get($url)->assertRedirect(route('password.confirm'));
        $this->assertSame($url, session('url.intended'));
    }
}
