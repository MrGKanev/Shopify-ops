<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunDisputeReport;
use App\Models\Store;
use Illuminate\Foundation\Http\FormRequest;

class DisputeController extends StandardReportController
{
    protected string $report = RunDisputeReport::class;

    protected string $view = 'reports.disputes';

    protected function arguments(FormRequest $request, array $values, Store $store): array
    {
        return [now()->getTimestamp()];
    }
}
