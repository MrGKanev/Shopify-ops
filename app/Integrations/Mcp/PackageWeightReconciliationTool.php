<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\ReconcilePackageWeights;
use App\Models\Store;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class PackageWeightReconciliationTool extends Tool
{
    protected string $description = 'Compare locally recorded packing measurements, ShipStation shipment declarations, carrier actual weight and carrier billable weight by exact order number. Reports missing or ambiguous package evidence. No external calls.';

    public function handle(Request $request, ReconcilePackageWeights $reconciliation): Response
    {
        $input = $request->validate([
            'order_number' => ['required', 'string', 'max:100', 'regex:/\A#?[a-zA-Z0-9_-]+\z/'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $store = request()->attributes->get('activeStore');
        abort_unless($store instanceof Store, 401);

        return Response::json($reconciliation->handle($store, ltrim($input['order_number'], '#'), $input['page'] ?? 1));
    }

    /** @return array<string,mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['order_number' => $schema->string()->required(), 'page' => $schema->integer()->min(1)->max(10000)];
    }
}
