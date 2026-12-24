<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunCountryMismatchReport;
use App\Http\Requests\DateRangeReportRequest;
use Illuminate\Foundation\Http\FormRequest;

class CountryMismatchController extends StandardReportController
{
    protected string $report = RunCountryMismatchReport::class;

    protected string $request = DateRangeReportRequest::class;

    protected string $view = 'reports.country-mismatch';

    protected function formValues(?FormRequest $request): array
    {
        return $this->dateRangeValues($request);
    }
}
