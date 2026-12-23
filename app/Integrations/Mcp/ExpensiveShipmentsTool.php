<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\FindExpensiveShipments;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ExpensiveShipmentsTool extends StoreTool
{
    protected string $description = 'Flag imported net shipment costs at least 50% above the median of at least five other shipments. Peers share carrier, service, destination country, currency, billing source and a 500 g billable weight band. Covers the last 30 days of posted label charges.';

    public function handle(FindExpensiveShipments $report): Response
    {
        return Response::json($report->handle($this->activeStore()));
    }
}
