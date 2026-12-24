<?php

namespace Tests\Feature\Application\Backups;

use App\Application\Backups\VerifyBackupArchive;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class VerifyBackupArchiveTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_it_streams_and_verifies_every_entry_and_the_database_dump(): void
    {
        Storage::fake('backups');
        $path = $this->createZip('valid.zip', [
            'db-dumps/sqlite-sqlite-database.sql' => "BEGIN TRANSACTION;\nCREATE TABLE users (id integer);\nCOMMIT;",
            'files/readme.txt' => 'backup file',
        ]);

        $verification = app(VerifyBackupArchive::class)->handle($path);

        $this->assertSame('verified', $verification->status);
        $this->assertSame(2, $verification->entries);
        $this->assertSame('db-dumps/sqlite-sqlite-database.sql', $verification->database_dump);
        $this->assertSame(64, strlen((string) $verification->checksum));
        $this->assertNull($verification->error);
    }

    public function test_it_records_corrupt_and_incomplete_archives_as_failed(): void
    {
        Storage::fake('backups');
        $folder = (string) config('backup.backup.name');
        Storage::disk('backups')->put("{$folder}/corrupt.zip", 'not-a-zip');
        $withoutDump = $this->createZip('without-dump.zip', ['files/readme.txt' => 'backup file']);

        $corrupt = app(VerifyBackupArchive::class)->handle("{$folder}/corrupt.zip");
        $incomplete = app(VerifyBackupArchive::class)->handle($withoutDump);

        $this->assertSame('failed', $corrupt->status);
        $this->assertStringContainsString('ZIP integrity check failed', (string) $corrupt->error);
        $this->assertSame('failed', $incomplete->status);
        $this->assertSame('No database dump was found in the backup archive.', $incomplete->error);
    }

    public function test_a_database_dump_without_restore_statements_is_not_verified(): void
    {
        Storage::fake('backups');
        $path = $this->createZip('garbage-dump.zip', ['db-dumps/sqlite-database.sql' => 'mysqldump: Got error: 1045 Access denied']);

        $verification = app(VerifyBackupArchive::class)->handle($path);

        $this->assertSame('failed', $verification->status);
        $this->assertSame('The database dump does not contain a recognizable restore statement.', $verification->error);
    }

    public function test_an_encrypted_archive_is_verified_only_with_the_configured_password(): void
    {
        Storage::fake('backups');
        $path = $this->createZip('encrypted.zip', ['db-dumps/sqlite-database.sql' => 'BEGIN TRANSACTION; CREATE TABLE users (id integer); COMMIT;'], password: 'archive-secret');

        config(['backup.backup.password' => 'archive-secret']);
        $verified = app(VerifyBackupArchive::class)->handle($path);
        config(['backup.backup.password' => 'wrong-secret']);
        $rejected = app(VerifyBackupArchive::class)->handle($path);

        $this->assertSame('verified', $verified->status);
        $this->assertSame('db-dumps/sqlite-database.sql', $verified->database_dump);
        $this->assertSame('failed', $rejected->status);
        $this->assertSame('Archive entry db-dumps/sqlite-database.sql could not be read.', $rejected->error);
    }

    /** @param array<string, string> $entries */
    private function createZip(string $name, array $entries, ?string $password = null): string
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
                $this->assertTrue($zip->setEncryptionName($entry, ZipArchive::EM_AES_256, $password));
            }
        }
        $this->assertTrue($zip->close());

        return $path;
    }
}
