# Operations

## Queues and scheduled tasks

Queued audits require a worker. For a simple non-Horizon environment:

```bash
php artisan queue:work
```

Production uses Redis and Horizon:

```bash
php artisan horizon
```

The scheduler runs health checks and heartbeats, backup jobs, activity-log cleanup, Horizon snapshots, and the daily email digest. Run it locally with:

```bash
php artisan schedule:work
```

Production needs one cron entry:

```cron
* * * * * cd /path/to/shopify-ops && php artisan schedule:run >> /dev/null 2>&1
```

Current scheduled work includes:

- Health checks and worker/scheduler heartbeats every minute
- Database backup daily at 01:15
- Full backup weekly on Sunday at 01:45
- Backup monitoring hourly and cleanup daily
- Activity-log cleanup and health-history pruning daily
- Email report digest daily at 08:00 shop time (the command runs hourly and picks stores whose local time is 08:xx; `--force` sends outside that hour), with outbox recovery every five minutes
- ShipStation subscription reconciliation and missed-shipment catch-up every 15 minutes, only for stores with monitoring explicitly enabled
- Horizon metrics snapshot every five minutes when Redis queues are active

Times use `APP_TIMEZONE`.

### Daily report digest recovery

The digest command records the store, shop-local day, report run, and sections before dispatch. Recovery via `php artisan reports:email-digest --recover` also handles previous days. Queue submission can be repeated after ten minutes if the recipient job has not started. Each job claims its recipient record before handing mail to the transport. A second queued copy cannot send after the first has claimed it.

Use `php artisan reports:email-digest --status` to see pending preparations and outstanding or ambiguous recipient jobs. For an ambiguous delivery, check the mail provider's logs before deciding whether a manual follow-up is necessary. A transport exception or an interrupted send can leave the outcome unknown. Recovery leaves those deliveries for review. A processed job means the mail channel returned without an error. It does not confirm inbox delivery. Exactly-once delivery requires mail-provider idempotency.

A day with no matching recipients can be run again. A completed operational snapshot is reused while preparing that day's digest. Existing daily markers suppress duplicate sends for work created before the outbox migration. Old queued digest jobs still run through their original path.

## Health, logs, and backups

| Endpoint/page | Purpose |
| --- | --- |
| `/up` | Basic Laravel process health |
| `/ready` | Database, cache, queue, worker, and scheduler readiness |
| `/status` | Application status response |
| `/metrics` | Prometheus metrics; requires `METRICS_SCRAPE_TOKEN` |
| `/admin/health` | Administrator health dashboard |
| `/admin/horizon` | Administrator Redis queue dashboard |
| `/admin/pulse` | Administrator performance dashboard when enabled |

Useful operational commands:

```bash
php artisan config:show app
php artisan schedule:list
php artisan queue:failed
php artisan backup:list
php artisan backup:run
php artisan backup:monitor
php artisan backup:verify-latest
php artisan backup:restore
```

Backup archives use the disks in `BACKUP_DISKS`; the default local destination is `storage/app/backups`. Administrators can inspect and download available archives from **Settings → Backups**. Store at least one production copy outside the application server.

### Backups {#backups}

From **Settings → Backups**, an administrator can verify an archive and start a
restore by entering its exact filename. The app rechecks its checksum, creates
and verifies a full safety backup, then briefly enters maintenance mode while
restoring. The operation status is stored outside the database under
`storage/app/backup-operations`; reload the page to see the latest status.

The `backup:restore` command is also available in CLI. It restores the latest
archive by default, or a specified path relative to the `backups` disk, and
prompts before replacing the database. It supports SQLite and MySQL/MariaDB
(`mysql` client must be on `PATH` for the latter). Files included in the archive
replace matching paths; files absent from the archive are left in place.

Application logs are written through Laravel's configured log channel. **Settings → Action Log** shows recorded administrative and operator changes; it is not a replacement for exception logs or Sentry.

### Data retention {#data-retention}

Old operational history is removed by `ops:prune-data`, scheduled daily at 03:15 with the defaults below. Orphaned carrier-claim files (`claims:prune-orphan-files`, weekly) and expired MCP archive records (`mcp:refresh-archive --prune`, daily) are pruned on the same basis. In production a manual run of any of these deletes only after confirmation; `--force` skips the prompt (the scheduler passes it), and `--dry-run` / `--preview-retention` never delete.

