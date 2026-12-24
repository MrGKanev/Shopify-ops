<?php

namespace App\Http\Controllers;

use App\Application\Reports\LocalOperationsOverview;
use App\Enums\IssueStatus;
use App\Models\CarrierClaimPayment;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class OperationsReviewController extends Controller
{
    public function __invoke(Request $request, LocalOperationsOverview $overview): View
    {
        $store = $this->resolveStore($request);
        $input = $request->validate([
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ]);
        $start = $input['start_date'] ?? now($store->shopTimezone())->subDays(6)->toDateString();
        $end = $input['end_date'] ?? now($store->shopTimezone())->toDateString();
        abort_if($start > $end, 422);
        $from = Carbon::parse($start, $store->shopTimezone())->startOfDay()->utc();
        $until = Carbon::parse($end, $store->shopTimezone())->addDay()->startOfDay()->utc();
        $entries = $store->issueEntries()->where('issue_entries.created_at', '>=', $from)->where('issue_entries.created_at', '<', $until);
        $entryTotals = (clone $entries)->toBase()->whereIn('kind', ['resolved', 'reopened'])
            ->selectRaw("sum(case when kind = 'resolved' then 1 else 0 end) as resolved_count")
            ->selectRaw("count(distinct case when kind = 'resolved' then operational_issue_id end) as resolved_issues")
            ->selectRaw("avg(case when kind = 'resolved' then duration_seconds end) as average_seconds")
            ->selectRaw("sum(case when kind = 'reopened' then 1 else 0 end) as reopened_count")
            ->first();
        $sources = (clone $entries)->whereIn('kind', ['resolved', 'reopened'])
            ->join('operational_issues', 'operational_issues.id', '=', 'issue_entries.operational_issue_id')
            ->select('operational_issues.source_tool')
            ->selectRaw("sum(case when kind = 'resolved' then 1 else 0 end) as resolved_count, sum(case when kind = 'reopened' then 1 else 0 end) as reopened_count, avg(duration_seconds) as average_seconds")
            ->groupBy('operational_issues.source_tool')->orderByDesc('resolved_count')->get();
        $recovered = [];
        CarrierClaimPayment::query()->where('store_id', $store->id)->whereDate('received_on', '>=', $start)->whereDate('received_on', '<=', $end)
            ->orderBy('id')->chunkById(200, function ($payments) use (&$recovered): void {
                foreach ($payments as $payment) {
                    $recovered[$payment->currency] = ($recovered[$payment->currency] ?? BigDecimal::zero())->plus($payment->amount);
                }
            });
        ksort($recovered);

        return view('operational-issues.review', [
            'localOverview' => $overview->handle($store, $this->authenticatedUser($request), $from, $until),
            'start' => $start, 'end' => $end, 'sources' => $sources, 'recovered' => $recovered,
            'resolvedCount' => (int) ($entryTotals->resolved_count ?? 0),
            'resolvedIssues' => (int) ($entryTotals->resolved_issues ?? 0),
            'averageHours' => ($average = $entryTotals->average_seconds ?? null) === null ? null : round((float) $average / 3600, 1),
            'reopenedCount' => (int) ($entryTotals->reopened_count ?? 0),
            'openCount' => $store->operationalIssues()->whereIn('status', IssueStatus::active())->count(),
            'historySince' => $store->issueEntries()->oldest('created_at')->value('created_at'),
        ]);
    }
}
