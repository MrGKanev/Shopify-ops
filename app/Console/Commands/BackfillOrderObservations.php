<?php

namespace App\Console\Commands;

use App\Application\Orders\RecordOrderObservation;
use App\Models\WebhookEvent;
use Illuminate\Console\Command;

class BackfillOrderObservations extends Command
{
    protected $signature = 'ops:backfill-order-observations';

    protected $description = 'Build local order history from retained Shopify webhook payloads';

    public function handle(RecordOrderObservation $observations): int
    {
        $created = 0;
        foreach (WebhookEvent::query()->whereNull('payload_pruned_at')->where('topic', 'like', 'orders/%')->lazyById() as $event) {
            if ($observations->webhook($event)?->wasRecentlyCreated) {
                $created++;
            }
        }

        $this->info("Saved {$created} order observations.");

        return self::SUCCESS;
    }
}
