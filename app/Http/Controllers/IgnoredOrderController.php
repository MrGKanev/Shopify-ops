<?php

namespace App\Http\Controllers;

use App\Http\Requests\IgnoredOrderImportRequest;
use App\Http\Requests\IgnoredOrderRequest;
use App\Models\IgnoredOrder;
use App\Support\UiFormat;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class IgnoredOrderController extends Controller
{
    public function index(Request $request): View
    {
        $store = $this->resolveStore($request);
        $recurrenceCounts = [];
        foreach ($store->auditSnapshots()->where('tool', 'run_audit')->latest('report_date')->limit(30)->get() as $snapshot) {
            foreach ((array) ($snapshot->result['missing'] ?? []) as $order) {
                $number = ltrim((string) ($order['name'] ?? $order['order_number'] ?? ''), '#');
                if ($number !== '') {
                    $recurrenceCounts[$number] = ($recurrenceCounts[$number] ?? 0) + 1;
                }
            }
        }

        return view('ignored-orders.index', ['orders' => $store->ignoredOrders()->latest('ignored_at')->latest('id')->paginate(100)->withQueryString(), 'recurrenceCounts' => $recurrenceCounts]);
    }

    public function store(IgnoredOrderRequest $request): RedirectResponse
    {
        $number = $this->normalize((string) $request->validated('order_number'));
        $reason = trim((string) ($request->validated('reason') ?? ''));
        $store = $this->resolveStore($request);
        $store->ignoredOrders()->updateOrCreate(['order_number' => $number], ['reason' => $reason, 'ignored_at' => $store->shopToday()]);
        activity('operator-actions')->causedBy($request->user())->performedOn($store)
            ->withProperties(['order_number' => $number, 'reason' => $reason])->log('ignore_order');

        return back()->with('status', __('Order #:number is ignored.', ['number' => $number]));
    }

    public function destroy(Request $request, IgnoredOrder $ignoredOrder): RedirectResponse
    {
        abort_unless($ignoredOrder->store_id === $this->resolveStore($request)->getKey(), 404);
        $orderNumber = $ignoredOrder->order_number;
        $ignoredOrder->delete();
        activity('operator-actions')->causedBy($request->user())->performedOn($this->resolveStore($request))
            ->withProperties(['order_number' => $orderNumber])->log('unignore_order');

        return back()->with('status', __('Order restored to audits.'));
    }

    public function bulkStore(Request $request): RedirectResponse
    {
        $validated = $request->validate(['order_numbers' => ['required', 'array', 'max:500'], 'order_numbers.*' => ['nullable', 'string', 'max:255'], 'reason' => ['nullable', 'string', 'max:255']]);
        $reason = trim((string) ($validated['reason'] ?? ''));
        $store = $this->resolveStore($request);
        $entries = $this->buildBulkEntries($validated['order_numbers'], $reason);
        foreach ($entries as $entry) {
            $store->ignoredOrders()->updateOrCreate(['order_number' => $entry['number']], ['reason' => $entry['reason'], 'ignored_at' => $store->shopToday()]);
        }
        activity('operator-actions')->causedBy($request->user())->performedOn($store)
            ->withProperties(['count' => count($entries), 'reason' => $reason])->log('bulk_ignore_orders');

        return back()->with('status', UiFormat::count(count($entries), 'orders ignored'));
    }

    /**
     * @param  array<int, mixed>  $rawNumbers
     * @return array<int, array{number: string, reason: string}>
     */
    private function buildBulkEntries(array $rawNumbers, string $reason): array
    {
        $entries = [];
        foreach ($rawNumbers as $raw) {
            $number = $this->normalize((string) $raw);
            if ($number !== '') {
                $entries[] = ['number' => $number, 'reason' => $reason];
            }
        }

        return $entries;
    }

    public function bulkDestroy(Request $request): RedirectResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'max:500'], 'ids.*' => ['integer']])['ids'];
        $count = $this->resolveStore($request)->ignoredOrders()->whereKey($ids)->delete();
        activity('operator-actions')->causedBy($request->user())->performedOn($this->resolveStore($request))
            ->withProperties(['count' => $count])->log('bulk_unignore_orders');

        return back()->with('status', __(':count orders restored to audits.', ['count' => $count]));
    }

    public function import(IgnoredOrderImportRequest $request): RedirectResponse
    {
        $file = $request->file('file')->openFile();
        $today = $this->resolveStore($request)->shopToday();
        $rows = [];
        $first = true;
        while (! $file->eof()) {
            $row = $file->fgetcsv();
            $raw = is_array($row) && is_scalar($row[0] ?? null) ? (string) $row[0] : '';
            $number = $this->normalize($raw);
            if ($first && ! ctype_digit($number)) {
                $first = false;

                continue;
            }
            $first = false;
            if ($number !== '') {
                $rows[$number] = ['reason' => trim((string) ($request->validated('reason') ?? '')) ?: 'CSV import '.$today->toDateString(), 'ignored_at' => $today];
            }
        }
        foreach ($rows as $number => $values) {
            $this->resolveStore($request)->ignoredOrders()->updateOrCreate(['order_number' => $number], $values);
        }
        activity('operator-actions')->causedBy($request->user())->performedOn($this->resolveStore($request))
            ->withProperties(['count' => count($rows), 'reason' => trim((string) ($request->validated('reason') ?? ''))])->log('import_ignore_csv');

        return back()->with('status', UiFormat::count(count($rows), 'orders imported'));
    }

    private function normalize(string $number): string
    {
        return preg_replace('/\D+/', '', trim($number)) ?? '';
    }
}
