<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunInventoryForecastReport;
use Illuminate\Foundation\Http\FormRequest;

class InventoryForecastController extends StandardReportController
{
    protected string $report = RunInventoryForecastReport::class;

    protected string $view = 'reports.inventory-forecast';

    /** The forecast always covers the last 30 days of sales; the form has no fields. */
    protected function formValues(?FormRequest $request): array
    {
        return $this->dateRangeValues(null);
    }
}
