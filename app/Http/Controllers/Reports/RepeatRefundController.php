<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunRepeatRefundReport;
use App\Http\Requests\RepeatRefundRequest;
use Illuminate\Foundation\Http\FormRequest;

class RepeatRefundController extends StandardReportController
{
    protected string $report = RunRepeatRefundReport::class;

    protected string $request = RepeatRefundRequest::class;

    protected string $view = 'reports.repeat-refunds';

    protected function formValues(?FormRequest $request): array
    {
        return [...$this->dateRangeValues($request, 90), 'minimum' => $request === null ? 2 : (int) $request->validated('minimum')];
    }
}
