<?php

/**
 * PHPUnit bootstrap.
 *
 * A ParaTest worker (`php artisan test --parallel`) gets its own storage directory and temporary directory, so
 * files the application writes outside a faked disk (restore operations in storage/app/backup-operations,
 * restore workspaces in the system temporary directory) cannot collide with another worker's test.
 */

require __DIR__.'/../vendor/autoload.php';

$parallelTestToken = getenv('TEST_TOKEN');

if (is_string($parallelTestToken) && $parallelTestToken !== '') {
    $workerRoot = dirname(__DIR__).'/storage/framework/testing/parallel/'.preg_replace('/[^A-Za-z0-9_-]/', '', $parallelTestToken);

    foreach (['app/private', 'app/public', 'framework/cache/data', 'framework/sessions', 'framework/views', 'framework/testing', 'logs', 'tmp'] as $directory) {
        if (! is_dir($workerRoot.'/'.$directory)) {
            mkdir($workerRoot.'/'.$directory, 0755, true);
        }
    }

    $_ENV['LARAVEL_STORAGE_PATH'] = $workerRoot;
    putenv('TMPDIR='.$workerRoot.'/tmp');
}
