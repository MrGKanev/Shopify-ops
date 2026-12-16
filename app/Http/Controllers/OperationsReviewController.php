<?php

namespace App\Http\Controllers;

use App\Application\Reports\LocalOperationsOverview;
use App\IssueStatus;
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
        $resolved = (clone $entries)->where('kind', 'resolved');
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
            'resolvedCount' => (clone $resolved)->count(),
            'resolvedIssues' => (clone $resolved)->distinct()->count('operational_issue_id'),
            'averageHours' => ($average = (clone $resolved)->avg('duration_seconds')) === null ? null : round((float) $average / 3600, 1),
            'reopenedCount' => (clone $entries)->where('kind', 'reopened')->count(),
            'openCount' => $store->operationalIssues()->whereIn('status', IssueStatus::active())->count(),
            'historySince' => $store->issueEntries()->oldest('created_at')->value('created_at'),
        ]);
    }
}
