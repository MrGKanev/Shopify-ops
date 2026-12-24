<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunReturnRmaReport;
use App\Http\Requests\DateRangeReportRequest;
use App\Models\Store;
use Illuminate\Foundation\Http\FormRequest;

class ReturnRmaController extends StandardReportController
{
    protected string $report = RunReturnRmaReport::class;

    protected string $request = DateRangeReportRequest::class;

    protected string $view = 'reports.return-rma';

    protected function formValues(?FormRequest $request): array
    {
        return $this->dateRangeValues($request);
    }

    protected function arguments(FormRequest $request, array $values, Store $store): array
    {
        return [$values['startDate'], $values['endDate'], $store->returnExceptionPolicy()];
    }
}
