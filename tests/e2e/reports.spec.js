import { test, expect } from '@playwright/test';
import { adminState, resetRateLimits, trackBrowserErrors } from './support.js';

test.use({ storageState: adminState });

/**
 * Every report with a run form. Shopify and ShipStation are unreachable in the E2E environment,
 * so a run must end in a readable error or an empty result, never an exception screen.
 */
const reports = [
    'active-shipstation-conflicts', 'address-changes', 'address-check', 'authorization-exposure', 'bundle-check',
    'carrier-performance', 'catalog-quality', 'consent-audit', 'country-mismatch', 'customer-ltv', 'discount-abuse',
    'disputes', 'duplicate-addresses', 'duplicate-orders', 'email-check', 'financial-exceptions', 'fraud-risk',
    'fulfilled-items', 'fulfillment-sla', 'gift-cards', 'high-value-no-phone', 'inventory-aging', 'inventory-forecast',
    'inventory-oversell', 'item-mismatch', 'no-tracking', 'note-flags', 'on-hold-stall', 'operational-digest',
    'order-contribution', 'order-edits', 'orphan-orders', 'partial-fulfillment', 'post-ship-address-changes',
    'product-completeness', 'product-sync', 'rate-shopping', 'refund-tracker', 'repeat-refunds', 'return-rma',
    'returned-items', 'run-audit', 'sales-reconciliation', 'same-ip', 'shipment-activity', 'shipment-aging',
    'shipment-movement', 'shipment-movement-monitor', 'shipped-unfulfilled', 'shipping-margin', 'sku-duplicates',
    'tag-audit', 'tag-policy', 'tax-audit', 'voided-shipments', 'zombie-products',
];

test.describe('report runs without network access', () => {
    test.beforeEach(() => resetRateLimits());

    for (const report of reports) {
        test(`${report} fails gracefully`, async ({ page }) => {
            const errors = trackBrowserErrors(page);
            const serverErrors = [];
            page.on('response', (response) => {
                if (response.status() >= 500 && new URL(response.url()).pathname.startsWith('/reports')) {
                    serverErrors.push(`${response.status()} ${response.url()}`);
                }
            });

            await page.goto(`/reports/${report}`);
            const form = page.locator(`form[method="POST"][action$="/reports/${report}"]`).first();
            await expect(form).toBeVisible();
            const submit = form.locator('button[type="submit"]').first();
            if (await submit.isDisabled()) {
                // Reports that need setup first (e.g. a tag policy) refuse to run until configured.
                await expect(page.locator('main')).not.toBeEmpty();
                return;
            }
            await submit.click();
            await page.waitForLoadState('load');

            await expect(page.getByText(/Internal Server Error|Whoops, looks like|ErrorException|TypeError/)).toHaveCount(0);
            expect(serverErrors).toEqual([]);
            expect(errors.filter((error) => !error.includes('Failed to load resource'))).toEqual([]);
        });
    }
});

test('the audit and search hubs together link to every report', async ({ page }) => {
    const hrefs = [];
    for (const hub of ['/reports', '/orders/lookup']) {
        await page.goto(hub);
        hrefs.push(...await page.locator('a[href*="/reports/"]').evaluateAll((links) => links.map((link) => new URL(link.href).pathname)));
    }
    const missing = reports.filter((report) => !hrefs.includes(`/reports/${report}`));

    expect(missing).toEqual([]);
});
