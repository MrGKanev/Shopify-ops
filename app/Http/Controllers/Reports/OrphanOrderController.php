<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunOrphanOrderReport;
use App\Http\Controllers\Concerns\ExportsReportCsv;
use App\Http\Requests\DateRangeReportRequest;
use Illuminate\Foundation\Http\FormRequest;

class OrphanOrderController extends StandardReportController
{
    use ExportsReportCsv;

    protected string $report = RunOrphanOrderReport::class;

    protected string $request = DateRangeReportRequest::class;

    protected string $view = 'reports.orphan-orders';

    protected function formValues(?FormRequest $request): array
    {
        return $this->dateRangeValues($request);
    }

    protected function csvHeaders(): array
    {
        return ['Order', 'Date', 'Customer', 'Email', 'ShipStation status', 'Total', 'ShipStation ID'];
    }

    protected function csvRow(array $row): array
    {
        return [$row['order_number'], $row['order_date'], $row['customer'], $row['email'], $row['order_status'], $row['total'], $row['ss_order_id']];
    }
}
