<?php

namespace App\Http\Controllers;

use App\Application\Exports\CsvExporter;
use App\Application\Operations\EstimatePackagingUsage;
use App\Application\Operations\SummarizePackagingUsage;
use App\Http\Requests\PackagingReportRequest;
use App\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PackagingReportController extends Controller
{
    public function __construct(private readonly SummarizePackagingUsage $usage) {}

    public function show(PackagingReportRequest $request, EstimatePackagingUsage $estimate): View
    {
        $store = $this->resolveStore($request);
        $filters = $this->filters($request, $store);

        return view('packaging.report', [
            'rows' => $this->rows($store, $filters),
            'filters' => $filters,
            'estimates' => $filters['location'] === null ? $estimate->handle($store, $filters['from'], $filters['to'], $filters['material']) : [],
            'materials' => $store->packagingMaterials()->orderBy('name')->get(),
            'locations' => $store->packagingEntries()->distinct()->orderBy('location')->pluck('location'),
        ]);
    }

    public function export(PackagingReportRequest $request, CsvExporter $csv): StreamedResponse
    {
        $store = $this->resolveStore($request);
        $filters = $this->filters($request, $store);
        $rows = array_map(
            fn (array $row): array => [$row['material'], $row['unit'], $row['location'], $filters['from'], $filters['to'], $row['start'], $row['opening'], $row['received'], $row['used'], $row['adjusted'], $row['count_difference'], $row['end']],
            $this->rows($store, $filters),
        );

        return $csv->download('packaging-usage-'.$filters['from'].'-'.$filters['to'].'.csv', ['Material', 'Unit', 'Location', 'From', 'To', 'Start balance', 'Opening count', 'Received', 'Used', 'Adjusted', 'Count difference', 'End balance'], $rows);
    }

    /**
     * Defaults to the last 30 days, ending today in the shop's timezone.
     *
     * @return array{from: string, to: string, material: int|null, location: string|null}
     */
    private function filters(PackagingReportRequest $request, Store $store): array
    {
        $to = $request->validated('to') ?? $store->shopToday()->toDateString();

        return [
            'from' => (string) ($request->validated('from') ?? Carbon::parse($to)->subDays(29)->toDateString()),
            'to' => (string) $to,
            'material' => $request->filled('material') ? $request->integer('material') : null,
            'location' => $request->validated('location'),
        ];
    }

    /**
     * @param  array{from: string, to: string, material: int|null, location: string|null}  $filters
     * @return list<array{material: string, unit: string, location: string, start: int, opening: int, received: int, used: int, adjusted: int, count_difference: int, end: int}>
     */
    private function rows(Store $store, array $filters): array
    {
        return $this->usage->handle($store, Carbon::parse($filters['from']), Carbon::parse($filters['to']), $filters['material'], $filters['location']);
    }
}
