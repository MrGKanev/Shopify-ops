<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\QueuedReportRunner;
use App\Application\Reports\ReportRegistry;
use App\Application\Reports\ReportResult;
use App\Application\Reports\ReportTool;
use App\Enums\Integration;
use App\Http\Requests\ReportRequest;
use App\Models\Store;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * A queued report with one form: create shows the form, store (and the GET result URL) runs or reuses the
 * queued run and shows its result. The tool key and required credentials come from the controller's entry
 * in config/reports.php; a subclass names its action, form request and view, and maps the form to arguments.
 */
abstract class StandardReportController extends ReportController
{
    /** @var class-string The action whose handle(Store, ...arguments) builds the report. */
    protected string $report;

    /** @var class-string<FormRequest> Validates and authorizes the report form. */
    protected string $request = ReportRequest::class;

    /** @var view-string */
    protected string $view;

    public function create(): View
    {
        return view($this->view, [...$this->viewData($this->formValues(null)), ...$this->storeViewData(null)]);
    }

    public function store(QueuedReportRunner $reports): View|RedirectResponse
    {
        $request = $this->validatedRequest();
        $store = $this->resolveStore($request);
        $values = $this->formValues($request);
        $configurationError = $this->missingCredentials($store);

        return $this->runQueued($reports, $request, $store, $configurationError, $this->tool()->key, $this->report, $this->arguments($request, $values, $store), $values['startDate'] ?? null, $values['endDate'] ?? null, fn (?ReportResult $result, bool $reportFailed): View => view($this->view, [...$this->viewData($values, $result, $reportFailed, $configurationError), ...$this->storeViewData($store)]));
    }

    /**
     * The form's view variables: submitted values, or the defaults when $request is null (the empty form).
     *
     * @return array<string, mixed>
     */
    protected function formValues(?FormRequest $request): array
    {
        return [];
    }

    /**
     * The arguments passed to the action after the store; by default the form values in order.
     *
     * @param  array<string, mixed>  $values
     * @return list<mixed>
     */
    protected function arguments(FormRequest $request, array $values, Store $store): array
    {
        return array_values($values);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  ReportResult<array<string, mixed>>|null  $result
     * @return array<string, mixed>
     */
    protected function viewData(array $values, ?ReportResult $result = null, bool $reportFailed = false, bool $configurationError = false): array
    {
        return [...$values, 'result' => $result, 'reportFailed' => $reportFailed, 'configurationError' => $configurationError];
    }

    /**
     * View variables that depend on the active store, such as per-integration warnings; $store is null on the empty form.
     *
     * @return array<string, mixed>
     */
    protected function storeViewData(?Store $store): array
    {
        return [];
    }

    /** Whether the store lacks credentials for an integration the tool requires. */
    protected function missingCredentials(Store $store): bool
    {
        return ($this->tool()->requires(Integration::Shopify) && $store->missingShopifyCredentials())
            || ($this->tool()->requires(Integration::ShipStation) && $store->missingShipStationCredentials());
    }

    /**
     * Start and end date of a date-range form, defaulting to the last $defaultDays days.
     *
     * @return array{startDate: string, endDate: string}
     */
    protected function dateRangeValues(?FormRequest $request, int $defaultDays = self::DEFAULT_RANGE_DAYS): array
    {
        if ($request === null) {
            return ['startDate' => now()->subDays($defaultDays)->toDateString(), 'endDate' => now()->toDateString()];
        }
        [$startDate, $endDate] = $this->dateRange($request);

        return ['startDate' => $startDate, 'endDate' => $endDate];
    }

    protected function tool(): ReportTool
    {
        return app(ReportRegistry::class)->forController(static::class);
    }

    /** Resolving the form request authorizes and validates the current request. */
    protected function validatedRequest(): FormRequest
    {
        return app($this->request);
    }
}
