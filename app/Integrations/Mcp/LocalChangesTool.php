<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\FindLocalChanges;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class LocalChangesTool extends StoreTool
{
    protected string $description = 'Find newly observed Shopify Catalog variant changes in comparable request scopes and newly opened or reopened shipment movement cases. Reads local records only. Dates are inclusive; start defaults to yesterday.';

    public function handle(Request $request, FindLocalChanges $changes): Response
    {
        $input = $request->validate([
            'since' => ['nullable', 'date_format:Y-m-d'],
            'until' => ['nullable', 'date_format:Y-m-d'],
            'catalog_page' => self::PAGE_RULE,
            'catalog_transition_page' => self::PAGE_RULE,
            'shipment_transition_page' => self::PAGE_RULE,
            'shipment_page' => self::PAGE_RULE,
        ]);
        $store = $this->activeStore();
        $token = $this->mcpToken();

        $since = isset($input['since']) ? Carbon::parse($input['since'])->startOfDay() : today()->subDay();
        $until = isset($input['until']) ? Carbon::parse($input['until'])->addDay()->startOfDay() : today()->addDay();
        if ($since->gte($until) || $since->diffInDays($until) > 31) {
            return Response::error('Choose an ordered date range of at most 31 days.');
        }

        return Response::json($changes->handle($store, $token->user_id, $since, $until, $input));
    }

    /** @return array<string,mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'since' => $schema->string()->format('date')->description('Inclusive start date in YYYY-MM-DD format.'),
            'until' => $schema->string()->format('date')->description('Inclusive end date in YYYY-MM-DD format.'),
            'catalog_page' => $schema->integer()->min(1)->max(10000),
            'catalog_transition_page' => $schema->integer()->min(1)->max(10000),
            'shipment_transition_page' => $schema->integer()->min(1)->max(10000),
            'shipment_page' => $schema->integer()->min(1)->max(10000),
        ];
    }
}
