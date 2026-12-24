<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunShippingMarginReport;
use App\Http\Controllers\Concerns\ExportsReportCsv;
use App\Http\Requests\ShippingMarginRequest;
use Illuminate\Foundation\Http\FormRequest;

class ShippingMarginController extends StandardReportController
{
    use ExportsReportCsv;

    protected string $report = RunShippingMarginReport::class;

    protected string $request = ShippingMarginRequest::class;

    protected string $view = 'reports.shipping-margin';

    protected function formValues(?FormRequest $request): array
    {
        return [...$this->dateRangeValues($request), 'threshold' => $request === null ? 15.0 : (float) $request->validated('threshold')];
    }

    protected function csvHeaders(): array
    {
        return ['Order', 'Ship date', 'Carrier', 'Service', 'Ship cost', 'Shipping charged', 'Loss', 'Email', 'Order total', 'Cost basis', 'Reported label costs', 'Imported billing cost', 'Billing currency', 'Loss on imported billing'];
    }

    protected function csvRow(array $row): array
    {
        return [$row['order_number'], $row['ship_date'], $row['carrier'], $row['service'], $row['ship_cost'], $row['shipping_charged_exact'] ?? $row['shipping_charged'], $row['imported_loss'] ?? $row['loss'], $row['email'], $row['total'], ($row['imported_cost'] ?? null) === null ? 'Label costs' : 'Imported billing', $row['label_cost'] ?? $row['ship_cost'], $row['imported_cost'] ?? null, $row['billing_currency'] ?? null, $row['imported_loss'] ?? null];
    }
}
