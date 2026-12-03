<?php

namespace App\Application\Reports;

use App\Application\Operations\SyncAuthorizationExposureIssues;
use App\Domain\Reports\AuthorizationExposureAnalyzer;
use App\Integrations\Shopify\Contracts\ShopifyPayments;
use App\Models\Store;
use Carbon\CarbonImmutable;

class RunAuthorizationExposureReport
{
    public const MAX_WARNING_DAYS = 30;

    public function __construct(private readonly ShopifyPayments $shopify, private readonly AuthorizationExposureAnalyzer $analyzer, private readonly SyncAuthorizationExposureIssues $issues) {}

    /**
     * Read-only towards Shopify: nothing is captured, cancelled or held.
     *
     * @return ReportResult<array<string, mixed>>
     */
    public function handle(Store $store, int $warningDays): ReportResult
    {
        $candidates = $this->shopify->authorizationExposureCandidates($store);
        $checkedAt = CarbonImmutable::now($store->shopTimezone());
        $analysis = $this->analyzer->analyze($candidates['orders'], $checkedAt, $warningDays, $candidates['terms_available']);
        $widest = $this->analyzer->analyze($candidates['orders'], $checkedAt, self::MAX_WARNING_DAYS, $candidates['terms_available']);
        $this->issues->handle($store, $analysis['rows'], ! $candidates['truncated'], $widest['rows']);

        return new ReportResult(rows: $analysis['rows'], scanned: count($candidates['orders']), pages: $candidates['pages'], truncated: $candidates['truncated'], params: ['days' => $warningDays], meta: ['covered' => $analysis['covered'], 'excluded' => $analysis['excluded'], 'totals' => $analysis['totals'], 'termsAvailable' => $candidates['terms_available'], 'checkedAt' => $checkedAt->toIso8601String()]);
    }
}
