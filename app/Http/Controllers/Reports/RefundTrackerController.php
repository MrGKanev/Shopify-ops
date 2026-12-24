<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunRefundTrackerReport;
use App\Http\Requests\DateRangeReportRequest;
use App\Models\Store;
use Illuminate\Foundation\Http\FormRequest;

class RefundTrackerController extends StandardReportController
{
    protected string $report = RunRefundTrackerReport::class;

    protected string $request = DateRangeReportRequest::class;

    protected string $view = 'reports.refund-tracker';

    protected function formValues(?FormRequest $request): array
    {
        return $this->dateRangeValues($request);
    }

    /** ShipStation is optional (it only adds a cross-check), but half-entered ShipStation credentials block the run. */
    protected function missingCredentials(Store $store): bool
    {
        return $store->missingShopifyCredentials() || $this->hasPartialShipStationCredentials($store);
    }

    protected function storeViewData(?Store $store): array
    {
        return [
            'shopifyConfigurationError' => $store?->missingShopifyCredentials() ?? false,
            'shipStationConfigurationWarning' => $store !== null && $this->hasPartialShipStationCredentials($store),
        ];
    }

    private function hasPartialShipStationCredentials(Store $store): bool
    {
        return (trim((string) $store->shipstation_api_key) === '') !== (trim((string) $store->shipstation_api_secret) === '');
    }
}
