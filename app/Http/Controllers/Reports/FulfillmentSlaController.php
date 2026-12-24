<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunFulfillmentSlaReport;
use App\Http\Controllers\Concerns\ExportsReportCsv;
use App\Http\Requests\DateRangeDaysThresholdRequest;
use Illuminate\Foundation\Http\FormRequest;

class FulfillmentSlaController extends StandardReportController
{
    use ExportsReportCsv;

    protected string $report = RunFulfillmentSlaReport::class;

    protected string $request = DateRangeDaysThresholdRequest::class;

    protected string $view = 'reports.fulfillment-sla';

    protected function formValues(?FormRequest $request): array
    {
        return [...$this->dateRangeValues($request), 'threshold' => $request === null ? 3 : (int) $request->validated('threshold')];
    }

    protected function csvHeaders(): array
    {
        return ['Order', 'Placed', 'First fulfillment', 'Days', 'Method', 'Region', 'Order type', 'Email', 'Total', 'Financial status', 'Fulfillment status'];
    }

    protected function csvRow(array $row): array
    {
        return [$row['order_number'], $row['created_at'], $row['fulfilled_at'], $row['days'], $row['method'], $row['region'], $row['order_type'], $row['email'], $row['total'], $row['financial'], $row['fulfillment']];
    }
}
