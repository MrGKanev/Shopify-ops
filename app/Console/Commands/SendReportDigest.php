<?php

namespace App\Console\Commands;

use App\Application\Notifications\ReportDigestOutbox;
use App\Models\ReportDigestDelivery;
use App\Models\ReportDigestExecution;
use App\Models\Store;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('reports:email-digest {--recover : Dispatch unfinished digest work} {--status : Show digest outbox status} {--force : Queue the digest of every store now instead of only stores whose local time is the send hour}')]
#[Description('Queue daily report email digests and recover unfinished work')]
class SendReportDigest extends Command
{
    /** Local hour (in the shop timezone) at which a store's daily digest is queued; the command runs hourly. */
    public const SEND_HOUR = 8;

    public function handle(ReportDigestOutbox $outbox): int
    {
        if ($this->option('status')) {
            $this->table(['Store', 'Day', 'Delivery ID', 'Status'], ReportDigestDelivery::query()
                ->with('execution')->whereIn('status', ['pending', 'sending', 'ambiguous'])->latest('id')->limit(50)->get()
                ->map(fn (ReportDigestDelivery $delivery): array => [$delivery->execution?->store_id, $delivery->execution?->day, $delivery->id, $delivery->status]));
            $this->line('Pending preparations: '.ReportDigestExecution::query()->where('status', 'pending')->count());

            return self::SUCCESS;
        }
        if ($this->option('recover')) {
            $outbox->recover();

            return self::SUCCESS;
        }

        $force = (bool) $this->option('force');
        Store::query()->whereNotNull('email_rules')->eachById(function (Store $store) use ($outbox, $force): void {
            $shopNow = CarbonImmutable::now($store->shopTimezone());
            if (! $force && $shopNow->hour !== self::SEND_HOUR) {
                return;
            }

            $dayStart = $shopNow->startOfDay();
            $execution = $outbox->create($store, $dayStart) ?? $outbox->pending($store, $dayStart->toDateString());
            if ($execution !== null) {
                $outbox->dispatch($execution);
            }
        });

        return self::SUCCESS;
    }
}
