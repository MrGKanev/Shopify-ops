<?php

namespace App\Application\Reports;

use App\Models\OperationalIssue;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * The local operations overview for inclusive store-local dates, with case and packing links for MCP and quick reports.
 */
class SummarizeLocalOperations
{
    public function __construct(private readonly LocalOperationsOverview $overview) {}

    /** @return array<string,mixed> */
    public function handle(Store $store, User $operator, Carbon $start, Carbon $end): array
    {
        $summary = $this->overview->handle($store, $operator, $start->copy()->utc(), $end->copy()->addDay()->utc());
        $returns = $summary['returns'];
        $returns['reviewed'] = array_map(fn (array $row): array => [
            'case' => $this->caseReference($row['case']),
            'comparison' => $row['comparison'],
        ], $returns['reviewed']);
        $packaging = $summary['packaging'];
        $packaging['examples'] = array_map(fn (array $row): array => [
            ...$row,
            'packing_path' => route('packing.show', $row['measured']['packing_session_id'], absolute: false),
        ], $packaging['examples']);

        return [
            'window' => ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'timezone' => $store->shopTimezone()],
            'source_coverage' => 'local_records_only',
            'shipments' => [
                'latest_checks_in_window' => $summary['shipmentChecks'],
                'exceptions' => $summary['shipmentExceptions'],
                'exception_carriers' => $summary['shipmentCarriers'],
                'active_case_examples' => $summary['shipmentCases']->map($this->caseReference(...))->values()->all(),
            ],
            'packaging' => $packaging,
            'returns' => $returns,
            'klaviyo' => $summary['klaviyo'],
        ];
    }

    /** @return array<string,mixed> */
    private function caseReference(OperationalIssue $case): array
    {
        return [
            'id' => $case->id, 'reference' => $case->reference, 'title' => $case->title, 'status' => $case->status->value,
            'path' => route('operational-issues.show', $case, absolute: false),
        ];
    }
}
