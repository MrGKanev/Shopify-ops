<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunTagAuditReport;
use App\Http\Requests\DateRangeReportRequest;
use App\Models\Store;
use Illuminate\Foundation\Http\FormRequest;

class TagAuditController extends StandardReportController
{
    protected string $report = RunTagAuditReport::class;

    protected string $request = DateRangeReportRequest::class;

    protected string $view = 'reports.tag-audit';

    protected function formValues(?FormRequest $request): array
    {
        return $this->dateRangeValues($request, 90);
    }

    protected function arguments(FormRequest $request, array $values, Store $store): array
    {
        return [$values['startDate'], $values['endDate'], now()->subDays(90)->toDateString()];
    }
}
