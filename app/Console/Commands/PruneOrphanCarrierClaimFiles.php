<?php

namespace App\Console\Commands;

use App\Application\Operations\PruneOrphanCarrierClaimFiles as OrphanFilePruner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('claims:prune-orphan-files {--dry-run : Only count what would be removed} {--force : Delete without a confirmation prompt in production}')]
#[Description('Remove carrier-claim evidence files whose claim or store no longer exists.')]
class PruneOrphanCarrierClaimFiles extends Command
{
    public function handle(OrphanFilePruner $pruner): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun && $this->laravel->isProduction() && ! $this->option('force')
            && ! $this->confirm('This permanently deletes carrier-claim files that no claim references. Continue?')) {
            $this->warn('Nothing was removed.');

            return self::FAILURE;
        }
        $counts = $pruner->handle($dryRun);

        $this->table(['Data', $dryRun ? 'Would remove' : 'Removed'], [
            ['Orphan claim directories', $counts['directories']],
            ['Orphan files', $counts['files']],
        ]);

        return self::SUCCESS;
    }
}
