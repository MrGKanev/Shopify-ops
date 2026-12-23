<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\FindPackedAwaitingHandoff;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class PackedAwaitingHandoffTool extends StoreTool
{
    protected string $description = 'Find verified packing sessions from the last 30 days with an active label checked afterward and no recorded carrier acceptance or scan. Shows the warehouse when observed and the time since packing.';

    public function handle(Request $request, FindPackedAwaitingHandoff $report): Response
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
