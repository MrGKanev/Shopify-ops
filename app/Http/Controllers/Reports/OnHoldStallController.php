<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunOnHoldStallReport;
use App\Http\Controllers\Concerns\ExportsReportCsv;
use App\Http\Requests\DateRangeReportRequest;
use Illuminate\Foundation\Http\FormRequest;

class OnHoldStallController extends StandardReportController
{
    use ExportsReportCsv;

    protected string $report = RunOnHoldStallReport::class;

    protected string $request = DateRangeReportRequest::class;

    protected string $view = 'reports.on-hold-stall';

    protected function formValues(?FormRequest $request): array
    {
        return $this->dateRangeValues($request, 90);
    }

    protected function exportsOperationalFields(): bool
    {
        return true;
    }

    protected function csvHeaders(): array
    {
        return ['Order', 'Placed', 'Days waiting', 'Hold reason', 'Notes', 'Email', 'Total', 'Financial status', 'Fulfillment status'];
    }

    protected function csvRow(array $row): array
    {
        return [$row['order_number'], $row['created_at'], $row['days_waiting'], $row['hold_reason'], $row['hold_notes'], $row['email'], $row['total'], $row['financial'], $row['fulfillment']];
    }

    protected function csvFilenamePrefix(): string
    {
        return 'on-hold-stalls';
    }
}
