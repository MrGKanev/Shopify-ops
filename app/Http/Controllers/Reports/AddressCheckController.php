<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunAddressCheckReport;
use App\Http\Requests\AddressCheckRequest;
use Illuminate\Foundation\Http\FormRequest;

class AddressCheckController extends StandardReportController
{
    protected string $report = RunAddressCheckReport::class;

    protected string $request = AddressCheckRequest::class;

    protected string $view = 'reports.address-check';

    protected function formValues(?FormRequest $request): array
    {
        return [...$this->dateRangeValues($request), 'poBoxOnly' => $request?->boolean('po_box_only') ?? false, 'unfulfilledOnly' => $request?->boolean('unfulfilled_only') ?? false];
    }
}
