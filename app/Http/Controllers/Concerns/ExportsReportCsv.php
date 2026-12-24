<?php

namespace App\Http\Controllers\Concerns;

use App\Application\Exports\CsvExporter;
use App\Application\Orders\OperationalFieldExportColumns;
use App\Application\Reports\QueuedReportRunner;
use App\Application\Reports\ReportResult;
use App\Enums\Integration;
use App\Http\Controllers\Reports\StandardReportController;
use App\Models\Store;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CSV export for a StandardReportController: exports the completed run for the submitted form, or runs the
 * report directly when there is none.
 *
 * @mixin StandardReportController
 */
trait ExportsReportCsv
{
    public function export(QueuedReportRunner $reports, CsvExporter $csv, OperationalFieldExportColumns $operationalFields): StreamedResponse|RedirectResponse
    {
        $request = $this->validatedRequest();
        $store = $this->resolveStore($request);
        if ($this->missingCredentials($store)) {
            return back()->withErrors(['export' => __($this->missingCredentialsMessage())]);
        }
        $values = $this->formValues($request);
        $arguments = $this->arguments($request, $values, $store);
        $result = $this->exportResult($reports, $store, $this->tool()->key, $this->report, $arguments, fn (): ReportResult => app($this->report)->handle($store, ...$arguments), $this->tool()->label.' CSV export failed.');
        if ($result instanceof RedirectResponse) {
            return $result;
        }
        $headers = $this->csvHeaders();
        $rows = $this->csvRows($result);
        if ($this->exportsOperationalFields() && $request->boolean('operational_fields')) {
            [$headers, $rows] = $this->withOperationalFields($operationalFields, $store, $headers, $rows);
        }

        return $csv->download($this->csvFilename($values), $headers, $rows);
    }

    /** @return list<string> */
    abstract protected function csvHeaders(): array;

    /** Whether the export can append the store's operational fields, matched on the first column (the order number). */
    protected function exportsOperationalFields(): bool
    {
        return false;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<mixed>
     */
    abstract protected function csvRow(array $row): array;

    /**
     * @param  ReportResult<array<string, mixed>>  $result
     * @return list<list<mixed>>
     */
    protected function csvRows(ReportResult $result): array
    {
        return array_map(fn (array $row): array => $this->csvRow($row), $result->rows);
    }

    /**
     * "{prefix}-{start}-to-{end}.csv" for a date-range report, otherwise "{prefix}-{today}.csv".
     *
     * @param  array<string, mixed>  $values
     */
    protected function csvFilename(array $values): string
    {
        $prefix = $this->csvFilenamePrefix();

        return isset($values['startDate'], $values['endDate'])
            ? "{$prefix}-{$values['startDate']}-to-{$values['endDate']}.csv"
            : $prefix.'-'.now()->toDateString().'.csv';
    }

    /** The CSV file name before its dates; the tool's slug unless the report names its file differently. */
    protected function csvFilenamePrefix(): string
    {
        return (string) $this->tool()->slug;
    }

    private function missingCredentialsMessage(): string
    {
        return match (true) {
            $this->tool()->requires(Integration::Shopify) && $this->tool()->requires(Integration::ShipStation) => 'reports.integration_credentials_required',
            $this->tool()->requires(Integration::ShipStation) => 'reports.shipstation_credentials_incomplete',
            default => 'reports.shopify_credentials_incomplete',
        };
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<mixed>>  $rows
     * @return array{list<string>, list<list<mixed>>}
     */
    private function withOperationalFields(OperationalFieldExportColumns $operationalFields, Store $store, array $headers, array $rows): array
    {
        $extra = $operationalFields->handle($store, array_values(array_unique(array_column($rows, 0))));

        return [
            [...$headers, ...$extra['headers']],
            array_map(fn (array $row): array => [...$row, ...($extra['cells'][$row[0]] ?? $extra['fallback'])], $rows),
        ];
    }
}
