<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\CompareKlaviyoWeeks;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class KlaviyoWeeklyTool extends StoreTool
{
    protected string $description = 'Compare archived Klaviyo campaigns and flows for the last seven completed store-local calendar days against the preceding seven. Includes observed report freshness and matching scope coverage. No external requests.';

    public function handle(CompareKlaviyoWeeks $weeks): Response
    {
        return Response::json($weeks->handle($this->activeStore(), $this->operator()));
    }
}
