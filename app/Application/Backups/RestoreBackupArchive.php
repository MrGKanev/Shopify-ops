<?php

namespace App\Application\Backups;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use PDO;
use RuntimeException;
use ZipArchive;

/**
 * Restores a backup archive in independently repeatable steps (download + checksum, database, application
 * files) so the admin restore chain can checkpoint and resume them. Archive entries are streamed to disk; the
 * database dump is never extracted into a PHP string.
 */
class RestoreBackupArchive
{
    /** @return array{database_dump:string,restored_files:int} */
    public function handle(string $path, ?string $expectedChecksum = null): array
    {
        $workspace = sys_get_temp_dir().'/shopify-ops-restore-'.bin2hex(random_bytes(16));
        File::ensureDirectoryExists($workspace, 0700);

        try {
            $archive = $workspace.'/archive.zip';
            $this->downloadVerifiedArchive($path, $expectedChecksum, $archive);
            $databaseDump = $this->restoreDatabase($archive, $workspace);
            $restoredFiles = $this->restoreApplicationFiles($archive, 0);

            return ['database_dump' => $databaseDump, 'restored_files' => $restoredFiles];
        } finally {
            File::deleteDirectory($workspace);
        }
    }

    /**
     * Places a local copy of the archive at $destination whose SHA-256 equals the approved checksum. An existing
     * local copy is reused only when it still matches; otherwise the archive is downloaded again, so a re-uploaded
     * archive is accepted only when it is byte-for-byte identical.
     */
    public function downloadVerifiedArchive(string $path, ?string $expectedChecksum, string $destination): void
    {
        if ($expectedChecksum !== null && is_file($destination) && hash_equals($expectedChecksum, (string) hash_file('sha256', $destination))) {
            return;
        }

        $disk = Storage::disk('backups');
        if (! in_array($path, $disk->allFiles((string) config('backup.backup.name')), true)) {
            throw new RuntimeException('The backup archive no longer exists.');
        }

        $this->downloadArchive($disk, $path, $destination);
        chmod($destination, 0600);
        if ($expectedChecksum !== null && ! hash_equals($expectedChecksum, (string) hash_file('sha256', $destination))) {
            unlink($destination);

            throw new RuntimeException('The backup archive changed after it was verified.');
        }
    }

    /**
     * SHA-256 of the archive currently stored on the backups disk, or null when it no longer exists.
     */
    public function checksum(string $path): ?string
    {
        $disk = Storage::disk('backups');
        if (! in_array($path, $disk->allFiles((string) config('backup.backup.name')), true)) {
            return null;
        }

        $source = $disk->readStream($path);
        if (! is_resource($source)) {
            return null;
        }

        try {
            $context = hash_init('sha256');
            hash_update_stream($context, $source);

            return hash_final($context);
        } finally {
            fclose($source);
        }
    }

    /**
     * Replaces the database from the archive's dump after checking that every application file is readable.
     *
     * @return string the archive entry name of the restored dump
     */
    public function restoreDatabase(string $archive, string $workspace): string
    {
        $dumpPath = $workspace.'/database-dump.sql';

        try {
            $zip = $this->openArchive($archive);
            try {
                $databaseDump = $this->extractDatabaseDump($zip, $dumpPath);
                foreach ($this->applicationFileEntries($zip) as $entry) {
                    $this->copyEntry($zip, $entry['index'], null);
                }
            } finally {
                $zip->close();
            }

            $this->restoreDatabaseFrom($dumpPath);

            return $databaseDump;
        } finally {
            if (is_file($dumpPath)) {
                unlink($dumpPath);
            }
        }
    }

    public function applicationFileCount(string $archive): int
    {
        $zip = $this->openArchive($archive);
        try {
            return count($this->applicationFileEntries($zip));
        } finally {
            $zip->close();
        }
    }

