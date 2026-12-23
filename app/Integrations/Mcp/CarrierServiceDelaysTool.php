<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\MeasureCarrierServiceDelays;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class CarrierServiceDelaysTool extends StoreTool
{
    protected string $description = 'Show median hours from label creation to first carrier scan and from carrier acceptance to confirmed delivery, grouped by carrier and service. Reports separate sample counts from the last 30 days of local checks.';

    public function handle(MeasureCarrierServiceDelays $report): Response
    {
        return Response::json($report->handle($this->activeStore()));
    }
}
