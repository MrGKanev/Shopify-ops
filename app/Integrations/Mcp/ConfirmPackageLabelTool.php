<?php

namespace App\Integrations\Mcp;

use App\Application\Reports\ReconcilePackageWeights;
use App\Models\McpAccessToken;
use App\Models\PackageMeasurement;
use App\Models\ShippingBillingEntry;
use App\Models\Store;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

class ConfirmPackageLabelTool extends StoreTool
{
    protected string $description = 'Preview or confirm a local package measurement link to a verified single-package ShipStation label. Obtain order number and shipment ID from the evidence queue and measurement ID from order-operations-tool. Ask for approval before confirming the exact preview.';

    public function shouldRegister(): bool
    {
        $token = request()->attributes->get('mcpToken');

        return $token instanceof McpAccessToken && $token->can_write;
    }

    public function handle(Request $request, ReconcilePackageWeights $weights): Response
    {
        abort_unless($this->shouldRegister(), 403);
        $input = $request->validate([
            'order_number' => ['required', ...self::ORDER_NUMBER_RULE],
            'shipment_id' => ['required', 'string', 'regex:/\A[0-9]{1,32}\z/'],
            'measurement_id' => ['required', 'integer', 'min:1'],
            'confirm' => ['required', 'boolean'],
            'expected_revision' => ['nullable', 'required_if:confirm,true', 'string', 'size:64'],
        ]);
        $store = $this->activeStore();
        $user = $this->operator();

        return DB::transaction(function () use ($store, $user, $input, $weights): Response {
            $store = Store::query()->lockForUpdate()->findOrFail($store->id);
            $number = ltrim($input['order_number'], '#');
            $account = ShippingBillingEntry::accountFingerprint($store);
            $declaration = DB::table('shipment_weight_declarations')->where('store_id', $store->id)
                ->where('account_fingerprint', $account)->where('order_number', $number)->where('shipment_id', $input['shipment_id'])
                ->lockForUpdate()->first();
            $sessions = $store->packingSessions()->whereIn('order_number', [$number, '#'.$number])->limit(2)->get(['id']);
            $measurement = PackageMeasurement::query()->whereIn('packing_session_id', $sessions->modelKeys())->whereKey($input['measurement_id'])->first();
            if ($declaration === null || $sessions->count() !== 1 || $measurement === null) {
                return Response::error('Choose a recorded shipment and a measurement from the same unambiguous order.');
            }
            $shipment = $weights->handle($store, $number, 1, shipmentId: $input['shipment_id'])['shipments'][0] ?? null;
            if (! ($shipment['operator_confirmation_available'] ?? false)
                || ($measurement->label_tracking_hash !== null && $measurement->label_tracking_hash !== $declaration->label_tracking_hash)) {
                return Response::error('The shipment requires a verified single-package label and a compatible measurement.');
            }

            $current = DB::table('package_label_links')->where('declaration_id', $declaration->id)->latest('id')->first();
            $alreadyLinked = DB::table('package_label_links as links')
                ->join('shipment_weight_declarations as declarations', 'declarations.id', '=', 'links.declaration_id')
                ->where('declarations.store_id', $store->id)->where('declarations.account_fingerprint', $account)
                ->whereColumn('links.label_tracking_hash', 'declarations.label_tracking_hash')
                ->where('links.measurement_id', $measurement->id)->where('links.declaration_id', '!=', $declaration->id)
                ->whereNotExists(fn ($later) => $later->from('package_label_links as later')->selectRaw('1')
                    ->whereColumn('later.declaration_id', 'links.declaration_id')->whereColumn('later.id', '>', 'links.id'))->exists();
            if ($alreadyLinked) {
                return Response::error('This measurement is already confirmed for another shipment.');
            }
            $revision = hash_hmac('sha256', json_encode([$store->id, $user->id, $account, $declaration->id,
                $declaration->label_tracking_hash, $measurement->id, $current->id ?? null], JSON_THROW_ON_ERROR), (string) config('app.key'));
            if (! $input['confirm']) {
                return Response::json([
                    'confirmation_required' => true, 'expected_revision' => $revision,
                    'order_number' => $number, 'shipment_id' => $input['shipment_id'],
                    'measurement' => $measurement->only(['id', 'weight_g', 'generation', 'package_number']),
                    'previous_measurement_id' => $current->measurement_id ?? null,
                ]);
            }
            if (! hash_equals($revision, $input['expected_revision'] ?? '')) {
                return Response::error('The link or selected evidence changed. Request a new preview.');
            }

            if ($current !== null && $current->measurement_id === $measurement->id && $current->label_tracking_hash === $declaration->label_tracking_hash) {
                return Response::json(['link_id' => $current->id, 'status' => 'already_confirmed']);
            }
            $id = DB::table('package_label_links')->insertGetId([
                'declaration_id' => $declaration->id, 'measurement_id' => $measurement->id,
                'user_id' => $user->id, 'label_tracking_hash' => $declaration->label_tracking_hash, 'confirmed_at' => now(),
            ]);

            return Response::json(['link_id' => $id, 'status' => 'confirmed']);
        }, 3);
    }

    /** @return array<string,mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'order_number' => $schema->string()->max(100)->pattern(self::ORDER_NUMBER_PATTERN)->required(), 'shipment_id' => $schema->string()->pattern(self::NUMERIC_ID_PATTERN)->required(),
            'measurement_id' => $schema->integer()->min(1)->required(), 'confirm' => $schema->boolean()->required(),
            'expected_revision' => $schema->string()->min(64)->max(64)->nullable()->description('The expected_revision from the preview. Required when confirm=true.'),
        ];
    }
}
