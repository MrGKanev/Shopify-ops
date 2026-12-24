<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\FindPackageEvidenceGaps;
use App\Application\Reports\ReconcilePackageWeights;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class PackageEvidenceQueueTool extends StoreTool
{
    protected string $description = 'Find local shipment declarations with missing or ambiguous package evidence. Filter by dates and reason. Follow next_before_id even when a filtered page is empty. No provider requests.';

    public function handle(Request $request, FindPackageEvidenceGaps $report): Response
    {
        $input = $request->validate([
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'reason' => ['nullable', Rule::in(ReconcilePackageWeights::EVIDENCE_GAPS)],
            'before_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $store = $this->activeStore();

        $timezone = $store->shopTimezone();
        $end = Carbon::parse($input['end_date'] ?? today($timezone)->toDateString(), $timezone);
        $start = Carbon::parse($input['start_date'] ?? $end->copy()->subDays(6)->toDateString(), $timezone);
        if ($start->gt($end) || $start->diffInDays($end) >= 31) {
            return Response::error('Choose an ordered date range of at most 31 days.');
        }

        return Response::json($report->handle($store, $start, $end, $input['reason'] ?? null, $input['before_id'] ?? null));
    }

    /** @return array<string,mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'start_date' => $schema->string()->format('date')->description('Inclusive first-observed date in the store timezone, YYYY-MM-DD.'),
            'end_date' => $schema->string()->format('date')->description('Inclusive first-observed date in the store timezone, YYYY-MM-DD.'),
            'reason' => $schema->string()->enum(ReconcilePackageWeights::EVIDENCE_GAPS),
            'before_id' => $schema->integer()->min(1)->description('The next_before_id from the preceding response.'),
        ];
    }
}
