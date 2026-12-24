<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunEmailCheckReport;
use App\Http\Requests\DateRangeReportRequest;
use Illuminate\Foundation\Http\FormRequest;

class EmailCheckController extends StandardReportController
{
    protected string $report = RunEmailCheckReport::class;

    protected string $request = DateRangeReportRequest::class;

    protected string $view = 'reports.email-check';

    protected function formValues(?FormRequest $request): array
    {
        return $this->dateRangeValues($request);
    }
}
