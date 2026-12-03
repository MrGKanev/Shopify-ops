<?php

namespace App\Http\Controllers;

use App\Application\Orders\AuditPreShipmentDrift;
use App\Integrations\Exceptions\IntegrationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use LogicException;
use Throwable;

class PreShipmentDriftController extends Controller
{
    private const STATES = 'issues,all,different,address,unknown,match';

    /** Only confirmed differences can be marked; unknown rows must keep showing. */
    private const REVIEWABLE = ['different', 'address'];

    public function show(Request $request, AuditPreShipmentDrift $audit): View
    {
        $request->validate(['state' => ['nullable', 'string', 'in:'.self::STATES], 'page' => ['nullable', 'integer', 'min:1']]);
        $store = $this->resolveStore($request);
        $state = $request->string('state')->toString() ?: 'issues';
        $result = null;
        $failure = null;
        if ($request->boolean('generate')) {
            try {
                $result = $audit->handle($store, $request->integer('page', 1));
                $reviews = $store->driftReviews()->whereIn('order_number', array_column($result['rows'], 'number'))->pluck('fingerprint', 'order_number');
                $result['rows'] = array_map(function (array $row) use ($reviews): array {
                    $row['fingerprint'] = in_array($row['state'], self::REVIEWABLE, true) ? $this->fingerprint($row) : null;
                    $row['reviewed'] = $row['fingerprint'] !== null && $reviews->get($row['number']) === $row['fingerprint'];

                    return $row;
                }, $result['rows']);
                $result['reviewed'] = count(array_filter($result['rows'], fn (array $row): bool => $row['reviewed']));
                $result['counts'] = array_count_values(array_column($result['rows'], 'state'));
                if (! in_array($state, ['all', 'issues'], true)) {
                    $result['rows'] = array_values(array_filter($result['rows'], fn (array $row): bool => $row['state'] === $state));
                } elseif ($state === 'issues') {
                    $result['rows'] = array_values(array_filter($result['rows'], fn (array $row): bool => $row['state'] !== 'match' && ! $row['reviewed']));
                }
            } catch (LogicException) {
                $failure = 'configuration';
            } catch (Throwable $exception) {
                $failure = 'lookup';
                Log::warning('Pre-shipment drift audit failed.', ['exception_type' => $exception::class, 'status' => $exception instanceof IntegrationException ? $exception->status : null]);
            }
        }

        return view('print-queue.drift-audit', ['result' => $result, 'failure' => $failure, 'state' => $state, 'max' => AuditPreShipmentDrift::MAX_ORDERS]);
    }

    public function review(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'order_number' => ['required', 'string', 'max:64'],
            'decision' => ['required', 'in:reviewed,clear'],
            'fingerprint' => ['required_if:decision,reviewed', 'string', 'size:64'],
            'state' => ['nullable', 'string', 'in:'.self::STATES],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $store = $this->resolveStore($request);
        if ($input['decision'] === 'clear') {
            $store->driftReviews()->where('order_number', $input['order_number'])->delete();
        } else {
            $store->driftReviews()->updateOrCreate(['order_number' => $input['order_number']], ['fingerprint' => $input['fingerprint'], 'user_id' => $request->user()?->getAuthIdentifier()]);
        }
        activity('operator-actions')->causedBy($request->user())->performedOn($store)->withProperties(['order_number' => $input['order_number'], 'decision' => $input['decision']])->log('drift_review');

        return to_route('print-queue.drift-audit', array_filter(['generate' => 1, 'state' => $input['state'] ?? null, 'page' => $input['page'] ?? null]))->with('status', __('Decision saved.'));
    }

    /** @param array<string, mixed> $row */
    private function fingerprint(array $row): string
    {
        return hash('sha256', json_encode([$row['state'], $row['extra'], $row['missing'], $row['address_changes'], $row['flags']], JSON_THROW_ON_ERROR));
    }
}
