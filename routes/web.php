<?php

use App\Application\Reports\ReportRegistry;
use App\Http\Controllers\ActiveStoreController;
use App\Http\Controllers\Admin\ActionLogController;
use App\Http\Controllers\Admin\ApiHealthController;
use App\Http\Controllers\Admin\AppearanceSettingsController;
use App\Http\Controllers\Admin\BackupController;
use App\Http\Controllers\Admin\BackupVerificationController;
use App\Http\Controllers\Admin\BannedIpController;
use App\Http\Controllers\Admin\CacheFlushController;
use App\Http\Controllers\Admin\ConfigCheckController;
use App\Http\Controllers\Admin\DiscordRulesController;
use App\Http\Controllers\Admin\EmailRulesController;
use App\Http\Controllers\Admin\HealthIncidentController;
use App\Http\Controllers\Admin\OperationalHealthController;
use App\Http\Controllers\Admin\ReplenishmentController;
use App\Http\Controllers\Admin\ReportScheduleController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\ShipStationMonitoringController;
use App\Http\Controllers\Admin\SkuAliasController;
use App\Http\Controllers\Admin\SlackRulesController;
use App\Http\Controllers\Admin\StoreController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\WebhookEventController;
use App\Http\Controllers\Admin\WebhookHealthController;
use App\Http\Controllers\AuthenticatedSessionController;
use App\Http\Controllers\CarrierClaimController;
use App\Http\Controllers\CommandPaletteController;
use App\Http\Controllers\CustomerContextController;
use App\Http\Controllers\CustomerLookupController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\GlobalSearchController;
use App\Http\Controllers\GoogleAuthenticationController;
use App\Http\Controllers\IgnoredOrderController;
use App\Http\Controllers\ImportFreshnessController;
use App\Http\Controllers\InstallApplicationController;
use App\Http\Controllers\IssueWorkflowController;
use App\Http\Controllers\JobQueueController;
use App\Http\Controllers\McpClientController;
use App\Http\Controllers\McpQuickReportsController;
use App\Http\Controllers\McpSettingsController;
use App\Http\Controllers\MetafieldController;
use App\Http\Controllers\MetricsController;
use App\Http\Controllers\OperationalFieldController;
use App\Http\Controllers\OperationalIssueController;
use App\Http\Controllers\OperationsReviewController;
use App\Http\Controllers\OrderBatchLookupController;
use App\Http\Controllers\OrderComparisonController;
use App\Http\Controllers\OrderConsolidationController;
use App\Http\Controllers\OrderLookupController;
use App\Http\Controllers\OrderNoteController;
use App\Http\Controllers\OrderRemediationController;
use App\Http\Controllers\OrderTagSearchController;
use App\Http\Controllers\OrderTimelineController;
use App\Http\Controllers\OrderTrackingController;
use App\Http\Controllers\PackageDimensionsController;
use App\Http\Controllers\PackagingMaterialController;
use App\Http\Controllers\PackagingReportController;
use App\Http\Controllers\PackingSessionController;
use App\Http\Controllers\PackingSlipController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\PickListController;
use App\Http\Controllers\PreShipmentDriftController;
use App\Http\Controllers\PrintQueueController;
use App\Http\Controllers\PushLogController;
use App\Http\Controllers\PushToShipStationController;
use App\Http\Controllers\ReadinessController;
use App\Http\Controllers\Reports\RateShoppingController;
use App\Http\Controllers\Reports\RunAuditController;
use App\Http\Controllers\Reports\SalesReconciliationController;
use App\Http\Controllers\ReportTrendController;
use App\Http\Controllers\ReturnReceiptController;
use App\Http\Controllers\RunLogController;
use App\Http\Controllers\SavedReportController;
use App\Http\Controllers\ShippingBillingController;
use App\Http\Controllers\ShipStationWebhookController;
use App\Http\Controllers\ShopifyWebhookController;
use App\Http\Controllers\StatusController;
use App\Http\Controllers\TwoFactorSettingsController;
use App\Http\Middleware\EnsureInstallationAuthorized;
use Illuminate\Support\Facades\Route;

Route::get('/mcp/agent-profile.json', [McpSettingsController::class, 'profile'])->name('mcp.agent-profile');
Route::redirect('/', '/dashboard');
Route::get('/ready', ReadinessController::class)->middleware('throttle:health-probe')->name('ready');
Route::get('/status', StatusController::class)->middleware('throttle:health-probe')->name('status');
Route::get('/metrics', MetricsController::class)->name('metrics');
Route::post('/webhooks/shipstation/{store:slug}/{token}', ShipStationWebhookController::class)->middleware('throttle:webhooks')->name('webhooks.shipstation');

