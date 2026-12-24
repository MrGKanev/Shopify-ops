<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunVoidedShipmentsReport;
use App\Http\Controllers\Concerns\ExportsReportCsv;
use App\Http\Requests\DateRangeReportRequest;
use Illuminate\Foundation\Http\FormRequest;

class VoidedShipmentsController extends StandardReportController
{
    use ExportsReportCsv;

    protected string $report = RunVoidedShipmentsReport::class;

    protected string $request = DateRangeReportRequest::class;

    protected string $view = 'reports.voided-shipments';

    protected function formValues(?FormRequest $request): array
    {
        return $this->dateRangeValues($request);
    }

    protected function csvHeaders(): array
    {
        return ['Order', 'Shipment ID', 'Void date', 'Ship date', 'Carrier', 'Service', 'Tracking', 'Ship-to name', 'City', 'State', 'Postal code', 'Country', 'Billing currency', 'Expected refund', 'Recorded label refunds', 'Outstanding refund', 'Refund status'];
    }

    protected function csvRow(array $row): array
    {
        return [$row['order_number'], $row['shipment_id'], $row['void_date'], $row['ship_date'], $row['carrier'], $row['service'], $row['tracking'], $row['ship_to_name'], $row['ship_to_city'], $row['ship_to_state'], $row['ship_to_zip'], $row['ship_to_country'], $row['refund_billing']['currency'] ?? null, $row['refund_billing']['expected_refund'] ?? null, $row['refund_billing']['refunds'] ?? null, $row['refund_billing']['outstanding_refund'] ?? null, $row['refund_billing']['refund_status'] ?? 'unconfirmed'];
    }
}
