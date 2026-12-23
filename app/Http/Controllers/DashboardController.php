<?php

namespace App\Http\Controllers;

use App\Domain\Orders\OrderTypeClassifier;
use App\IssueStatus;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(Request $request, OrderTypeClassifier $classifier): View
    {
        $store = $this->resolveStore($request);
        $today = $store->shopToday();
        $recent = $store->auditSnapshots()->where('tool', 'run_audit')->latest('report_date')->limit(30)->get()->reverse()->values();
        $latest = $recent->last();
        $previous = $recent->count() > 1 ? $recent->get($recent->count() - 2) : null;
        $latestMissingValue = $latest?->result['missing'] ?? null;
        $latestMissing = is_array($latestMissingValue) ? $latestMissingValue : [];
        $latestNumbers = array_map(fn (array $order): string => (string) ($order['name'] ?? $order['order_number'] ?? ''), $latestMissing);

        $missingByType = [];
        foreach ($latestMissing as $order) {
            $type = $classifier->classify($order);
            $missingByType[$type] = ($missingByType[$type] ?? 0) + 1;
        }
        arsort($missingByType);

        $createdDates = array_filter(array_map(fn (array $order): ?string => is_string($order['created_at'] ?? null) ? substr($order['created_at'], 0, 10) : null, $latestMissing));
        $oldestMissingAge = $createdDates === [] ? null : abs($today->diffInDays(min($createdDates)));

        $firstSeen = [];
        $lastSeen = [];
        $appearances = [];
        foreach ($recent as $snapshot) {
            foreach ((array) ($snapshot->result['missing'] ?? []) as $order) {
                $number = (string) ($order['name'] ?? $order['order_number'] ?? '');
                if ($number === '') {
                    continue;
                }
                $firstSeen[$number] ??= $snapshot->report_date;
                $lastSeen[$number] = $snapshot->report_date;
                $appearances[$number] = ($appearances[$number] ?? 0) + 1;
            }
        }
        $resolutionDays = [];
        foreach ($firstSeen as $number => $first) {
            if (! in_array($number, $latestNumbers, true)) {
                $resolutionDays[] = $first->diffInDays($lastSeen[$number]);
            }
        }
        $avgResolutionDays = $resolutionDays === [] ? null : round(array_sum($resolutionDays) / count($resolutionDays), 1);

        $cadenceGaps = [];
        $previousSnapshot = null;
        foreach ($recent as $snapshot) {
            if ($previousSnapshot !== null) {
                $cadenceGaps[] = $previousSnapshot->report_date->diffInDays($snapshot->report_date);
            }
            $previousSnapshot = $snapshot;
        }
        $auditCadenceDays = $cadenceGaps === [] ? null : round(array_sum($cadenceGaps) / count($cadenceGaps), 1);
        $clearAuditRate = $recent->isEmpty() ? null : round($recent->filter(fn ($snapshot): bool => (int) $snapshot->rows_found === 0)->count() / $recent->count() * 100);
        $recurringMissingCount = count(array_filter(array_unique($latestNumbers), fn (string $number): bool => ($appearances[$number] ?? 0) >= 2));
        $auditTotals = $store->auditSnapshots()->where('tool', 'run_audit')
            ->toBase()
            ->selectRaw('count(*) as total_reports, coalesce(sum(rows_found), 0) as total_missing')
            ->selectRaw('sum(case when report_date >= ? then 1 else 0 end) as audits_last_30_days', [$today->copy()->subDays(29)->toDateString()])
            ->first();
        $totalReports = (int) ($auditTotals->total_reports ?? 0);
        $chartEndDate = $today;
        $chartStartDate = $chartEndDate->copy()->subDays(6);
        $chartSnapshots = $store->auditSnapshots()
            ->where('tool', 'run_audit')
            ->select(['report_date', 'rows_found'])
            ->where('report_date', '>=', $chartStartDate->toDateString())
            ->where('report_date', '<', $chartEndDate->copy()->addDay()->toDateString())
            ->get()
            ->keyBy(fn ($snapshot): string => $snapshot->report_date->toDateString());
        $sevenDayChart = $totalReports === 0 ? collect() : collect(range(0, 6))->map(function (int $dayOffset) use ($chartStartDate, $chartSnapshots): array {
            $date = $chartStartDate->copy()->addDays($dayOffset)->toDateString();

            return ['date' => $date, 'missing' => $chartSnapshots->get($date)?->rows_found];
        });

        return view('dashboard', [
            'latest' => $latest,
            'previousMissing' => $previous?->rows_found,
            'totalReports' => $totalReports,
            'totalMissing' => (int) ($auditTotals->total_missing ?? 0),
            'ignoredCount' => $store->ignoredOrders()->count(),
            'staleIgnoredCount' => $store->ignoredOrders()->where('ignored_at', '<', $today->copy()->subDays(29)->toDateString())->count(),
            'pushesToday' => $store->pushLogs()->where('pushed_at', '>=', $today->copy()->utc())->count(),
            'pushesMonth' => $store->pushLogs()->where('pushed_at', '>=', now()->subDays(30))->count(),
            'openIssueCount' => $store->operationalIssues()->whereIn('status', IssueStatus::active())->count(),
            'overdueIssueCount' => $store->operationalIssues()->whereIn('status', IssueStatus::active())->whereNotNull('due_date')->where('due_date', '<', $today->toDateString())->count(),
            'deliveryExceptionCount' => $store->operationalIssues()->whereIn('source_tool', ['delivery_watch', 'shipment_movement'])->whereIn('status', IssueStatus::active())->count(),
            'missingOrders' => array_slice($latestMissing, 0, 10),
            'missingByType' => $missingByType,
            'oldestMissingAge' => $oldestMissingAge,
            'avgResolutionDays' => $avgResolutionDays,
            'auditCadenceDays' => $auditCadenceDays,
            'auditsLast30Days' => (int) ($auditTotals->audits_last_30_days ?? 0),
            'clearAuditRate' => $clearAuditRate,
            'recurringMissingCount' => $recurringMissingCount,
            'sevenDayChart' => $sevenDayChart,
        ]);
    }
}
