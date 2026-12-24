<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunSkuDuplicatesReport;

class SkuDuplicatesController extends StandardReportController
{
    protected string $report = RunSkuDuplicatesReport::class;

    protected string $view = 'reports.sku-duplicates';
}
