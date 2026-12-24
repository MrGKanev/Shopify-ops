<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunCarrierPerformanceReport;
use App\Http\Requests\DateRangeReportRequest;
use Illuminate\Foundation\Http\FormRequest;

class CarrierPerformanceController extends StandardReportController
{
    protected string $report = RunCarrierPerformanceReport::class;

    protected string $request = DateRangeReportRequest::class;

    protected string $view = 'reports.carrier-performance';

    protected function formValues(?FormRequest $request): array
    {
        return $this->dateRangeValues($request);
    }
}
