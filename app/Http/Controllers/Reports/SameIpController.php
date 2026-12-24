<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunSameIpReport;
use App\Http\Requests\DateRangeReportRequest;
use Illuminate\Foundation\Http\FormRequest;

class SameIpController extends StandardReportController
{
    protected string $report = RunSameIpReport::class;

    protected string $request = DateRangeReportRequest::class;

    protected string $view = 'reports.same-ip';

    protected function formValues(?FormRequest $request): array
    {
        return $this->dateRangeValues($request);
    }
}