Route::post('/webhooks/shopify/{store:slug}', ShopifyWebhookController::class)->middleware('throttle:webhooks')->name('webhooks.shopify');
Route::middleware([EnsureInstallationAuthorized::class, 'throttle:installation'])->group(function (): void {
    Route::get('/install', [InstallApplicationController::class, 'create'])->name('install.create');
    Route::post('/install', [InstallApplicationController::class, 'store'])->name('install.store');
});

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])
        ->middleware('throttle:login')
        ->name('login.store');
    Route::get('/forgot-password', [PasswordResetController::class, 'create'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'store'])->middleware('throttle:password-reset')->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'edit'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'update'])->middleware('throttle:password-reset')->name('password.update');
    Route::get('/auth/google/redirect', [GoogleAuthenticationController::class, 'redirect'])->middleware('throttle:oauth')->name('auth.google.redirect');
    Route::get('/auth/google/callback', [GoogleAuthenticationController::class, 'callback'])->middleware('throttle:oauth')->name('auth.google.callback');
    if (app()->environment(['local', 'testing'])) {
        Route::post('/dev-login/{role}', [AuthenticatedSessionController::class, 'devLogin'])->whereIn('role', ['admin', 'operator'])->name('dev-login');
    }
});

Route::middleware('auth')->group(function (): void {
    Route::get('/security/two-factor', TwoFactorSettingsController::class)->middleware(['active.store', 'password.confirm'])->name('two-factor.settings');
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
    Route::post('/stores/{store}/active', ActiveStoreController::class)->name('stores.active');

    Route::middleware('active.store')->group(function (): void {
        Route::get('/dashboard', DashboardController::class)->name('dashboard');
        Route::get('/orders/lookup', OrderLookupController::class)->name('orders.lookup');
        Route::middleware('can:run-audits')->group(function (): void {
            Route::get('/orders/remediation', [OrderRemediationController::class, 'create'])->name('orders.remediation.create');
            Route::post('/orders/remediation/preview', [OrderRemediationController::class, 'preview'])->middleware('throttle:push-order')->name('orders.remediation.preview');
            Route::post('/orders/remediation/confirm', [OrderRemediationController::class, 'store'])->middleware('throttle:push-order')->name('orders.remediation.store');
            Route::get('/orders/remediation/{group}', [OrderRemediationController::class, 'show'])->whereUuid('group')->name('orders.remediation.show');
        });
        Route::get('/orders/push', [PushToShipStationController::class, 'create'])->middleware('can:run-audits')->name('orders.push.create');
        Route::post('/orders/push', [PushToShipStationController::class, 'preview'])->middleware(['can:run-audits', 'throttle:push-order'])->name('orders.push.preview');
        Route::post('/orders/customs-check', [PushToShipStationController::class, 'customs'])->middleware(['can:run-audits', 'throttle:push-order'])->name('orders.customs.check');
        Route::post('/orders/push/confirm', [PushToShipStationController::class, 'store'])->middleware(['can:run-audits', 'throttle:push-order'])->name('orders.push.store');
        Route::post('/orders/note', [OrderNoteController::class, 'update'])->middleware(['can:run-audits', 'throttle:push-order'])->name('orders.note.update');
        Route::get('/orders/spot-check', [OrderBatchLookupController::class, 'create'])->name('orders.spot-check');
        Route::post('/orders/spot-check', [OrderBatchLookupController::class, 'store'])
            ->middleware('throttle:spot-check')
            ->name('orders.spot-check.store');
        Route::get('/orders/compare', OrderComparisonController::class)->name('orders.compare');
        Route::get('/orders/timeline', OrderTimelineController::class)->name('orders.timeline');
        Route::get('/orders/tracking', [OrderTrackingController::class, 'create'])->name('orders.tracking');
        Route::post('/orders/tracking', [OrderTrackingController::class, 'store'])->middleware('throttle:tracking')->name('orders.tracking.store');
        Route::get('/orders/packing-slip', [PackingSlipController::class, 'create'])->name('orders.packing-slip');
        Route::post('/orders/packing-slip', [PackingSlipController::class, 'store'])->middleware('throttle:packing-slip')->name('orders.packing-slip.store');
        Route::get('/orders/tag-search', [OrderTagSearchController::class, 'create'])->name('orders.tag-search');
        Route::post('/orders/tag-search', [OrderTagSearchController::class, 'store'])->middleware('throttle:tag-search')->name('orders.tag-search.store');
        Route::get('/customers/lookup', [CustomerLookupController::class, 'create'])->name('customers.lookup');
        Route::post('/customers/lookup', [CustomerLookupController::class, 'store'])->middleware('throttle:audit-report')->name('customers.lookup.store');
        Route::get('/metafields', [MetafieldController::class, 'create'])->name('metafields.index');
        Route::get('/search', GlobalSearchController::class)->middleware('can:run-audits')->name('global-search');
        Route::get('/command-palette', CommandPaletteController::class)->middleware(['can:run-audits', 'throttle:command-palette'])->name('command-palette');
        Route::post('/metafields/search', [MetafieldController::class, 'search'])->middleware('throttle:audit-report')->name('metafields.search');
        Route::post('/metafields/lookup', [MetafieldController::class, 'lookup'])->middleware('throttle:audit-report')->name('metafields.lookup');
        Route::get('/ignored-orders', [IgnoredOrderController::class, 'index'])->middleware('can:run-audits')->name('ignored-orders.index');
        Route::post('/ignored-orders', [IgnoredOrderController::class, 'store'])->middleware('can:run-audits')->name('ignored-orders.store');
        Route::post('/ignored-orders/import', [IgnoredOrderController::class, 'import'])->middleware('can:run-audits')->name('ignored-orders.import');
        Route::post('/ignored-orders/bulk', [IgnoredOrderController::class, 'bulkStore'])->middleware('can:run-audits')->name('ignored-orders.bulk-store');
        Route::delete('/ignored-orders', [IgnoredOrderController::class, 'bulkDestroy'])->middleware('can:run-audits')->name('ignored-orders.bulk-destroy');
        Route::delete('/ignored-orders/{ignoredOrder}', [IgnoredOrderController::class, 'destroy'])->middleware('can:run-audits')->name('ignored-orders.destroy');
        Route::get('/push-logs', PushLogController::class)->name('push-logs.index');
        Route::get('/issues/import-freshness', [ImportFreshnessController::class, 'show'])->middleware(['can:run-audits', 'throttle:packing-slip'])->name('operational-issues.import-freshness');
        Route::put('/issues/import-freshness', [ImportFreshnessController::class, 'updateGrace'])->middleware('can:run-audits')->name('operational-issues.import-freshness.update');
        Route::middleware('can:run-audits')->group(function (): void {
            Route::get('/mcp/quick-reports/{report?}', McpQuickReportsController::class)
                ->whereIn('report', ['briefing', 'package-evidence', 'archive-refresh', 'recent-orders', 'weekly-trends', 'klaviyo-weekly', 'stalled-shipments', 'billing-discrepancies', 'catalog-changes', 'orders-needing-attention', 'return-reconciliation', 'delayed-refreshes', 'duplicate-shipment-charges',
                    'voided-labels-without-credit', 'post-push-changes', 'carrier-service-delays', 'klaviyo-report-gaps', 'catalog-market-differences',
                    'packed-awaiting-handoff', 'expensive-shipments', 'refunds-without-receipt', 'klaviyo-flows-needing-review', 'catalog-sale-issues'])
                ->middleware('throttle:mcp-quick-reports')->name('mcp-quick-reports.index');
            Route::get('/mcp/settings', [McpSettingsController::class, 'index'])->name('mcp-settings.index');
            Route::post('/mcp/tokens', [McpSettingsController::class, 'store'])->middleware('password.confirm')->name('mcp-settings.tokens.store');
            Route::delete('/mcp/tokens/{token}', [McpSettingsController::class, 'destroy'])->whereNumber('token')->name('mcp-settings.tokens.destroy');
            Route::post('/mcp/connections', [McpClientController::class, 'store'])->name('mcp-client.store');
            Route::get('/mcp/connections/{connection}', [McpClientController::class, 'show'])->whereNumber('connection')->name('mcp-client.show');
            Route::post('/mcp/connections/{connection}/connect', [McpClientController::class, 'connect'])->whereNumber('connection')->middleware('throttle:mcp-connect')->name('mcp-client.connect');
            Route::get('/mcp/connections/{connection}/callback', [McpClientController::class, 'callback'])->whereNumber('connection')->name('mcp-client.callback');
            Route::post('/mcp/connections/{connection}/preview', [McpClientController::class, 'preview'])->whereNumber('connection')->middleware('throttle:mcp-preview')->name('mcp-client.preview');
            Route::post('/mcp/connections/{connection}/call', [McpClientController::class, 'call'])->whereNumber('connection')->middleware('throttle:mcp-call')->name('mcp-client.call');
            Route::delete('/mcp/connections/{connection}', [McpClientController::class, 'destroy'])->whereNumber('connection')->name('mcp-client.destroy');
            Route::get('/operations/review', OperationsReviewController::class)->name('operations.review');
            Route::get('/packing', [PackingSessionController::class, 'index'])->name('packing.index');
            Route::post('/packing', [PackingSessionController::class, 'store'])->middleware('throttle:packing-slip')->name('packing.store');
            Route::get('/packing/{session}', [PackingSessionController::class, 'show'])->whereNumber('session')->name('packing.show');
            Route::post('/packing/{session}/scans', [PackingSessionController::class, 'scan'])->whereNumber('session')->name('packing.scan');
            Route::post('/packing/{session}/measurements', [PackingSessionController::class, 'measure'])->whereNumber('session')->name('packing.measure');
            Route::get('/warehouse-receipts', [ReturnReceiptController::class, 'index'])->name('warehouse-receipts.index');
            Route::post('/warehouse-receipts', [ReturnReceiptController::class, 'store'])->name('warehouse-receipts.store');
            Route::post('/warehouse-receipts/{receipt}/reverse', [ReturnReceiptController::class, 'reverse'])->whereNumber('receipt')->name('warehouse-receipts.reverse');
            Route::post('/packing/{session}/verify', [PackingSessionController::class, 'verify'])->whereNumber('session')->middleware('throttle:packing-slip')->name('packing.verify');
            Route::get('/issues/{issue}', [OperationalIssueController::class, 'show'])->whereNumber('issue')->name('operational-issues.show');
            Route::put('/issues/{issue}/work-card', [OperationalIssueController::class, 'workCard'])->whereNumber('issue')->name('operational-issues.work-card');
            Route::post('/issues/{issue}/comments', [OperationalIssueController::class, 'comment'])->whereNumber('issue')->middleware('throttle:issue-comments')->name('operational-issues.comments');
            Route::post('/issues/alerts/{alert}/read', [OperationalIssueController::class, 'readAlert'])->whereUuid('alert')->name('operational-issues.alerts.read');
        });
        Route::get('/issues', [OperationalIssueController::class, 'index'])->middleware('can:run-audits')->name('operational-issues.index');
        Route::put('/issues/{issue}', [OperationalIssueController::class, 'update'])->whereNumber('issue')->middleware('can:run-audits')->name('operational-issues.update');
        Route::get('/run-logs', RunLogController::class)->name('run-logs.index');
        Route::middleware('can:run-audits')->group(function (): void {
            Route::get('/shipping-billing', [ShippingBillingController::class, 'index'])->name('shipping-billing.index');
            Route::get('/shipping-billing/export', [ShippingBillingController::class, 'export'])->name('shipping-billing.export');
            Route::get('/shipping-billing/template', [ShippingBillingController::class, 'template'])->name('shipping-billing.template');
            Route::post('/shipping-billing/preview', [ShippingBillingController::class, 'preview'])->middleware('throttle:audit-report')->name('shipping-billing.preview');
            Route::post('/shipping-billing/import', [ShippingBillingController::class, 'store'])->middleware('throttle:audit-report')->name('shipping-billing.store');
            Route::put('/shipping-billing/{entry}', [ShippingBillingController::class, 'update'])->whereNumber('entry')->name('shipping-billing.update');
        });
        Route::get('/saved-reports', [SavedReportController::class, 'index'])->middleware('can:run-audits')->name('saved-reports.index');
        Route::get('/report-trends', ReportTrendController::class)->middleware('can:run-audits')->name('report-trends.index');
        Route::get('/saved-reports/{report}', [SavedReportController::class, 'show'])->whereNumber('report')->middleware('can:run-audits')->name('saved-reports.show');
        Route::get('/saved-reports/{report}/export', [SavedReportController::class, 'export'])->whereNumber('report')->middleware('can:run-audits')->name('saved-reports.export');
        Route::get('/jobs', [JobQueueController::class, 'index'])->middleware('can:run-audits')->name('jobs.index');
        Route::get('/print-queue', [PrintQueueController::class, 'index'])->middleware('can:run-audits')->name('print-queue.index');
        Route::post('/print-queue', [PrintQueueController::class, 'store'])->middleware('can:run-audits')->name('print-queue.store');
        Route::get('/print-queue/pick-list', [PickListController::class, 'show'])->middleware(['can:run-audits', 'throttle:packing-slip'])->name('print-queue.pick-list');
        Route::get('/print-queue/pick-list/export', [PickListController::class, 'export'])->middleware(['can:run-audits', 'throttle:packing-slip'])->name('print-queue.pick-list.export');
        Route::get('/print-queue/pick-list/snapshots/{snapshot}', [PickListController::class, 'showSnapshot'])->whereNumber('snapshot')->middleware(['can:run-audits', 'throttle:packing-slip'])->name('print-queue.pick-list.snapshots.show');
        Route::get('/print-queue/pick-list/snapshots/{snapshot}/export', [PickListController::class, 'exportSnapshot'])->whereNumber('snapshot')->middleware(['can:run-audits', 'throttle:packing-slip'])->name('print-queue.pick-list.snapshots.export');
        Route::get('/print-queue/customer-context', [CustomerContextController::class, 'show'])->middleware(['can:run-audits', 'throttle:packing-slip'])->name('print-queue.customer-context');
        Route::get('/print-queue/consolidation', [OrderConsolidationController::class, 'show'])->middleware(['can:run-audits', 'throttle:packing-slip'])->name('print-queue.consolidation');
        Route::get('/print-queue/consolidation/export', [OrderConsolidationController::class, 'export'])->middleware(['can:run-audits', 'throttle:packing-slip'])->name('print-queue.consolidation.export');
        Route::post('/print-queue/consolidation/decisions', [OrderConsolidationController::class, 'decide'])->middleware('can:run-audits')->name('print-queue.consolidation.decide');
        Route::get('/print-queue/drift-audit', [PreShipmentDriftController::class, 'show'])->middleware(['can:run-audits', 'throttle:packing-slip'])->name('print-queue.drift-audit');
        Route::get('/print-queue/dimensions', [PackageDimensionsController::class, 'show'])->middleware(['can:run-audits', 'throttle:packing-slip'])->name('print-queue.dimensions');
        Route::post('/print-queue/drift-audit/reviews', [PreShipmentDriftController::class, 'review'])->middleware('can:run-audits')->name('print-queue.drift-audit.review');
        Route::post('/print-queue/customer-context/filters', [CustomerContextController::class, 'storeFilter'])->middleware('can:run-audits')->name('print-queue.customer-context.filters.store');
        Route::delete('/print-queue/customer-context/filters/{filter}', [CustomerContextController::class, 'destroyFilter'])->whereNumber('filter')->middleware('can:run-audits')->name('print-queue.customer-context.filters.destroy');
        Route::get('/operational-fields', [OperationalFieldController::class, 'index'])->middleware(['can:run-audits', 'throttle:packing-slip'])->name('operational-fields.index');
        Route::get('/operational-fields/export', [OperationalFieldController::class, 'export'])->middleware(['can:run-audits', 'throttle:packing-slip'])->name('operational-fields.export');
        Route::post('/operational-fields', [OperationalFieldController::class, 'store'])->middleware('can:run-audits')->name('operational-fields.store');
        Route::delete('/operational-fields/{field}', [OperationalFieldController::class, 'destroy'])->whereNumber('field')->middleware('can:run-audits')->name('operational-fields.destroy');
        Route::post('/operational-fields/filters', [OperationalFieldController::class, 'storeFilter'])->middleware('can:run-audits')->name('operational-fields.filters.store');
        Route::delete('/operational-fields/filters/{filter}', [OperationalFieldController::class, 'destroyFilter'])->whereNumber('filter')->middleware('can:run-audits')->name('operational-fields.filters.destroy');
        Route::get('/carrier-claims', [CarrierClaimController::class, 'index'])->middleware('can:run-audits')->name('carrier-claims.index');
        Route::get('/carrier-claims/create', [CarrierClaimController::class, 'create'])->middleware('can:run-audits')->name('carrier-claims.create');
        Route::get('/carrier-claims/export', [CarrierClaimController::class, 'export'])->middleware(['can:run-audits', 'throttle:packing-slip'])->name('carrier-claims.export');
        Route::post('/carrier-claims', [CarrierClaimController::class, 'store'])->middleware('can:run-audits')->name('carrier-claims.store');
        Route::post('/carrier-claims/policies', [CarrierClaimController::class, 'storePolicy'])->middleware('can:run-audits')->name('carrier-claims.policies.store');
        Route::delete('/carrier-claims/policies/{policy}', [CarrierClaimController::class, 'destroyPolicy'])->whereNumber('policy')->middleware('can:run-audits')->name('carrier-claims.policies.destroy');
        Route::get('/carrier-claims/{claim}', [CarrierClaimController::class, 'show'])->whereNumber('claim')->middleware('can:run-audits')->name('carrier-claims.show');
        Route::put('/carrier-claims/{claim}', [CarrierClaimController::class, 'update'])->whereNumber('claim')->middleware('can:run-audits')->name('carrier-claims.update');
        Route::post('/carrier-claims/{claim}/payments', [CarrierClaimController::class, 'storePayment'])->whereNumber('claim')->middleware('can:run-audits')->name('carrier-claims.payments.store');
        Route::post('/carrier-claims/{claim}/communications', [CarrierClaimController::class, 'storeCommunication'])->whereNumber('claim')->middleware('can:run-audits')->name('carrier-claims.communications.store');
        Route::post('/carrier-claims/{claim}/documents', [CarrierClaimController::class, 'storeDocument'])->whereNumber('claim')->middleware('can:run-audits')->name('carrier-claims.documents.store');
        Route::get('/carrier-claims/{claim}/documents/{document}', [CarrierClaimController::class, 'downloadDocument'])->whereNumber(['claim', 'document'])->middleware(['can:run-audits', 'throttle:packing-slip'])->name('carrier-claims.documents.download');
        Route::delete('/carrier-claims/{claim}/documents/{document}', [CarrierClaimController::class, 'destroyDocument'])->whereNumber(['claim', 'document'])->middleware('can:run-audits')->name('carrier-claims.documents.destroy');
        Route::middleware('can:run-audits')->group(function (): void {
            Route::get('/packaging', [PackagingMaterialController::class, 'index'])->name('packaging.index');
            Route::post('/packaging', [PackagingMaterialController::class, 'store'])->name('packaging.store');
            Route::get('/packaging/report', [PackagingReportController::class, 'show'])->name('packaging.report');
            Route::get('/packaging/report/export', [PackagingReportController::class, 'export'])->middleware('throttle:packing-slip')->name('packaging.report.export');
            Route::get('/packaging/{material}', [PackagingMaterialController::class, 'show'])->whereNumber('material')->name('packaging.show');
            Route::put('/packaging/{material}', [PackagingMaterialController::class, 'update'])->whereNumber('material')->name('packaging.update');
            Route::put('/packaging/{material}/recipes', [PackagingMaterialController::class, 'saveRecipe'])->whereNumber('material')->name('packaging.recipes.save');
            Route::put('/packaging/{material}/levels', [PackagingMaterialController::class, 'updateLevel'])->whereNumber('material')->name('packaging.levels.update');
            Route::post('/packaging/{material}/entries', [PackagingMaterialController::class, 'storeEntry'])->whereNumber('material')->name('packaging.entries.store');
            Route::post('/packaging/{material}/entries/{entry}/reverse', [PackagingMaterialController::class, 'reverseEntry'])->whereNumber(['material', 'entry'])->name('packaging.entries.reverse');
        });
        Route::post('/print-queue/pick-list/templates', [PickListController::class, 'store'])->middleware('can:run-audits')->name('print-queue.pick-list.templates.store');
        Route::post('/print-queue/pick-list/snapshots', [PickListController::class, 'storeSnapshot'])->middleware(['can:run-audits', 'throttle:packing-slip'])->name('print-queue.pick-list.snapshots.store');
        Route::delete('/print-queue/pick-list/snapshots/{snapshot}', [PickListController::class, 'destroySnapshot'])->whereNumber('snapshot')->middleware('can:run-audits')->name('print-queue.pick-list.snapshots.destroy');
        Route::delete('/print-queue/pick-list/templates/{template}', [PickListController::class, 'destroy'])->whereNumber('template')->middleware('can:run-audits')->name('print-queue.pick-list.templates.destroy');
        Route::delete('/print-queue', [PrintQueueController::class, 'clear'])->middleware('can:run-audits')->name('print-queue.clear');
        Route::delete('/print-queue/{item}', [PrintQueueController::class, 'destroy'])->whereNumber('item')->middleware('can:run-audits')->name('print-queue.destroy');
        Route::post('/jobs/failed/{uuid}/retry', [JobQueueController::class, 'retry'])->middleware('can:manage-administration')->name('jobs.retry');
        Route::delete('/jobs/failed/{uuid}', [JobQueueController::class, 'destroy'])->middleware('can:manage-administration')->name('jobs.destroy');
        Route::middleware('can:run-audits')->group(function (): void {
            Route::get('/reports/rate-shopping', [RateShoppingController::class, 'create'])->name('reports.rate-shopping');
            Route::post('/reports/rate-shopping', [RateShoppingController::class, 'store'])->middleware('throttle:audit-report')->name('reports.rate-shopping.store');
            Route::get('/reports/rate-shopping/{snapshot}', [RateShoppingController::class, 'show'])->whereNumber('snapshot')->name('reports.rate-shopping.result');
            Route::post('/reports/rate-shopping/{snapshot}/select', [RateShoppingController::class, 'select'])->whereNumber('snapshot')->middleware('throttle:push-order')->name('rate-quote-selections.store');
            Route::post('/reports/sales-reconciliation/period', [SalesReconciliationController::class, 'period'])
                ->middleware('throttle:audit-report')->name('reports.sales-reconciliation-period.store');
            Route::get('/reports/sales-reconciliation/period/result', [SalesReconciliationController::class, 'period'])
                ->name('reports.sales-reconciliation-period.result');
            Route::post('/reports/sales-reconciliation/reviews', [SalesReconciliationController::class, 'review'])
                ->middleware('throttle:audit-report')->name('sales-reconciliation.reviews.store');
            Route::view('/reports', 'reports.index')->name('audits.index');
            Route::get('/reports/run-audit', [RunAuditController::class, 'create'])->name('reports.run-audit');
            Route::post('/reports/run-audit', [RunAuditController::class, 'store'])->middleware('throttle:audit-report')->name('reports.run-audit.store');
            Route::post('/reports/run-audit/queue', [RunAuditController::class, 'queue'])->middleware('throttle:audit-report')->name('reports.run-audit.queue');
            /**
             * Every report in the tool registry (config/reports.php) exposes the same create/store pair,
             * a GET result URL that shows a queued run by its parameters, plus an export endpoint when
             * the controller implements one. Run Audit declares its own routes above.
             */
            foreach (app(ReportRegistry::class)->routedTools() as $tool) {
                $slug = $tool->slug;
                $controller = $tool->controller;
                Route::get("/reports/{$slug}", [$controller, 'create'])->name("reports.{$slug}");
                Route::post("/reports/{$slug}", [$controller, 'store'])->middleware('throttle:audit-report')->name("reports.{$slug}.store");
                Route::get("/reports/{$slug}/result", [$controller, 'store'])->name("reports.{$slug}.result");
                if ($tool->hasExport()) {
                    Route::post("/reports/{$slug}/export", [$controller, 'export'])->middleware('throttle:audit-report')->name("reports.{$slug}.export");
                }
            }
        });

        Route::prefix('admin')
            ->name('admin.')
            ->middleware('can:manage-administration')
            ->group(function (): void {
                Route::get('/issue-workflows', [IssueWorkflowController::class, 'index'])->name('issue-workflows.index');
                Route::post('/issue-workflows', [IssueWorkflowController::class, 'store'])->name('issue-workflows.store');
                Route::delete('/issue-workflows/{rule}', [IssueWorkflowController::class, 'destroy'])->whereNumber('rule')->name('issue-workflows.destroy');
                Route::get('/api-health', [ApiHealthController::class, 'show'])->name('api-health');
                Route::get('/settings', SettingsController::class)->name('settings');
                Route::get('/sku-aliases', [SkuAliasController::class, 'edit'])->name('sku-aliases.edit');
                Route::put('/sku-aliases', [SkuAliasController::class, 'update'])->name('sku-aliases.update');
                Route::get('/replenishment', [ReplenishmentController::class, 'index'])->name('replenishment.index');
                Route::post('/replenishment/suppliers', [ReplenishmentController::class, 'storeSupplier'])->name('replenishment.suppliers.store');
                Route::delete('/replenishment/suppliers/{supplier}', [ReplenishmentController::class, 'destroySupplier'])->whereNumber('supplier')->name('replenishment.suppliers.destroy');
                Route::post('/replenishment/items', [ReplenishmentController::class, 'storeItem'])->name('replenishment.items.store');
                Route::post('/replenishment/items/import', [ReplenishmentController::class, 'import'])->name('replenishment.items.import');
                Route::delete('/replenishment/items/{item}', [ReplenishmentController::class, 'destroyItem'])->whereNumber('item')->name('replenishment.items.destroy');
                Route::post('/replenishment/inbound', [ReplenishmentController::class, 'storeInbound'])->name('replenishment.inbound.store');
                Route::post('/replenishment/inbound/{inbound}/receive', [ReplenishmentController::class, 'receiveInbound'])->whereNumber('inbound')->name('replenishment.inbound.receive');
                Route::delete('/replenishment/inbound/{inbound}', [ReplenishmentController::class, 'destroyInbound'])->whereNumber('inbound')->name('replenishment.inbound.destroy');
                Route::get('/report-schedules', [ReportScheduleController::class, 'index'])->name('report-schedules.index');
                Route::get('/report-schedules/create', [ReportScheduleController::class, 'create'])->name('report-schedules.create');
                Route::post('/report-schedules', [ReportScheduleController::class, 'store'])->name('report-schedules.store');
                Route::get('/report-schedules/{schedule}/edit', [ReportScheduleController::class, 'edit'])->whereNumber('schedule')->name('report-schedules.edit');
                Route::put('/report-schedules/{schedule}', [ReportScheduleController::class, 'update'])->whereNumber('schedule')->name('report-schedules.update');
                Route::post('/report-schedules/{schedule}/toggle', [ReportScheduleController::class, 'toggle'])->whereNumber('schedule')->name('report-schedules.toggle');
                Route::post('/report-schedules/{schedule}/run', [ReportScheduleController::class, 'run'])->whereNumber('schedule')->middleware('throttle:audit-report')->name('report-schedules.run');
                Route::get('/report-schedules/{schedule}/runs/{run}', [ReportScheduleController::class, 'result'])->whereNumber(['schedule', 'run'])->name('report-schedules.result');
                Route::put('/appearance', [AppearanceSettingsController::class, 'update'])->name('appearance.update');
                Route::get('/config-check', ConfigCheckController::class)->name('config-check');
                Route::post('/stores/{store}/shipstation-monitoring', ShipStationMonitoringController::class)->middleware('throttle:api-health')->name('stores.shipstation-monitoring');
                Route::get('/webhook-health', WebhookHealthController::class)->name('webhook-health');
                Route::post('/webhook-health/register', [WebhookHealthController::class, 'store'])->middleware('throttle:api-health')->name('webhook-health.register');
                Route::delete('/webhook-health', [WebhookHealthController::class, 'destroy'])->middleware('throttle:api-health')->name('webhook-health.destroy');
                Route::get('/webhook-events', WebhookEventController::class)->name('webhook-events');
                Route::post('/webhook-events/{event}/retry', [WebhookEventController::class, 'retry'])->whereNumber('event')->name('webhook-events.retry');
                Route::get('/slack-rules', [SlackRulesController::class, 'edit'])->name('slack-rules.edit');
                Route::put('/slack-rules', [SlackRulesController::class, 'update'])->name('slack-rules.update');
                Route::get('/discord-rules', [DiscordRulesController::class, 'edit'])->name('discord-rules.edit');
                Route::put('/discord-rules', [DiscordRulesController::class, 'update'])->name('discord-rules.update');
                Route::get('/email-rules', [EmailRulesController::class, 'edit'])->name('email-rules.edit');
                Route::put('/email-rules', [EmailRulesController::class, 'update'])->name('email-rules.update');
                Route::get('/action-log', ActionLogController::class)->name('action-log');
                Route::get('/banned-ips', [BannedIpController::class, 'index'])->name('banned-ips.index');
                Route::delete('/banned-ips', [BannedIpController::class, 'destroy'])->name('banned-ips.destroy');
                Route::get('/backups', [BackupController::class, 'index'])->name('backups.index');
                Route::post('/backups', [BackupController::class, 'store'])->middleware('throttle:api-health')->name('backups.store');
                Route::post('/backups/restore', [BackupController::class, 'restore'])->middleware(['password.confirm', 'throttle:api-health'])->name('backups.restore');
                Route::post('/backups/restore/resume', [BackupController::class, 'resume'])->middleware(['password.confirm', 'throttle:api-health'])->name('backups.restore.resume');
                Route::post('/backups/verify', BackupVerificationController::class)->middleware('throttle:api-health')->name('backups.verify');
                Route::get('/backups/download/{path}', [BackupController::class, 'download'])->where('path', '.*')->middleware('password.confirm')->name('backups.download');
                Route::get('/health', OperationalHealthController::class)->name('health');
                Route::get('/health/incidents', HealthIncidentController::class)->name('health-incidents');
                Route::post('/api-health', [ApiHealthController::class, 'check'])->middleware('throttle:api-health')->name('api-health.check');
                Route::post('/api-health/test-email', [ApiHealthController::class, 'sendTestEmail'])->middleware('throttle:api-health')->name('api-health.test-email');
                Route::post('/api-health/test-slack', [ApiHealthController::class, 'sendTestSlack'])->middleware('throttle:api-health')->name('api-health.test-slack');
                Route::post('/api-health/test-discord', [ApiHealthController::class, 'sendTestDiscord'])->middleware('throttle:api-health')->name('api-health.test-discord');
                Route::resource('stores', StoreController::class)->except(['show', 'destroy']);
                Route::resource('users', UserController::class)->except(['show', 'destroy'])->middlewareFor(['store', 'update'], 'password.confirm');
                Route::post('/cache/flush', CacheFlushController::class)->name('cache.flush');
            });
    });
});
