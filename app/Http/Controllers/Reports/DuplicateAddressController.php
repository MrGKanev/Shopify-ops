<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunDuplicateAddressReport;
use App\Http\Requests\DateRangeReportRequest;
use Illuminate\Foundation\Http\FormRequest;

class DuplicateAddressController extends StandardReportController
{
    protected string $report = RunDuplicateAddressReport::class;

    protected string $request = DateRangeReportRequest::class;

    protected string $view = 'reports.duplicate-addresses';

    protected function formValues(?FormRequest $request): array
    {
        return $this->dateRangeValues($request);
    }
}
