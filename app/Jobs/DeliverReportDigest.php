<?php

namespace App\Jobs;

use App\Application\Notifications\ReportNotifier;
use App\Models\ReportDigestDelivery;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class DeliverReportDigest implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public int $deliveryId)
    {
        $this->onQueue('notifications');
    }

    public function handle(ReportNotifier $notifier): void
    {
        $delivery = ReportDigestDelivery::query()->with('execution.store')->find($this->deliveryId);
        $store = $delivery?->execution?->store;
        if ($delivery === null || $store === null || ReportDigestDelivery::query()->whereKey($this->deliveryId)
            ->where('status', 'pending')->update(['status' => 'sending', 'started_at' => now()]) !== 1) {
            return;
        }

        try {
            $processed = $notifier->deliverDigest($store, $delivery->recipient, $delivery->sections);
        } catch (Throwable $exception) {
            ReportDigestDelivery::query()->whereKey($this->deliveryId)->where('status', 'sending')->update(['status' => 'ambiguous']);

            throw $exception;
        }

        ReportDigestDelivery::query()->whereKey($this->deliveryId)->where('status', 'sending')->update(['status' => $processed ? 'processed' : 'skipped']);
    }
}