    /**
     * Streams application files from the archive to their disks, starting at the $offset-th file (archive order).
     * Stops early when $shouldStop returns true after a file. $progress receives the running count.
     *
     * @param  (callable(): bool)|null  $shouldStop
     * @param  (callable(int): void)|null  $progress
     * @return int number of application files restored so far, counting the $offset already restored
     */
    public function restoreApplicationFiles(string $archive, int $offset, ?callable $shouldStop = null, ?callable $progress = null): int
    {
        $zip = $this->openArchive($archive);
        try {
            $entries = $this->applicationFileEntries($zip);
            $restored = min(max(0, $offset), count($entries));
            for ($position = $restored; $position < count($entries); $position++) {
                $entry = $entries[$position];
                $stream = $zip->getStreamIndex($entry['index']);
                if ($stream === false) {
                    throw new RuntimeException("Archive entry {$entry['name']} could not be read.");
                }
                try {
                    if (! Storage::disk($entry['disk'])->put($entry['path'], $stream)) {
                        throw new RuntimeException('An application file could not be restored.');
                    }
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
                $restored++;
                if ($progress !== null) {
                    $progress($restored);
                }
                if ($shouldStop !== null && $restored < count($entries) && $shouldStop()) {
                    break;
                }
            }

            return $restored;
        } finally {
            $zip->close();
        }
    }

    private function openArchive(string $archive): ZipArchive
    {
        $zip = new ZipArchive;
        $opened = $zip->open($archive, ZipArchive::CHECKCONS);
        if ($opened !== true) {
            throw new RuntimeException("ZIP integrity check failed with code {$opened}.");
        }

        $password = config('backup.backup.password');
        if (is_string($password) && $password !== '') {
            $zip->setPassword($password);
        }

        return $zip;
    }

    private function downloadArchive(Filesystem $disk, string $path, string $temporaryPath): void
    {
        $source = $disk->readStream($path);
        if (! is_resource($source)) {
            throw new RuntimeException('The backup archive could not be streamed for restore.');
        }
        $destination = fopen($temporaryPath, 'wb');
        if ($destination === false) {
            fclose($source);
            throw new RuntimeException('The backup archive could not be streamed for restore.');
        }
        try {
            stream_copy_to_stream($source, $destination);
        } finally {
            fclose($source);
            fclose($destination);
        }
    }

    /** @return string the archive entry name of the dump */
    private function extractDatabaseDump(ZipArchive $zip, string $dumpPath): string
    {
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = $zip->statIndex($index);
            if (! is_array($entry) || ! str_starts_with($entry['name'], 'db-dumps/') || str_ends_with($entry['name'], '/')) {
                continue;
            }

            $this->copyEntry($zip, $index, $dumpPath);

            return $entry['name'];
        }

        throw new RuntimeException('No database dump was found in the backup archive.');
    }

    /**
     * Streams one archive entry to $destination (or only reads it through when null) and checks its full size
     * was decoded, which also catches entries that cannot be decrypted.
     */
    private function copyEntry(ZipArchive $zip, int $index, ?string $destination): void
    {
        $entry = $zip->statIndex($index);
        $name = is_array($entry) ? $entry['name'] : (string) $index;
        $source = $zip->getStreamIndex($index);
        if ($source === false) {
            throw new RuntimeException("Archive entry {$name} could not be read.");
        }
        $target = $destination === null ? null : fopen($destination, 'wb');
        if ($target === false) {
            fclose($source);
            throw new RuntimeException('A restore file could not be staged.');
        }

        try {
            $copied = 0;
            while (! feof($source)) {
                $chunk = fread($source, 1024 * 1024);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $copied += strlen($chunk);
                if ($target !== null && fwrite($target, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException('A restore file could not be staged.');
                }
            }
            if (! is_array($entry) || $copied !== $entry['size']) {
                throw new RuntimeException("Archive entry {$name} could not be read.");
            }
        } finally {
            fclose($source);
            if ($target !== null) {
                fclose($target);
                chmod((string) $destination, 0600);
            }
        }
    }

    /** @return list<array{index:int,name:string,disk:string,path:string}> */
    private function applicationFileEntries(ZipArchive $zip): array
    {
        $markers = ['storage/app/private/' => 'local', 'storage/app/public/' => 'public'];
        $files = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = $zip->statIndex($index);
            if (! is_array($entry) || str_ends_with($entry['name'], '/')) {
                continue;
            }
            $marker = null;
            $markerPosition = PHP_INT_MAX;
            foreach (array_keys($markers) as $candidate) {
                $position = strpos($entry['name'], $candidate);
                if ($position !== false && $position < $markerPosition) {
                    $marker = $candidate;
                    $markerPosition = $position;
                }
            }
            if ($marker === null) {
                continue;
            }
            $relative = substr($entry['name'], $markerPosition + strlen($marker));
            if ($relative === '' || str_contains($relative, chr(0)) || str_contains($relative, '\\') || in_array('..', explode('/', $relative), true)) {
                continue;
            }
            $files[] = ['index' => $index, 'name' => $entry['name'], 'disk' => $markers[$marker], 'path' => $relative];
        }

        return $files;
    }

