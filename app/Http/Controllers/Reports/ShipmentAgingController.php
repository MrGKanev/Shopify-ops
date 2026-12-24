<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunShipmentAgingReport;
use App\Http\Controllers\Concerns\ExportsReportCsv;
use App\Http\Requests\ShipmentAgingRequest;
use Illuminate\Foundation\Http\FormRequest;

class ShipmentAgingController extends StandardReportController
{
    use ExportsReportCsv;

    protected string $report = RunShipmentAgingReport::class;

    protected string $request = ShipmentAgingRequest::class;

    protected string $view = 'reports.shipment-aging';

    protected function formValues(?FormRequest $request): array
    {
        return ['threshold' => $request === null ? 3 : (int) $request->validated('threshold')];
    }

    protected function csvHeaders(): array
    {
        return ['Order', 'Date', 'Days', 'Customer', 'Email', 'Total', 'Type', 'SKUs'];
    }

    protected function csvRow(array $row): array
    {
        return [$row['order_number'], $row['order_date'], $row['days'], $row['customer'], $row['email'], $row['total'], $row['order_type'], implode('; ', array_map(fn (int|string $sku, mixed $qty): string => $sku.' ×'.$qty, array_keys($row['skus']), $row['skus']))];
    }
}
