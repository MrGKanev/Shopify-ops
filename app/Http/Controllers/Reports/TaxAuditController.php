<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunTaxAuditReport;
use App\Http\Requests\TaxAuditRequest;
use App\Models\Store;
use Illuminate\Foundation\Http\FormRequest;

class TaxAuditController extends StandardReportController
{
    protected string $report = RunTaxAuditReport::class;

    protected string $request = TaxAuditRequest::class;

    protected string $view = 'reports.tax-audit';

    protected function formValues(?FormRequest $request): array
    {
        return [...$this->dateRangeValues($request), 'minimum' => $request === null ? 5 : $request->validated('minimum')];
    }

    protected function arguments(FormRequest $request, array $values, Store $store): array
    {
        return [$values['startDate'], $values['endDate'], (float) $values['minimum']];
    }
}
