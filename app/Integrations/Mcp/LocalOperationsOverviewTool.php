<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\SummarizeLocalOperations;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class LocalOperationsOverviewTool extends StoreTool
{
    protected string $description = 'Read the local operations overview for the token store. Covers shipment exceptions, comparable package weights, warehouse receipt cases and personal Klaviyo report scopes. Includes package evidence gaps and order examples. Defaults to seven store-local calendar days. No external requests.';

    public function handle(Request $request, SummarizeLocalOperations $overview): Response
    {
        $input = $request->validate([
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $store = $this->activeStore();
        $operator = $this->operator();

        $timezone = $store->shopTimezone();
        $end = Carbon::parse($input['end_date'] ?? today($timezone)->toDateString(), $timezone)->startOfDay();
        $start = isset($input['start_date'])
            ? Carbon::parse($input['start_date'], $timezone)->startOfDay()
            : $end->copy()->subDays(6);
        if ($start->gt($end) || $start->diffInDays($end) >= 31) {
            return Response::error('Choose an ordered date range of at most 31 days.');
        }

        return Response::json($overview->handle($store, $operator, $start, $end));
    }

    /** @return array<string,mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'start_date' => $schema->string()->format('date')->description('Inclusive start date in the store timezone, YYYY-MM-DD.'),
            'end_date' => $schema->string()->format('date')->description('Inclusive end date in the store timezone, YYYY-MM-DD.'),
        ];
    }
}
