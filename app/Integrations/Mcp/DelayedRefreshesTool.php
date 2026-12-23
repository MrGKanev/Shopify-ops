<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\FindDelayedRefreshes;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class DelayedRefreshesTool extends StoreTool
{
    protected string $description = 'Review missed or failed MCP archive refreshes, recorded ShipStation import delays, and Shopify webhook failures in the last 24 hours. Uses local evidence and the configured archive schedule.';

    public function handle(FindDelayedRefreshes $report, ArchiveRefreshStatusTool $archive, ArchiveRefreshState $states): Response
    {
        $store = $this->activeStore();
        $operator = $this->operator();

        return Response::json($report->handle($store, $archive->profiles($states, $store, $operator->id, includeAttempts: false)));
    }
}