```bash
php artisan ops:prune-data --dry-run   # show what would be removed
php artisan ops:prune-data             # defaults: 30 / 90 / 90 / 180 days
php artisan ops:prune-data --webhook-days=14 --run-log-days=365
```

| Data | Default | What happens |
| --- | --- | --- |
| Webhook payloads | 30 days | Payload (names, emails, addresses, phones) is cleared; the event row, topic and status stay |
| Login attempts | 90 days | Deleted, except IPs that are still banned |
| Notification deliveries | 90 days | Deleted |
| Run history | 180 days | Deleted |
| Report results | 7 days | Queued report runs and their stored (encrypted) results are deleted |

### Store timezone {#store-timezone}

Report date ranges are calendar days in the shop's own timezone. The timezone is read from Shopify (`shop.ianaTimezone`) by the API health check, which the scheduler runs every minute, and saved on the store. Until it has been recorded, and after the Shopify store domain changes, dates are treated as UTC. Run **Settings → API Health** once after adding a store to record it immediately.

## Development checks {#local-test-build}

Run the exact checks CI runs, as a single command:

```bash
composer ci
```

This chains `composer test`, `composer analyse`,
`vendor/bin/pint --test`, `pnpm install --frozen-lockfile`, `pnpm build`, and
`pnpm audit --audit-level moderate` — the same steps as `.github/workflows/ci.yml`.
Run it before considering a change release-ready; a passing local run is
current evidence, historical test counts in old docs are not.

Individual checks:

```bash
composer test
composer analyse
vendor/bin/pint --test
composer audit-deps
pnpm build
pnpm audit --audit-level moderate
```

`composer test` runs the suite in parallel (`php artisan test --parallel`,
one ParaTest worker per CPU core, as CI does). `composer test:serial` runs it
in a single process, which is easier to read when debugging a failure.

`composer audit-deps` (`composer audit`) is not part of CI or `composer ci`:
advisories for transitive packages can block unrelated changes, so run it
manually before dependency updates and releases.

For a focused test:

```bash
php artisan test --compact tests/Feature/ActiveStoreControllerTest.php
```

CI runs on pushes and pull requests to `master` with PHP 8.6 and Node.js 24. The pnpm version comes from the `packageManager` field in `package.json`. `composer.json` still allows PHP `^8.5`, but only PHP 8.6 is exercised by CI.

## Production deployment

At minimum, production must provide:

- A supported database and persistent application storage
- Redis for cache, queues, Horizon, locks, and health heartbeats
- A long-running Horizon process
- The Laravel scheduler cron entry
- HTTPS with correct `APP_URL`, secure session cookies, and HSTS (set `TRUSTED_PROXIES` only if a reverse proxy/load balancer sits in front of the app)
- Built frontend assets and cached Laravel configuration/routes/views
- A tested off-server backup destination
- A Horizon `supervisor-restore` process on the dedicated `restore` queue connection, with `RESTORE_QUEUE_RETRY_AFTER` above 3600 (default 3660) so a long restore is never handed to a second worker

Run on every deploy, after the new code and dependencies are in place:

```bash
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan horizon:terminate
php artisan schedule-monitor:sync
```

`horizon:terminate` lets workers finish their current job and restart on the new code (your process manager must restart Horizon). `schedule-monitor:sync` registers new or renamed scheduled tasks so the Health page reports them.

These are the production requirements for the current app; use your hosting provider's process manager and deployment workflow to configure them.

## ShipStation monitoring operations

Run migrations before using the new store setting:

```bash
php artisan migrate
```

The existing default queue worker processes subscription management, webhook resources and delayed shipment checks. Jobs retry transient failures three times with backoff. No dedicated worker queue is required.

```bash
php artisan shipstation:catch-up
php artisan queue:failed
```

`shipstation:catch-up` queues only opted-in stores. Successful scans advance a per-store watermark with a 30-minute overlap; missed shipments receive the same deduplicated, delayed checks as webhook shipments. A failed or unconfirmed paginated scan does not advance the watermark. Monitoring scans are bounded to 20 pages and fail visibly if that limit is exceeded. Active synchronization issues are rechecked even when their shipments predate the current scan window.

Disabled stores do not poll external APIs. An explicitly requested disable queues removal of that store's owned subscriptions. Failed removal requires **Retry subscription removal** from the store settings or a queue retry; callback processing remains disabled in the meantime. Protect callback URLs as secrets when configuring proxy/access logs. ShipStation event payloads and callback tokens are encrypted at rest; event rows do not store the complete order/customer resource.
