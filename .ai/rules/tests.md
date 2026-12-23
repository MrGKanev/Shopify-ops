---
paths:
  - 'tests/**'
  - 'phpunit.xml'
---

# Tests

## The suite runs in parallel
`composer test` and CI run `php artisan test --parallel` (ParaTest); `composer test:serial` is the single-process fallback. A test must pass in both. tests/bootstrap.php gives each ParaTest worker its own storage path (storage/framework/testing/parallel/{token}) and TMPDIR, so files the app writes under storage_path() or sys_get_temp_dir() cannot collide between workers. Use storage_path()/Storage::fake()/sys_get_temp_dir() for test files, never a hard-coded storage/ or /tmp path.

## Config and routes are cached across tests
Tests\TestCase uses WithCachedConfig and WithCachedRoutes: config files and routes are loaded once per process. A test that needs a different setting sets it with config([...]) inside the test; changing an env var (putenv) does not reload config. To test env handling of a config file, require the file directly (see BackupOperationsTest).
