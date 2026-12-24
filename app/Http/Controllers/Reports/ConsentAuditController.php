<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunConsentAuditReport;
use App\Http\Requests\DateRangeReportRequest;
use Illuminate\Foundation\Http\FormRequest;

class ConsentAuditController extends StandardReportController
{
    protected string $report = RunConsentAuditReport::class;

    protected string $request = DateRangeReportRequest::class;

    protected string $view = 'reports.consent-audit';

    protected function formValues(?FormRequest $request): array
    {
        return $this->dateRangeValues($request);
    }
}
