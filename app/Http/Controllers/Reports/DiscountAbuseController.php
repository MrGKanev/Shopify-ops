<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunDiscountAbuseReport;
use App\Http\Requests\DiscountAbuseRequest;
use Illuminate\Foundation\Http\FormRequest;

class DiscountAbuseController extends StandardReportController
{
    protected string $report = RunDiscountAbuseReport::class;

    protected string $request = DiscountAbuseRequest::class;

    protected string $view = 'reports.discount-abuse';

    protected function formValues(?FormRequest $request): array
    {
        return [...$this->dateRangeValues($request), 'minimumEmails' => $request === null ? 3 : (int) $request->validated('minimum_emails')];
    }
}
