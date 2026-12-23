<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\FindPostPushChanges;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class PostPushChangesTool extends StoreTool
{
    protected string $description = 'List open, verified Shopify-to-ShipStation differences after a push. Includes changed field names, timestamps, case links and locally observed label status without exposing address values.';

    public function handle(Request $request, FindPostPushChanges $report): Response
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
