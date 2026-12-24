<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunProductCompletenessReport;

class ProductCompletenessController extends StandardReportController
{
    protected string $report = RunProductCompletenessReport::class;

    protected string $view = 'reports.product-completeness';
}
