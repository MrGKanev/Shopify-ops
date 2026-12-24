<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunInventoryAgingReport;
use App\Http\Requests\DateRangeReportRequest;
use Illuminate\Foundation\Http\FormRequest;

class InventoryAgingController extends StandardReportController
{
    protected string $report = RunInventoryAgingReport::class;

    protected string $request = DateRangeReportRequest::class;

    protected string $view = 'reports.inventory-aging';

    protected function formValues(?FormRequest $request): array
    {
        return $this->dateRangeValues($request);
    }
}
