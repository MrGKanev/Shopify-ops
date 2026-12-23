<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\CompareKlaviyoWeeks;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class KlaviyoReportGapsTool extends StoreTool
{
    protected string $description = 'Identify missing or incompatible archived reports for known Klaviyo campaigns and flows across the last two completed seven-day periods. Shows the latest archive observation and archived report end. No external requests.';

    public function handle(CompareKlaviyoWeeks $weeks): Response
    {
        return Response::json($weeks->coverage($this->activeStore(), $this->operator()));
    }
}
