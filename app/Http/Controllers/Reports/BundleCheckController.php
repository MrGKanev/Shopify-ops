<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\ReportResult;
use App\Application\Reports\RunBundleCheckReport;
use App\Http\Controllers\Concerns\ExportsReportCsv;
use App\Http\Requests\DateRangeReportRequest;
use Illuminate\Foundation\Http\FormRequest;

class BundleCheckController extends StandardReportController
{
    use ExportsReportCsv;

    protected string $report = RunBundleCheckReport::class;

    protected string $request = DateRangeReportRequest::class;

    protected string $view = 'reports.bundle-check';

    protected function formValues(?FormRequest $request): array
    {
        return $this->dateRangeValues($request);
    }

    protected function viewData(array $values, ?ReportResult $result = null, bool $reportFailed = false, bool $configurationError = false): array
    {
        return [...parent::viewData($values, $result, $reportFailed, $configurationError), 'description' => config('order-types.bundle_check_description'), 'ruleNames' => array_column(array_filter(config('order-types.rules', []), fn (mixed $rule): bool => is_array($rule) && ($rule['required_items'] ?? []) !== []), 'name')];
    }

    protected function csvHeaders(): array
    {
        return ['Order', 'Date', 'Type', 'Missing items', 'Fulfillment', 'Financial', 'Email', 'Total'];
    }

    protected function csvRow(array $row): array
    {
        return [$row['order_number'], $row['created_at'], $row['order_type'], $row['missing_text'], $row['fulfillment_status'], $row['financial_status'], $row['email'], $row['total']];
    }
}
