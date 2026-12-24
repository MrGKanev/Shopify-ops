<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunFinancialExceptionsReport;
use App\Http\Requests\FinancialExceptionsRequest;
use App\Models\Store;
use Illuminate\Foundation\Http\FormRequest;

class FinancialExceptionsController extends StandardReportController
{
    protected string $report = RunFinancialExceptionsReport::class;

    protected string $request = FinancialExceptionsRequest::class;

    protected string $view = 'reports.financial-exceptions';

    protected function arguments(FormRequest $request, array $values, Store $store): array
    {
        return [$request->validated()];
    }
}
