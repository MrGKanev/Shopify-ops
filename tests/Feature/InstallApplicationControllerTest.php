<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\User;
use Dotenv\Dotenv;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class InstallApplicationControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    private string $environmentPath;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('security.installation_token', 'test-setup-token');
        $this->withBasicAuth('setup', 'test-setup-token');

        $this->environmentPath = storage_path('framework/testing/installer-'.bin2hex(random_bytes(8)));
        app(Filesystem::class)->ensureDirectoryExists($this->environmentPath);
        app()->useEnvironmentPath($this->environmentPath);
    }

    protected function tearDown(): void
    {
        app(Filesystem::class)->deleteDirectory($this->environmentPath);

        parent::tearDown();
    }

    public function test_guest_can_render_the_installation_form_when_the_application_is_uninstalled(): void
    {
        $response = $this->get(route('install.create'));

        $response
            ->assertOk()
            ->assertViewIs('install.create')
            ->assertSeeText('Set up your application');
    }

    public function test_web_installation_is_disabled_without_a_configured_setup_secret(): void
    {
        config()->set('security.installation_token', '');
        $this->get(route('install.create'))->assertNotFound();
        $this->post(route('install.store'), $this->installationPayload())->assertNotFound();
        $this->assertFileDoesNotExist(app()->environmentFilePath());
        $this->assertDatabaseCount('users', 0);
    }

    public function test_setup_secret_is_required_for_both_form_and_submission(): void
    {
        $this->withBasicAuth('setup', 'incorrect-secret');
        $this->get(route('install.create'))->assertUnauthorized();
        $this->post(route('install.store'), $this->installationPayload())->assertUnauthorized();
        $this->assertFileDoesNotExist(app()->environmentFilePath());
        $this->assertDatabaseCount('users', 0);
    }

    public function test_database_failure_does_not_reopen_the_installer(): void
    {
        Schema::shouldReceive('hasTable')->with('users')->twice()->andThrow(new RuntimeException('Database unavailable'));
        $this->get(route('install.create'))->assertNotFound();
        $this->post(route('install.store'), $this->installationPayload())->assertNotFound();
        $this->assertFileDoesNotExist(app()->environmentFilePath());
    }

    public function test_installation_marker_keeps_setup_closed_even_when_database_is_empty(): void
    {
        app(Filesystem::class)->put($this->environmentPath.'/.installed', 'installed');
        $this->get(route('install.create'))->assertNotFound();
        $this->post(route('install.store'), $this->installationPayload())->assertNotFound();
        $this->assertDatabaseCount('users', 0);
        $this->assertFileDoesNotExist(app()->environmentFilePath());
    }

    public function test_installation_refuses_a_selected_database_with_existing_users_even_if_store_table_is_missing(): void
    {
        $database = $this->environmentPath.'/existing.sqlite';
        $pdo = new \PDO('sqlite:'.$database);
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY); INSERT INTO users (id) VALUES (9);');
        config()->set('database.connections.mysql', [
            'driver' => 'sqlite',
            'database' => $database,
            'prefix' => '',
        ]);

        try {
            $response = $this->from(route('install.create'))->post(route('install.store'), [
                ...$this->installationPayload(),
                'db_connection' => 'mysql',
                'database' => $database,
                'db_host' => 'localhost',
                'db_port' => '3306',
                'db_username' => 'test',
            ]);

            $response->assertRedirect(route('install.create'))->assertSessionHasErrors('installation');
            $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());
            $this->assertFileDoesNotExist(app()->environmentFilePath());
        } finally {
            config()->set('database.default', 'sqlite');
            DB::purge('mysql');
        }
    }

    public function test_another_installation_cannot_change_configuration_while_setup_is_running(): void
    {
        $lock = fopen($this->environmentPath.'/.installation.lock', 'c');
        $this->assertIsResource($lock);
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));

        try {
            $this->from(route('install.create'))->post(route('install.store'), $this->installationPayload())
                ->assertRedirect(route('install.create'))->assertSessionHasErrors('installation');
            $this->assertFileDoesNotExist(app()->environmentFilePath());
            $this->assertDatabaseCount('users', 0);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function test_failed_installation_and_validation_do_not_flash_credentials(): void
    {
        $payload = array_merge($this->installationPayload(), [
            'db_password' => 'database-secret',
            'shipstation_api_key' => 'shipstation-key',
            'shipstation_api_secret' => 'shipstation-secret',
            'mail_password' => 'smtp-secret',
            'slack_webhook_url' => 'https://hooks.slack.test/services/secret',
            'discord_webhook_url' => 'https://discord.test/api/webhooks/secret',
        ]);
        $lock = fopen($this->environmentPath.'/.installation.lock', 'c');
        $this->assertIsResource($lock);
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));

        try {
            $this->from(route('install.create'))->post(route('install.store'), $payload)->assertSessionHasErrors('installation');
            foreach (['password', 'password_confirmation', 'db_password', 'shopify_access_token', 'shipstation_api_key', 'shipstation_api_secret', 'mail_password', 'slack_webhook_url', 'discord_webhook_url'] as $field) {
                $this->assertNull(session()->getOldInput($field));
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        $this->from(route('install.create'))->post(route('install.store'), [...$payload, 'email' => 'invalid'])->assertSessionHasErrors('email');
        foreach (['password', 'db_password', 'shopify_access_token', 'shipstation_api_key', 'shipstation_api_secret', 'mail_password', 'slack_webhook_url', 'discord_webhook_url'] as $field) {
            $this->assertNull(session()->getOldInput($field));
        }
    }

    public function test_installation_creates_the_administrator_and_first_store_then_locks_the_installer(): void
    {
        $response = $this->post(route('install.store'), $this->installationPayload());

        $response
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', 'Installation complete. You can now sign in.');

        $this->assertDatabaseHas('users', [
            'name' => 'Jane Admin',
            'email' => 'jane@example.com',
            'role' => 'admin',
        ]);
        $this->assertDatabaseHas('stores', [
            'label' => 'Example Store',
            'slug' => 'example-store',
            'shopify_store' => 'example',
        ]);
        $this->assertDatabaseHas('store_user', [
            'user_id' => User::query()->sole()->id,
            'store_id' => Store::query()->sole()->id,
        ]);
        $this->assertStringContainsString('DB_CONNECTION=sqlite', app(Filesystem::class)->get(app()->environmentFilePath()));
        $this->assertFileExists($this->environmentPath.'/.installed');

        $this->get(route('install.create'))->assertNotFound();
    }

    public function test_installation_requires_the_setup_details(): void
    {
        $response = $this
            ->from(route('install.create'))
            ->post(route('install.store'));

        $response
            ->assertRedirect(route('install.create'))
            ->assertSessionHasErrors([
                'db_connection' => 'The db connection field is required.',
                'database' => 'The database field is required.',
                'name' => 'The name field is required.',
                'email' => 'The email field is required.',
                'password' => 'The password field is required.',
                'label' => 'The label field is required.',
                'slug' => 'The slug field is required.',
                'shopify_store' => 'The shopify store field is required.',
                'shopify_access_token' => 'The shopify access token field is required.',
            ]);
    }

    public function test_installation_requires_smtp_details_when_smtp_is_selected(): void
    {
        $payload = array_merge($this->installationPayload(), ['mail_mailer' => 'smtp']);

        $response = $this
            ->from(route('install.create'))
            ->post(route('install.store'), $payload);

        $response
            ->assertRedirect(route('install.create'))
            ->assertSessionHasErrors([
                'mail_host' => 'The mail host field is required.',
                'mail_port' => 'The mail port field is required.',
                'mail_from_address' => 'The mail from address field is required.',
            ]);
        $this->assertSame(0, User::query()->count());
    }

    public function test_installation_rejects_an_invalid_webhook_url(): void
    {
        $payload = array_merge($this->installationPayload(), ['slack_webhook_url' => 'not-a-url']);

        $response = $this
            ->from(route('install.create'))
            ->post(route('install.store'), $payload);

        $response
            ->assertRedirect(route('install.create'))
            ->assertSessionHasErrors(['slack_webhook_url' => 'The slack webhook url field must be a valid URL.']);
        $this->assertSame(0, User::query()->count());
    }

    public function test_installation_rejects_array_values_and_unknown_mail_configuration(): void
    {
        $this->from(route('install.create'))->post(route('install.store'), [
            ...$this->installationPayload(),
            'email' => ['admin@example.com'],
            'slug' => ['store'],
            'shopify_store' => ['example'],
            'shipstation_api_key' => ['key'],
            'mail_mailer' => ['smtp'],
            'mail_encryption' => ['tls'],
        ])->assertRedirect(route('install.create'))
            ->assertSessionHasErrors(['email', 'slug', 'shopify_store', 'shipstation_api_key', 'mail_mailer', 'mail_encryption']);

        $this->from(route('install.create'))->post(route('install.store'), [
            ...$this->installationPayload(),
            'mail_mailer' => 'unknown',
            'mail_encryption' => 'unknown',
        ])->assertSessionHasErrors(['mail_mailer', 'mail_encryption']);

        $this->assertDatabaseCount('users', 0);
        $this->assertFileDoesNotExist(app()->environmentFilePath());
    }

    public function test_installer_is_not_available_after_an_account_exists(): void
    {
        User::factory()->create();

        $this->get(route('install.create'))->assertNotFound();
    }

    public function test_installation_writes_provided_smtp_and_webhook_settings_to_the_environment(): void
    {
        $payload = array_merge($this->installationPayload(), [
            'mail_mailer' => 'smtp',
            'mail_host' => 'smtp.example.com',
            'mail_port' => '587',
            'mail_username' => 'smtp-user',
            'mail_password' => 'smtp-secret',
            'mail_encryption' => 'tls',
            'mail_from_address' => 'ops@example.com',
            'mail_from_name' => 'Example Ops',
            'slack_webhook_url' => 'https://hooks.slack.test/services/x',
            'discord_webhook_url' => 'https://discord.test/api/webhooks/x',
        ]);

        $this->post(route('install.store'), $payload)->assertRedirect(route('login'));

        $environment = app(Filesystem::class)->get(app()->environmentFilePath());
        $this->assertStringContainsString('MAIL_MAILER=smtp', $environment);
        $this->assertStringContainsString('MAIL_HOST=smtp.example.com', $environment);
        $this->assertStringContainsString('MAIL_PORT=587', $environment);
        $this->assertStringContainsString('MAIL_USERNAME=smtp-user', $environment);
        $this->assertStringContainsString('MAIL_PASSWORD=smtp-secret', $environment);
        $this->assertStringContainsString('MAIL_SCHEME=smtps', $environment);
        $this->assertStringContainsString('MAIL_FROM_ADDRESS="ops@example.com"', $environment);
        $this->assertStringContainsString('SLACK_NOTIFICATION_WEBHOOK_URL=https://hooks.slack.test/services/x', $environment);
        $this->assertStringContainsString('DISCORD_NOTIFICATION_WEBHOOK_URL=https://discord.test/api/webhooks/x', $environment);
    }

    public function test_installation_preserves_special_characters_and_resets_stale_smtp_settings(): void
    {
        $password = 'secret${APP_NAME}$1\\suffix"quoted';
        app(Filesystem::class)->put(app()->environmentFilePath(), "APP_NAME=Original\nMAIL_PASSWORD=old\nMAIL_SCHEME=smtps\nMAIL_URL=smtp://old.example\n");

        $this->post(route('install.store'), [
            ...$this->installationPayload(),
            'mail_mailer' => 'smtp',
            'mail_host' => 'smtp.example.com',
            'mail_port' => '587',
            'mail_password' => $password,
            'mail_from_address' => 'ops@example.com',
        ])->assertRedirect(route('login'));

        $environment = Dotenv::parse(app(Filesystem::class)->get(app()->environmentFilePath()));
        $this->assertSame($password, $environment['MAIL_PASSWORD']);
        $this->assertSame('', $environment['MAIL_SCHEME']);
        $this->assertSame('', $environment['MAIL_URL']);
    }

    public function test_installation_defaults_to_the_log_mailer_without_notification_settings(): void
    {
        $this->post(route('install.store'), $this->installationPayload())->assertRedirect(route('login'));

        $environment = app(Filesystem::class)->get(app()->environmentFilePath());
        $this->assertStringContainsString('MAIL_MAILER=log', $environment);
        $this->assertStringContainsString("SLACK_NOTIFICATION_WEBHOOK_URL=\n", $environment);
        $this->assertStringContainsString("DISCORD_NOTIFICATION_WEBHOOK_URL=\n", $environment);
    }

    /** @return array<string, string> */
    private function installationPayload(): array
    {
        return [
            'db_connection' => 'sqlite',
            'database' => (string) config('database.connections.sqlite.database'),
            'name' => 'Jane Admin',
            'email' => 'jane@example.com',
            'password' => 'a-secure-password',
            'password_confirmation' => 'a-secure-password',
            'label' => 'Example Store',
            'slug' => 'example-store',
            'shopify_store' => 'example.myshopify.com',
            'shopify_access_token' => 'shopify-access-token',
            'shipstation_api_key' => '',
            'shipstation_api_secret' => '',
            'store_number' => '',
        ];
    }
}