    private function restoreDatabaseFrom(string $dumpPath): void
    {
        $connectionName = (string) config('database.default');
        $connection = (array) config("database.connections.{$connectionName}");
        $driver = (string) ($connection['driver'] ?? '');

        match ($driver) {
            'sqlite' => $this->restoreSqlite($connectionName, $connection, $dumpPath),
            'mysql', 'mariadb' => $this->restoreMysql($connection, $dumpPath),
            default => throw new RuntimeException("Restoring the '{$driver}' driver is not supported."),
        };
    }

    /** @param array<string,mixed> $connection */
    private function restoreSqlite(string $connectionName, array $connection, string $dumpPath): void
    {
        $database = (string) ($connection['database'] ?? '');
        // PDO::exec() needs the whole script as one string, so the dump file is read only at execution time.
        $sql = File::get($dumpPath);

        if ($database === '' || $database === ':memory:') {
            $pdo = DB::connection($connectionName)->getPdo();
            $pdo->exec('PRAGMA foreign_keys = OFF;');
            $pdo->exec($sql);

            return;
        }

        File::ensureDirectoryExists(dirname($database));
        $stagedDatabase = tempnam(dirname($database), '.restore-');
        if ($stagedDatabase === false) {
            throw new RuntimeException('A temporary SQLite database could not be created.');
        }

        try {
            $pdo = new PDO('sqlite:'.$stagedDatabase);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->exec('PRAGMA foreign_keys = OFF;');
            $pdo->exec($sql);
            if ($pdo->inTransaction()) {
                throw new RuntimeException('The SQLite dump left a transaction open.');
            }
            $integrity = $pdo->query('PRAGMA integrity_check');
            if ($integrity === false || $integrity->fetchColumn() !== 'ok') {
                throw new RuntimeException('The restored SQLite database failed its integrity check.');
            }
            $tables = $pdo->query("SELECT count(*) FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'");
            if ($tables === false || (int) $tables->fetchColumn() === 0) {
                throw new RuntimeException('The SQLite dump did not restore any tables.');
            }
            $integrity = null;
            $tables = null;
            $pdo = null;
            if (is_file($stagedDatabase.'-wal') || is_file($stagedDatabase.'-journal')) {
                throw new RuntimeException('The restored SQLite database still has active journal files.');
            }

            if (is_file($database)) {
                $permissions = fileperms($database);
                if ($permissions === false || ! chmod($stagedDatabase, $permissions & 0777)) {
                    throw new RuntimeException('The restored SQLite database permissions could not be set.');
                }
            }

            DB::purge($connectionName);
            if (is_file($database.'-wal') || is_file($database.'-journal')) {
                throw new RuntimeException('The SQLite database has active journal files. Stop other processes before restoring.');
            }
            if (! rename($stagedDatabase, $database)) {
                throw new RuntimeException('The restored SQLite database could not replace the current database.');
            }
        } finally {
            $integrity = null;
            $tables = null;
            $pdo = null;
            foreach (['-wal', '-shm', '-journal'] as $suffix) {
                if (is_file($stagedDatabase.$suffix)) {
                    unlink($stagedDatabase.$suffix);
                }
            }
            if (is_file($stagedDatabase)) {
                unlink($stagedDatabase);
            }
        }
    }

    /** @param array<string,mixed> $connection */
    private function restoreMysql(array $connection, string $dumpPath): void
    {
        $command = [
            'mysql',
            '--host='.(string) ($connection['host'] ?? '127.0.0.1'),
            '--port='.(string) ($connection['port'] ?? '3306'),
            '--user='.(string) ($connection['username'] ?? 'root'),
            (string) $connection['database'],
        ];

        $password = (string) ($connection['password'] ?? '');

        $dump = fopen($dumpPath, 'rb');
        if ($dump === false) {
            throw new RuntimeException('The database dump could not be opened for restore.');
        }

        try {
            $result = Process::env($password !== '' ? ['MYSQL_PWD' => $password] : [])
                ->forever()
                ->input($dump)
                ->run($command);
        } finally {
            fclose($dump);
        }

        if ($result->failed()) {
            throw new RuntimeException('The mysql client failed to restore the dump: '.$result->errorOutput());
        }
    }
}
