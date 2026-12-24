<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunCustomerLtvReport;
use App\Http\Requests\DateRangeReportRequest;
use Illuminate\Foundation\Http\FormRequest;

class CustomerLtvController extends StandardReportController
{
    protected string $report = RunCustomerLtvReport::class;

    protected string $request = DateRangeReportRequest::class;

    protected string $view = 'reports.customer-ltv';

    protected function formValues(?FormRequest $request): array
    {
        return $request === null ? ['startDate' => now()->subYear()->toDateString(), 'endDate' => now()->toDateString()] : $this->dateRangeValues($request);
    }
}
