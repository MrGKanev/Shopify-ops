<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\FindVoidedLabelsWithoutCredit;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class VoidedLabelsWithoutCreditTool extends StoreTool
{
    protected string $description = 'Review locally confirmed void labels with an unambiguous original imported charge and missing or insufficient label credit after the recorded refund due date, or no net label credit 14 days after local void confirmation when no refund expectation is set.';

    public function handle(Request $request, FindVoidedLabelsWithoutCredit $report): Response
    {
        $input = $request->validate(['page' => self::PAGE_RULE]);

        return Response::json($report->handle($this->activeStore(), (int) ($input['page'] ?? 1)));
    }

    /** @return array<string,mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['page' => $schema->integer()->min(1)->max(10000)];
    }
}
