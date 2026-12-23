<?php

namespace App\Console\Commands;

use App\Application\Operations\DetectOperationalAnomalies as AnomalyDetector;
use App\Models\Store;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('operations:detect-anomalies')]
#[Description('Detect unusual operational activity and create triage issues.')]
class DetectOperationalAnomalies extends Command
{
    public function handle(AnomalyDetector $detector): int
    {
        $detected = 0;
        $failures = 0;

        Store::query()
            ->select(['id', 'shopify_store', 'shopify_access_token', 'shopify_client_id', 'shopify_client_secret', 'shipstation_api_key', 'shipstation_api_secret'])
            ->chunkById(100, function ($stores) use ($detector, &$detected, &$failures): void {
                foreach ($stores as $store) {
                    try {
                        $detected += $detector->handle($store);
                    } catch (Throwable $exception) {
                        $failures++;
                        report($exception);
                    }
                }
            });

        $this->info("Detected {$detected} operational anomaly signal(s).".($failures > 0 ? " {$failures} store scan(s) failed." : ''));

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }
}
