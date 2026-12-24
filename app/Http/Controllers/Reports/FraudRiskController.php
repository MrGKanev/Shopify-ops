<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunFraudRiskReport;
use App\Http\Requests\DateRangeReportRequest;
use Illuminate\Foundation\Http\FormRequest;

class FraudRiskController extends StandardReportController
{
    protected string $report = RunFraudRiskReport::class;

    protected string $request = DateRangeReportRequest::class;

    protected string $view = 'reports.fraud-risk';

    protected function formValues(?FormRequest $request): array
    {
        return $this->dateRangeValues($request);
    }
}
