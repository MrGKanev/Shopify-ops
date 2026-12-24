<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunDuplicateOrderReport;
use App\Http\Requests\DateRangeReportRequest;
use Illuminate\Foundation\Http\FormRequest;

class DuplicateOrderController extends StandardReportController
{
    protected string $report = RunDuplicateOrderReport::class;

    protected string $request = DateRangeReportRequest::class;

    protected string $view = 'reports.duplicate-orders';

    protected function formValues(?FormRequest $request): array
    {
        return $this->dateRangeValues($request);
    }
}
