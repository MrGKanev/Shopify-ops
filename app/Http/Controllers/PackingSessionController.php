<?php

namespace App\Http\Controllers;

use App\Application\Orders\LoadPackingOrder;
use App\Http\Requests\RecordPackageMeasurementRequest;
use App\Models\PackageMeasurement;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class PackingSessionController extends Controller
{
    public function index(Request $request): View
    {
        return view('packing.index', ['sessions' => $this->resolveStore($request)->packingSessions()->latest('updated_at')->paginate(30)]);
    }

    public function store(Request $request, LoadPackingOrder $orders): RedirectResponse
    {
        $input = $request->validate(['order_number' => ['required', 'string', 'max:100'], 'restart' => ['sometimes', 'boolean']]);
        $store = $this->resolveStore($request);
        $snapshot = $this->load($request, $orders, $input['order_number']);
        try {
            $session = DB::transaction(function () use ($store, $snapshot, $request) {
                $session = $store->packingSessions()->lockForUpdate()->firstOrNew(['order_gid' => $snapshot['order_gid']]);
                if (! $session->exists || $request->boolean('restart')) {
                    if ($session->exists) {
                        activity('operator-actions')->causedBy($request->user())->performedOn($session)
                            ->withProperties($session->only(['order_number', 'generation', 'status', 'lines', 'verified_at']))
                            ->log('restart_packing_session');
                    }
                    $session->fill([...$snapshot, 'created_by' => $this->authenticatedUser($request)->id, 'scan_tokens' => [], 'status' => 'packing', 'verified_at' => null, 'generation' => $session->exists ? $session->generation + 1 : 1])->save();
                    activity('operator-actions')->causedBy($request->user())->performedOn($session)
                        ->withProperties($session->only(['order_number', 'generation']))->log('start_packing_session');
                } elseif ($session->fingerprint !== $snapshot['fingerprint']) {
                    throw ValidationException::withMessages(['packing' => __('The order changed. Select restart to clear scans and load its current items.')]);
                }

                return $session;
            });
        } catch (UniqueConstraintViolationException) {
            return back()->withErrors(['packing' => __('Another operator started this order. Open its existing session.')]);
        }

        return redirect()->route('packing.show', $session->id);
    }

    public function show(Request $request, int $session): View
    {
        $model = $this->resolveStore($request)->packingSessions()->findOrFail($session);

        return view('packing.show', ['session' => $model, 'measurements' => $model->measurements()->latest('id')->paginate(15)]);
    }

    public function measure(RecordPackageMeasurementRequest $request, int $session): RedirectResponse
    {
        $store = $this->resolveStore($request);
        $user = $this->authenticatedUser($request);
        $input = $request->validated();
        $details = [
            'generation' => (int) $input['generation'],
            'package_number' => (int) $input['package_number'],
            'label_tracking_hash' => PackageMeasurement::trackingHash($input['package_tracking'] ?? ''),
            'package_type' => $input['package_type'] ?? null,
            'weight_g' => (int) $input['weight_g'],
            'length_mm' => (int) $input['length_mm'],
            'width_mm' => (int) $input['width_mm'],
            'height_mm' => (int) $input['height_mm'],
        ];
        DB::transaction(function () use ($store, $user, $session, $input, $details): void {
            $model = $store->packingSessions()->lockForUpdate()->findOrFail($session);
            $model->ensureGeneration($details['generation']);
            $recorded = $model->measurements()->firstOrCreate(['submission_id' => $input['submission_id']], [
                ...$details, 'user_id' => $user->id,
            ]);
            if ($recorded->only(array_keys($details)) !== $details) {
                throw ValidationException::withMessages(['weight_g' => __('This measurement submission was already used with different details.')]);
            }
        }, 3);

        return redirect()->route('packing.show', $session)->with('status', __('Package measurement recorded.'));
    }

    public function scan(Request $request, int $session): RedirectResponse
    {
        $input = $request->validate(['code' => ['required', 'string', 'max:255'], 'token' => ['required', 'uuid'], 'generation' => ['required', 'integer', 'min:1']]);
        $store = $this->resolveStore($request);
        DB::transaction(function () use ($store, $session, $input): void {
            $model = $store->packingSessions()->lockForUpdate()->findOrFail($session);
            $model->scan(trim($input['code']), $input['token'], $input['generation']);
        });

        return back()->with('status', __('Item scanned.'));
    }

    public function verify(Request $request, int $session, LoadPackingOrder $orders): RedirectResponse
    {
        $input = $request->validate(['generation' => ['required', 'integer', 'min:1']]);
        $store = $this->resolveStore($request);
        $model = $store->packingSessions()->findOrFail($session);
        $model->ensureGeneration($input['generation']);
        $snapshot = $this->load($request, $orders, $model->order_number);
        DB::transaction(function () use ($store, $session, $snapshot, $request, $input): void {
            $model = $store->packingSessions()->lockForUpdate()->findOrFail($session);
            $model->ensureGeneration($input['generation']);
            if ($model->fingerprint !== $snapshot['fingerprint']) {
                throw ValidationException::withMessages(['packing' => __('The order changed. Select restart to clear scans and load its current items.')]);
            }
            if (! $model->complete()) {
                throw ValidationException::withMessages(['packing' => __('Scan every required item before verifying the package.')]);
            }
            if ($model->status !== 'verified') {
                $model->update(['status' => 'verified', 'verified_at' => now()]);
                activity('operator-actions')->causedBy($request->user())->performedOn($model)
                    ->withProperties($model->only(['order_number', 'generation', 'verified_at']))->log('verify_packing_session');
            }
        });

        return back()->with('status', __('Package verified against the current order.'));
    }

    /** @return array{order_gid: string, order_number: string, fingerprint: string, lines: list<array{key: string, name: string, sku: string, barcode: string, quantity: int, scanned: int}>} */
    private function load(Request $request, LoadPackingOrder $orders, string $number): array
    {
        try {
            return $orders->handle($this->resolveStore($request), $number);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::warning('Packing order lookup failed.', ['exception_type' => $exception::class]);
            throw ValidationException::withMessages(['packing' => __('The order could not be loaded. Check the integration and try again.')]);
        }
    }
}
