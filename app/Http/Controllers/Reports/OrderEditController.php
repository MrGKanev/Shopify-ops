<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunOrderEditReport;
use App\Http\Requests\DateRangeReportRequest;
use Illuminate\Foundation\Http\FormRequest;

class OrderEditController extends StandardReportController
{
    protected string $report = RunOrderEditReport::class;

    protected string $request = DateRangeReportRequest::class;

    protected string $view = 'reports.order-edits';

    protected function formValues(?FormRequest $request): array
    {
        return $this->dateRangeValues($request);
    }
}
