<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunInventoryOversellReport;
use App\Models\Store;

class InventoryOversellController extends StandardReportController
{
    protected string $report = RunInventoryOversellReport::class;

    protected string $view = 'reports.inventory-oversell';

    protected function storeViewData(?Store $store): array
    {
        return [
            'shopifyConfigurationError' => $store?->missingShopifyCredentials() ?? false,
            'shipStationConfigurationError' => $store?->missingShipStationCredentials() ?? false,
        ];
    }
}
