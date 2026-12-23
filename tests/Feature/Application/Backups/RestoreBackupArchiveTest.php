<?php

namespace Tests\Feature\Application\Backups;

use App\Application\Backups\RestoreBackupArchive;
use App\Models\User;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use PDO;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class RestoreBackupArchiveTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_failed_sqlite_restore_preserves_the_existing_database_file(): void
    {
        Storage::fake('backups');
        $database = Storage::disk('backups')->path('existing.sqlite');
        $original = new PDO('sqlite:'.$database);
        $original->exec("CREATE TABLE original (value TEXT); INSERT INTO original VALUES ('preserved');");
        $original = null;
        $path = $this->createZip('invalid-sql.zip', ['db-dumps/sqlite.sql' => 'CREATE TABLE replacement (value TEXT); INVALID SQL;']);
        $previousConnection = config('database.default');
        config(['database.default' => 'restore_test', 'database.connections.restore_test' => ['driver' => 'sqlite', 'database' => $database, 'prefix' => '']]);

        try {
            try {
                app(RestoreBackupArchive::class)->handle($path);
                $this->fail('Invalid SQL should fail before replacing the current database.');
            } catch (\PDOException) {
                $original = new PDO('sqlite:'.$database);
                $this->assertSame('preserved', $original->query('SELECT value FROM original')->fetchColumn());
                $this->assertSame(0, (int) $original->query("SELECT count(*) FROM sqlite_master WHERE name = 'replacement'")->fetchColumn());
            }
        } finally {
            config(['database.default' => $previousConnection]);
            DB::purge('restore_test');
        }
    }

    public function test_valid_sqlite_dump_replaces_the_existing_database_file(): void
    {
        Storage::fake('backups');
        $database = Storage::disk('backups')->path('existing.sqlite');
        $original = new PDO('sqlite:'.$database);
        $original->exec('CREATE TABLE original (value TEXT);');
        $original = null;
        $path = $this->createZip('valid-sql.zip', ['db-dumps/sqlite.sql' => "PRAGMA journal_mode=WAL; CREATE TABLE replacement (value TEXT); INSERT INTO replacement VALUES ('restored');"]);
        $previousConnection = config('database.default');
        config(['database.default' => 'restore_test', 'database.connections.restore_test' => ['driver' => 'sqlite', 'database' => $database, 'prefix' => '']]);

        try {
            app(RestoreBackupArchive::class)->handle($path);

            $restored = new PDO('sqlite:'.$database);
            $this->assertSame('restored', $restored->query('SELECT value FROM replacement')->fetchColumn());
            $this->assertSame(0, (int) $restored->query("SELECT count(*) FROM sqlite_master WHERE name = 'original'")->fetchColumn());
        } finally {
            config(['database.default' => $previousConnection]);
            DB::purge('restore_test');
        }
    }

    public function test_sqlite_restore_rejects_an_uncommitted_dump_and_an_active_journal(): void
    {
        Storage::fake('backups');
        $database = Storage::disk('backups')->path('existing.sqlite');
        $original = new PDO('sqlite:'.$database);
        $original->exec("CREATE TABLE original (value TEXT); INSERT INTO original VALUES ('preserved');");
        $original = null;
        $uncommitted = $this->createZip('uncommitted.zip', ['db-dumps/sqlite.sql' => 'BEGIN; CREATE TABLE replacement (value TEXT);']);
        $empty = $this->createZip('empty.zip', ['db-dumps/sqlite.sql' => 'BEGIN; COMMIT;']);
        $valid = $this->createZip('valid-journal.zip', ['db-dumps/sqlite.sql' => 'CREATE TABLE replacement (value TEXT);']);
        $previousConnection = config('database.default');
        config(['database.default' => 'restore_test', 'database.connections.restore_test' => ['driver' => 'sqlite', 'database' => $database, 'prefix' => '']]);

        try {
            try {
                app(RestoreBackupArchive::class)->handle($uncommitted);
                $this->fail('An uncommitted dump must not replace the database.');
            } catch (RuntimeException $exception) {
                $this->assertSame('The SQLite dump left a transaction open.', $exception->getMessage());
            }

            try {
                app(RestoreBackupArchive::class)->handle($empty);
                $this->fail('A dump without tables must not replace the database.');
            } catch (RuntimeException $exception) {
                $this->assertSame('The SQLite dump did not restore any tables.', $exception->getMessage());
            }

            file_put_contents($database.'-journal', 'active');
            try {
                app(RestoreBackupArchive::class)->handle($valid);
                $this->fail('A database with an active journal must not be replaced.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('active journal files', $exception->getMessage());
            }
            unlink($database.'-journal');
            $original = new PDO('sqlite:'.$database);
            $this->assertSame('preserved', $original->query('SELECT value FROM original')->fetchColumn());
        } finally {
            config(['database.default' => $previousConnection]);
            DB::purge('restore_test');
        }
    }

    public function test_encrypted_full_backup_restores_database_and_files(): void
    {
        User::factory()->create();
        Storage::fake('backups');
        Storage::fake('local');
        config()->set('backup.backup.password', 'test-archive-password');
        $path = $this->createZip('encrypted.zip', [
            'db-dumps/sqlite.sql' => 'DELETE FROM users;',
            'storage/app/private/report.csv' => 'private report contents',
        ], 'test-archive-password');

        $result = app(RestoreBackupArchive::class)->handle($path);

        $this->assertDatabaseCount('users', 0);
        $this->assertSame(1, $result['restored_files']);
        $this->assertSame('private report contents', Storage::disk('local')->get('report.csv'));
    }

    public function test_unreadable_encrypted_file_is_rejected_before_database_replacement(): void
    {
        $user = User::factory()->create();
        Storage::fake('backups');
        Storage::fake('local');
        config()->set('backup.backup.password', 'database-password');
        $path = $this->createZip('unreadable-file.zip', [
            'db-dumps/sqlite.sql' => 'DELETE FROM users;',
            'storage/app/private/report.csv' => 'private report contents',
        ], 'database-password', 'different-file-password');

        try {
            app(RestoreBackupArchive::class)->handle($path);
            $this->fail('An unreadable archive must be rejected before restore.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('could not be read', $exception->getMessage());
        }
        $this->assertModelExists($user);
        Storage::disk('local')->assertMissing('report.csv');
    }

    public function test_it_restores_the_database_dump_and_application_files(): void
    {
        User::factory()->create(['email' => 'before-restore@example.com']);
        $this->assertSame(1, User::query()->count());

        Storage::fake('backups');
        Storage::fake('local');
        Storage::fake('public');
        $dump = "DELETE FROM users;\nINSERT INTO users (id, name, email, password, role, created_at, updated_at) VALUES (99, 'Restored Admin', 'restored@example.com', 'hash', 'admin', '2026-01-01 00:00:00', '2026-01-01 00:00:00');";
        $path = $this->createZip('valid.zip', [
            'db-dumps/sqlite-database.sql' => $dump,
            'storage/app/private/reports/example.csv' => 'id,total\n1,2',
            'storage/app/public/branding/logo.png' => 'logo-bytes',
        ]);

        $result = app(RestoreBackupArchive::class)->handle($path);

        $this->assertSame('db-dumps/sqlite-database.sql', $result['database_dump']);
        $this->assertSame(2, $result['restored_files']);
        $this->assertSame(1, User::query()->count());
        $this->assertDatabaseHas('users', ['email' => 'restored@example.com']);
        $this->assertDatabaseMissing('users', ['email' => 'before-restore@example.com']);
        Storage::disk('local')->assertExists('reports/example.csv');
        Storage::disk('public')->assertExists('branding/logo.png');
    }

    public function test_it_skips_archive_entries_that_attempt_path_traversal(): void
    {
        Storage::fake('backups');
        Storage::fake('local');
        $path = $this->createZip('traversal.zip', [
            'db-dumps/sqlite-database.sql' => 'SELECT 1;',
            'storage/app/private/../../../etc/passwd' => 'malicious',
            'storage/app/private/reports/safe.csv' => 'id,total',
        ]);

        $result = app(RestoreBackupArchive::class)->handle($path);

        $this->assertSame(1, $result['restored_files']);
        Storage::disk('local')->assertExists('reports/safe.csv');
    }

    public function test_it_rejects_a_changed_archive_before_replacing_the_database_or_files(): void
    {
        User::factory()->create(['email' => 'before-restore@example.com']);
        Storage::fake('backups');
        Storage::fake('local');
        $path = $this->createZip('changed.zip', [
            'db-dumps/sqlite-database.sql' => 'DELETE FROM users;',
            'storage/app/private/reports/example.csv' => 'replacement',
        ]);

        try {
            app(RestoreBackupArchive::class)->handle($path, str_repeat('0', 64));
            $this->fail('Expected the changed archive to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The backup archive changed after it was verified.', $exception->getMessage());
        }

        $this->assertDatabaseHas('users', ['email' => 'before-restore@example.com']);
        Storage::disk('local')->assertMissing('reports/example.csv');
    }

    public function test_it_streams_a_mysql_dump_file_into_the_mysql_client(): void
    {
        $pipedInput = null;
        Process::fake(function (PendingProcess $process) use (&$pipedInput) {
            $pipedInput = is_resource($process->input) ? stream_get_contents($process->input) : $process->input;

            return Process::result();
        });
        config([
            'database.default' => 'mysql',
            'database.connections.mysql.host' => 'db.internal',
            'database.connections.mysql.port' => '3306',
            'database.connections.mysql.username' => 'ops',
            'database.connections.mysql.password' => 'super-secret',
            'database.connections.mysql.database' => 'shopify_ops',
        ]);
        Storage::fake('backups');
        $path = $this->createZip('mysql.zip', ['db-dumps/mysql-shopify_ops.sql' => 'INSERT INTO users VALUES (1);']);

        $result = app(RestoreBackupArchive::class)->handle($path);

        $this->assertSame('db-dumps/mysql-shopify_ops.sql', $result['database_dump']);
        $this->assertSame('INSERT INTO users VALUES (1);', $pipedInput);
        Process::assertRan(fn (PendingProcess $process): bool => $process->command === ['mysql', '--host=db.internal', '--port=3306', '--user=ops', 'shopify_ops']
            && $process->environment === ['MYSQL_PWD' => 'super-secret']
            && is_resource($process->input) === false);
    }

    public function test_database_restore_extracts_the_dump_into_the_workspace_and_removes_it_afterwards(): void
    {
        User::factory()->create();
        Storage::fake('backups');
        $workspace = Storage::disk('backups')->path('workspace');
        mkdir($workspace, 0700, true);
        $path = $this->createZip('workspace.zip', ['db-dumps/sqlite.sql' => 'DELETE FROM users;']);
        $restorer = app(RestoreBackupArchive::class);
        $archive = $workspace.'/archive.zip';
        $restorer->downloadVerifiedArchive($path, (string) hash_file('sha256', Storage::disk('backups')->path($path)), $archive);

        $this->assertSame('db-dumps/sqlite.sql', $restorer->restoreDatabase($archive, $workspace));

        $this->assertDatabaseCount('users', 0);
        $this->assertSame(['archive.zip'], array_values(array_diff(scandir($workspace) ?: [], ['.', '..'])));
    }

    public function test_application_files_resume_from_the_given_offset(): void
    {
        Storage::fake('backups');
        Storage::fake('local');
        $path = $this->createZip('offset.zip', [
            'db-dumps/sqlite.sql' => 'SELECT 1;',
            'storage/app/private/one.csv' => 'one',
            'storage/app/private/two.csv' => 'two',
            'storage/app/private/three.csv' => 'three',
        ]);
        $archive = Storage::disk('backups')->path($path);
        $restorer = app(RestoreBackupArchive::class);

        $this->assertSame(3, $restorer->applicationFileCount($archive));
        $this->assertSame(3, $restorer->restoreApplicationFiles($archive, 2));

        Storage::disk('local')->assertMissing('one.csv');
        Storage::disk('local')->assertMissing('two.csv');
        $this->assertSame('three', Storage::disk('local')->get('three.csv'));
    }

    public function test_a_reused_local_archive_copy_is_replaced_when_it_no_longer_matches_the_checksum(): void
    {
        Storage::fake('backups');
        $path = $this->createZip('reuse.zip', ['db-dumps/sqlite.sql' => 'SELECT 1;']);
        $checksum = (string) hash_file('sha256', Storage::disk('backups')->path($path));
        $destination = Storage::disk('backups')->path('local-copy.zip');
        file_put_contents($destination, 'truncated');

        app(RestoreBackupArchive::class)->downloadVerifiedArchive($path, $checksum, $destination);

        $this->assertSame($checksum, hash_file('sha256', $destination));
        $this->assertSame($checksum, app(RestoreBackupArchive::class)->checksum($path));
        $this->assertNull(app(RestoreBackupArchive::class)->checksum((string) config('backup.backup.name').'/missing.zip'));
    }

    public function test_it_fails_when_the_mysql_client_exits_with_an_error(): void
    {
        Process::fake(['*mysql*' => Process::result(errorOutput: 'Access denied', exitCode: 1)]);
        config(['database.default' => 'mysql']);
        Storage::fake('backups');
        $path = $this->createZip('mysql-failure.zip', ['db-dumps/mysql-shopify_ops.sql' => 'INSERT INTO users VALUES (1);']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The mysql client failed to restore the dump: Access denied');

        app(RestoreBackupArchive::class)->handle($path);
    }

    public function test_it_rejects_an_unsupported_database_driver(): void
    {
        config(['database.default' => 'pgsql']);
        Storage::fake('backups');
        $path = $this->createZip('pgsql.zip', ['db-dumps/pgsql-shopify_ops.sql' => 'INSERT INTO users VALUES (1);']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Restoring the 'pgsql' driver is not supported.");

        app(RestoreBackupArchive::class)->handle($path);
    }

    public function test_it_rejects_an_archive_without_a_database_dump(): void
    {
        Storage::fake('backups');
        $path = $this->createZip('without-dump.zip', ['storage/app/private/reports/example.csv' => 'contents']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No database dump was found in the backup archive.');

        app(RestoreBackupArchive::class)->handle($path);
    }

    public function test_it_rejects_a_missing_archive(): void
    {
        Storage::fake('backups');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The backup archive no longer exists.');

        app(RestoreBackupArchive::class)->handle((string) config('backup.backup.name').'/missing.zip');
    }

    public function test_it_skips_hostile_names_but_restores_legitimate_double_dot_file_names_to_the_right_disk(): void
    {
        Storage::fake('backups');
        Storage::fake('local');
        Storage::fake('public');
        $path = $this->createZip('hostile.zip', [
            'db-dumps/sqlite-database.sql' => 'SELECT 1;',
            'storage/app/private/back\\slash.csv' => 'backslash',
            'storage/app/private/nul'."\0".'.csv' => 'nul',
            'storage/app/private/../escape.csv' => 'parent',
            'storage/app/private/dir/../escape.csv' => 'inner parent',
            'storage/app/private/a..b.csv' => 'legitimate',
            'storage/app/public/dots..txt' => 'public legitimate',
            'storage/app/public/storage/app/private/nested.txt' => 'public nested',
            'storage/app/private//absolute.csv' => 'absolute',
        ]);

        $result = app(RestoreBackupArchive::class)->handle($path);

        Storage::disk('local')->assertExists('a..b.csv');
        Storage::disk('public')->assertExists('dots..txt');
        Storage::disk('public')->assertExists('storage/app/private/nested.txt');
        Storage::disk('local')->assertMissing('nested.txt');
        Storage::disk('local')->assertMissing('escape.csv');
        Storage::disk('local')->assertMissing('back\\slash.csv');
        $this->assertSame([], array_values(array_filter(Storage::disk('local')->allFiles(), fn (string $file): bool => str_contains($file, 'escape') || str_contains($file, 'back') || str_contains($file, "\0"))));
        $this->assertFileDoesNotExist(dirname(Storage::disk('local')->path('x'), 2).'/escape.csv');
        $this->assertGreaterThanOrEqual(4, $result['restored_files']);
    }

    public function test_it_reports_a_failed_file_write_after_the_database_was_replaced_and_cleans_temporary_files(): void
    {
        User::factory()->create();
        Storage::fake('backups');
        $path = $this->createZip('put-fails.zip', [
            'db-dumps/sqlite-database.sql' => "DELETE FROM users;\nINSERT INTO users (id, name, email, password, role, created_at, updated_at) VALUES (7, 'Restored', 'put-fails@example.com', 'hash', 'admin', '2026-01-01 00:00:00', '2026-01-01 00:00:00');",
            'storage/app/private/reports/one.csv' => 'one',
        ]);
        $failing = \Mockery::mock(Filesystem::class);
        $failing->shouldReceive('put')->once()->andReturn(false);
        Storage::set('local', $failing);
        $before = glob(sys_get_temp_dir().'/shopify-ops-restore-*') ?: [];

        try {
            app(RestoreBackupArchive::class)->handle($path);
            $this->fail('A failed file write must surface as an exception.');
        } catch (RuntimeException $exception) {
            $this->assertSame('An application file could not be restored.', $exception->getMessage());
        }

        $this->assertDatabaseHas('users', ['email' => 'put-fails@example.com']);
        $this->assertSame($before, glob(sys_get_temp_dir().'/shopify-ops-restore-*') ?: []);
    }

    public function test_it_removes_temporary_files_after_success_and_after_a_rejected_archive(): void
    {
        Storage::fake('backups');
        Storage::fake('local');
        $before = glob(sys_get_temp_dir().'/shopify-ops-restore-*') ?: [];
        $good = $this->createZip('clean.zip', ['db-dumps/sqlite-database.sql' => 'SELECT 1;', 'storage/app/private/a.csv' => 'a']);
        $bad = $this->createZip('clean-bad.zip', ['storage/app/private/a.csv' => 'a']);

        app(RestoreBackupArchive::class)->handle($good);
        try {
            app(RestoreBackupArchive::class)->handle($bad);
            $this->fail('An archive without a dump must be rejected.');
        } catch (RuntimeException) {
        }

        $this->assertSame($before, glob(sys_get_temp_dir().'/shopify-ops-restore-*') ?: []);
    }

    /** @param array<string, string> $entries */
    public function test_database_dump_directory_entry_is_not_treated_as_the_dump(): void
    {
        $user = User::factory()->create();
        Storage::fake('backups');
        Storage::fake('local');
        $path = $this->createZip('directory-entry.zip', ['db-dumps/' => '']);

        try {
            app(RestoreBackupArchive::class)->handle($path);
            $this->fail('An archive without a database dump must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('No database dump', $exception->getMessage());
        }
        $this->assertModelExists($user);
    }

    private function createZip(string $name, array $entries, ?string $password = null, ?string $filePassword = null): string
    {
        $folder = (string) config('backup.backup.name');
        $path = "{$folder}/{$name}";
        $absolutePath = Storage::disk('backups')->path($path);
        if (! is_dir(dirname($absolutePath))) {
            mkdir(dirname($absolutePath), 0777, true);
        }
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($absolutePath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($entries as $entry => $contents) {
            $this->assertTrue($zip->addFromString($entry, $contents));
            if ($password !== null) {
                $this->assertTrue($zip->setEncryptionName($entry, ZipArchive::EM_AES_256,
                    str_starts_with($entry, 'storage/') ? ($filePassword ?? $password) : $password));
            }
        }
        $this->assertTrue($zip->close());

        return $path;
    }
}
