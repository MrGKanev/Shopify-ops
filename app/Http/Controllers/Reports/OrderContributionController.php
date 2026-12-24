<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunOrderContributionReport;
use App\Http\Requests\OrderContributionRequest;
use App\Models\Store;
use Illuminate\Foundation\Http\FormRequest;

class OrderContributionController extends StandardReportController
{
    protected string $report = RunOrderContributionReport::class;

    protected string $request = OrderContributionRequest::class;

    protected string $view = 'reports.order-contribution';

    protected function formValues(?FormRequest $request): array
    {
        return $this->dateRangeValues($request);
    }

    protected function arguments(FormRequest $request, array $values, Store $store): array
    {
        return [$values['startDate'], $values['endDate'], $request->validated('after')];
    }
}
