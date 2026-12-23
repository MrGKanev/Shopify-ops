<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\FindKlaviyoFlowsNeedingReview;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class KlaviyoFlowsNeedingReviewTool extends StoreTool
{
    protected string $description = 'Review archived live Klaviyo flows with at least a 25% recipient drop or a 2 percentage point increase in the bounce share across comparable weeks. Includes sample counts and archive dates.';

    public function handle(FindKlaviyoFlowsNeedingReview $report): Response
    {
        return Response::json($report->handle($this->activeStore(), $this->operator()));
    }
}
