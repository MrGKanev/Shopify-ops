<?php

namespace App\Http\Controllers\Reports;

use App\Application\Reports\RunTagPolicyReport;
use App\Domain\Reports\TagPolicyAnalyzer;
use App\Http\Requests\DateRangeReportRequest;
use App\Models\Store;
use Illuminate\Foundation\Http\FormRequest;

class TagPolicyController extends StandardReportController
{
    protected string $report = RunTagPolicyReport::class;

    protected string $request = DateRangeReportRequest::class;

    protected string $view = 'reports.tag-policy';

    protected function formValues(?FormRequest $request): array
    {
        return $this->dateRangeValues($request);
    }

    protected function arguments(FormRequest $request, array $values, Store $store): array
    {
        return [$values['startDate'], $values['endDate'], $this->policy()];
    }

    /** Without configured rules there is nothing to audit, so the run is skipped as well. */
    protected function missingCredentials(Store $store): bool
    {
        return ! $this->isConfigured() || $store->missingShopifyCredentials();
    }

    /** The credentials warning is shown only when a policy is configured; otherwise the view explains the missing policy. */
    protected function storeViewData(?Store $store): array
    {
        $configured = $this->isConfigured();

        return ['configured' => $configured, 'configurationError' => $configured && ($store?->missingShopifyCredentials() ?? false)];
    }

    private function isConfigured(): bool
    {
        return app(TagPolicyAnalyzer::class)->hasRules($this->policy());
    }

    /** @return array<string, mixed> */
    private function policy(): array
    {
        $config = config('tag-policy', []);

        return is_array($config) ? $config : [];
    }
}
