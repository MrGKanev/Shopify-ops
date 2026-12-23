<?php

namespace App\Http\Controllers;

use App\Models\IgnoredOrder;
use App\Models\PushLog;
use App\Models\Store;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class GlobalSearchController extends Controller
{
    public function __invoke(Request $request): View
    {
        $validated = $request->validate(['q' => ['nullable', 'string', 'max:64', 'regex:/\d/']]);
        $query = trim((string) ($validated['q'] ?? ''));
        $number = preg_replace('/\D+/', '', $query) ?? '';
        $store = $this->resolveStore($request);
        $results = null;
        if ($number !== '') {
            // ponytail: bounded local-history scan of audit JSON; add indexed order rows if a store exceeds 500 audits.
            $snapshots = $store->auditSnapshots()->where('tool', 'run_audit')->latest('report_date')->limit(500)->get(['id', 'report_date', 'result']);
            $reports = [];
            foreach ($snapshots as $snapshot) {
                foreach ($snapshot->result['missing'] ?? [] as $order) {
                    if (! is_array($order) || ! $this->matches($order['order_number'] ?? $order['name'] ?? '', $number)) {
                        continue;
                    }
                    $orderNumber = (string) ($order['order_number'] ?? $order['name'] ?? '');
                    $reports[] = ['id' => $snapshot->getKey(), 'order_number' => $orderNumber, 'report_date' => $snapshot->report_date->toDateString()];
                }
            }
            $results = [
                'reports' => $reports,
                'pushes' => $this->matching($this->candidates($store->pushLogs(), $number)->latest('pushed_at')->limit(500)->get(), $number),
                'ignored' => $this->matching($this->candidates($store->ignoredOrders(), $number)->latest('ignored_at')->limit(500)->get(), $number),
            ];
        }

        return view('global-search', compact('query', 'results'));
    }

    /**
     * Narrow rows in SQL to order numbers that contain the searched digits, or that are a (#-prefixed) digit run of them.
     *
     * @template TModel of PushLog|IgnoredOrder
     *
     * @param  HasMany<TModel, Store>  $relation
     * @return HasMany<TModel, Store>
     */
    private function candidates(HasMany $relation, string $number): HasMany
    {
        $fragments = [];
        $length = strlen($number);
        for ($start = 0; $start < $length; $start++) {
            for ($size = 1; $start + $size <= $length; $size++) {
                $fragment = substr($number, $start, $size);
                $fragments[$fragment] = $fragment;
                $fragments['#'.$fragment] = '#'.$fragment;
            }
        }

        return $relation->where(fn ($query) => $query->where('order_number', 'like', '%'.$number.'%')->orWhereIn('order_number', array_values($fragments)));
    }

    /**
     * @param  Collection<int, covariant PushLog|IgnoredOrder>  $rows
     * @return Collection<int, PushLog|IgnoredOrder>
     */
    private function matching(Collection $rows, string $number): Collection
    {
        return $rows->filter(fn (\App\Models\PushLog|IgnoredOrder $row): bool => $this->matches($row->order_number, $number))->values();
    }

    private function matches(mixed $value, string $number): bool
    {
        $candidate = preg_replace('/\D+/', '', is_scalar($value) ? (string) $value : '') ?? '';

        return $candidate !== '' && (str_contains($candidate, $number) || str_contains($number, $candidate));
    }
}
