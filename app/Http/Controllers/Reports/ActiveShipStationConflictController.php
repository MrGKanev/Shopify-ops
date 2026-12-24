<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunActiveShipStationConflictReport;
use App\Http\Controllers\Concerns\ExportsReportCsv;
use App\Http\Requests\DateRangeReportRequest;
use Illuminate\Foundation\Http\FormRequest;

class ActiveShipStationConflictController extends StandardReportController
{
    use ExportsReportCsv;

    protected string $report = RunActiveShipStationConflictReport::class;

    protected string $request = DateRangeReportRequest::class;

    protected string $view = 'reports.active-shipstation-conflicts';

    protected function formValues(?FormRequest $request): array
    {
        return $this->dateRangeValues($request);
    }

    protected function csvHeaders(): array
    {
        return ['Order', 'Issue', 'Shopify date', 'Email', 'Shopify total', 'ShipStation status', 'ShipStation date', 'ShipStation total'];
    }

    protected function csvRow(array $row): array
    {
        return [$row['order_number'], $row['issue'], $row['created_at'], $row['email'], $row['total'], $row['ss_status'], $row['ss_date'], $row['ss_total']];
    }
}
