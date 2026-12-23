<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\LoadOperationsBriefing;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class OperationsBriefingTool extends StoreTool
{
    protected string $description = 'Get a general store briefing in one call without arguments. Includes the last seven store-local calendar days of shipment, package, return and Klaviyo evidence, the current active and overdue case workload, and your archive refresh checkpoints. Reads local records only.';

    public function handle(LoadOperationsBriefing $briefing, ArchiveRefreshStatusTool $refreshTool, ArchiveRefreshState $states): Response
    {
        $store = $this->activeStore();
        $operator = $this->operator();
        $profiles = $refreshTool->profiles($states, $store, $operator->id, includeAttempts: false);

        return Response::json($briefing->handle($store, $operator, $profiles));
    }
}
