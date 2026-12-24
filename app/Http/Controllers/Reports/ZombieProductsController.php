<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunZombieProductsReport;

class ZombieProductsController extends StandardReportController
{
    protected string $report = RunZombieProductsReport::class;

    protected string $view = 'reports.zombie-products';
}
