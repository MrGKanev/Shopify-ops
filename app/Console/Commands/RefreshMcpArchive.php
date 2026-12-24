<?php

namespace App\Console\Commands;

use App\Application\Operations\McpArchiveRefreshProfile;
use App\Application\Operations\PruneMcpArchive;
use App\Application\Operations\RefreshMcpArchiveProfile;
use App\Integrations\Mcp\ArchiveCatalogSearch;
use App\Models\McpCatalogObservation;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use InvalidArgumentException;

class RefreshMcpArchive extends Command implements Isolatable
{
    protected $signature = 'mcp:refresh-archive {--backfill= : Restart one configured profile by its zero-based index} {--status : Show refresh status without calling providers} {--prune : Remove expired archive records} {--force : Prune without a confirmation prompt in production} {--preview-retention : Count expired records without deleting them} {--reindex : Index existing catalog variants}';

    protected $description = 'Refresh approved read-only MCP archive profiles and manage local retention';

    public function handle(RefreshMcpArchiveProfile $refresher, ArchiveCatalogSearch $catalog, PruneMcpArchive $retention): int
    {
        if ($this->option('reindex')) {
            McpCatalogObservation::query()->lazyById()->each($catalog->indexVariants(...));

            return self::SUCCESS;
        }
        if ($this->option('prune') || $this->option('preview-retention')) {
            return $this->applyRetention($retention, preview: (bool) $this->option('preview-retention'));
        }

        $profiles = config('mcp-archive.refresh_profiles');
        if (! is_array($profiles) || ! array_is_list($profiles)) {
            $this->error('MCP archive refresh profiles must be a JSON list.');

            return self::INVALID;
        }

        $backfill = $this->option('backfill');
        if ($backfill !== null && (! ctype_digit((string) $backfill) || ! isset($profiles[(int) $backfill]) || $this->option('status'))) {
            $this->error('Select a configured profile index for backfill.');

            return self::INVALID;
        }

        $failed = false;
        foreach ($profiles as $index => $configured) {
            if ($backfill !== null && (int) $backfill !== $index) {
                continue;
            }
            $profile = McpArchiveRefreshProfile::fromConfig($configured);
            if ($profile === null) {
                $this->error('Invalid MCP archive refresh profile.');
                $failed = true;

                continue;
            }

            $connection = $refresher->authorizedConnection($profile);
            if ($connection === null) {
                $this->error("MCP connection {$profile->connectionId} is unavailable for this refresh.");
                $failed = true;

                continue;
            }

            if ($this->option('status')) {
                $this->line("{$profile->connectionId} {$profile->tool}: ".json_encode($refresher->status($connection, $profile), JSON_THROW_ON_ERROR));

                continue;
            }

            $status = $refresher->handle($connection, $profile, backfill: $backfill !== null);
            if ($status === null) {
                continue;
            }
            $failed = $failed || $status === 'failed';
            $this->line("{$profile->connectionId} {$profile->tool}: {$status}");
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function applyRetention(PruneMcpArchive $retention, bool $preview): int
    {
        try {
            if (! $preview) {
                if ($this->laravel->isProduction() && ! $this->option('force')
                    && ! $this->confirm('This permanently deletes expired MCP archive records. Continue?')) {
                    $this->warn('Nothing was removed.');

                    return self::FAILURE;
                }
                $retention->prune();

                return self::SUCCESS;
            }

            $counts = $retention->preview();
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }

        if ($counts['cascaded_catalog_transitions'] !== null) {
            $this->line("mcp_catalog_transitions: {$counts['cascaded_catalog_transitions']} additionally eligible through catalog observation deletion");
        }
        foreach ($counts['tables'] as $table => $count) {
            $this->line($count === null ? "{$table}: no separate expiry configured" : "{$table}: {$count} directly eligible");
        }

        return self::SUCCESS;
    }
}
