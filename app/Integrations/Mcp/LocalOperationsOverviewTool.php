<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\LocalOperationsOverview;
use App\Models\OperationalIssue;
use App\Models\Store;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class LocalOperationsOverviewTool extends Tool
{
    protected string $description = 'Read the local operations overview for the token store. Covers shipment exceptions, comparable package weights, warehouse receipt cases and personal Klaviyo report scopes. Includes package evidence gaps and order examples. Defaults to seven store-local calendar days. No external requests.';

    public function handle(Request $request, LocalOperationsOverview $overview): Response
    {
        $input = $request->validate([
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $store = request()->attributes->get('activeStore');
        $operator = request()->user();
        abort_unless($store instanceof Store && $operator instanceof User, 401);

        $timezone = $store->shopTimezone();
        $end = Carbon::parse($input['end_date'] ?? today($timezone)->toDateString(), $timezone)->startOfDay();
        $start = isset($input['start_date'])
            ? Carbon::parse($input['start_date'], $timezone)->startOfDay()
            : $end->copy()->subDays(6);
        if ($start->gt($end) || $start->diffInDays($end) >= 31) {
            return Response::error('Choose an ordered date range of at most 31 days.');
        }

        return Response::json($this->report($overview, $store, $operator, $start, $end));
    }

    /** @return array<string,mixed> */
    public function report(LocalOperationsOverview $overview, Store $store, User $operator, Carbon $start, Carbon $end): array
    {
        $summary = $overview->handle($store, $operator, $start->copy()->utc(), $end->copy()->addDay()->utc());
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

    /** @return array<string,mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'start_date' => $schema->string()->description('Inclusive start date in the store timezone, YYYY-MM-DD.'),
            'end_date' => $schema->string()->description('Inclusive end date in the store timezone, YYYY-MM-DD.'),
        ];
    }
}
