<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunHighValueNoPhoneReport;
use App\Http\Requests\HighValueNoPhoneRequest;
use Illuminate\Foundation\Http\FormRequest;

class HighValueNoPhoneController extends StandardReportController
{
    protected string $report = RunHighValueNoPhoneReport::class;

    protected string $request = HighValueNoPhoneRequest::class;

    protected string $view = 'reports.high-value-no-phone';

    protected function formValues(?FormRequest $request): array
    {
        if ($request === null) {
            return [...$this->dateRangeValues(null), 'minimum' => 200, 'currency' => 'USD'];
        }
        $currency = $request->validated('currency');

        return [...$this->dateRangeValues($request), 'minimum' => (float) $request->validated('minimum'), 'currency' => $currency === null ? null : (string) $currency];
    }
}
