import { test, expect } from '@playwright/test';
import { adminState, acceptNextConfirm, resetRateLimits, trackBrowserErrors, uniqueSuffix } from './support.js';

test.use({ storageState: adminState });

const noCrash = async (page) => expect(page.getByText(/Internal Server Error|Whoops, looks like/)).toHaveCount(0);

test.describe('warehouse receipts', () => {
    test('a receipt with IDs that are not Shopify IDs is refused field by field', async ({ page }) => {
        await page.goto('/warehouse-receipts');
        await page.getByLabel('Receipt reference').fill(`E2E-${uniqueSuffix()}`);
        await page.getByLabel('Shopify Return ID').fill('return-1');
        await page.getByLabel('Shopify fulfillment line ID').fill('line-1');
        await page.getByLabel('Shopify location ID').fill('location-1');
        await page.getByLabel('Received quantity').fill('1');
        await page.getByRole('button', { name: 'Record receipt' }).click();

        await noCrash(page);
        await expect(page.locator('#receipt-return_gid')).toHaveAttribute('aria-invalid', 'true');
    });

    test('a receipt for a return Shopify cannot confirm fails gracefully', async ({ page }) => {
        await page.goto('/warehouse-receipts');
        await page.getByLabel('Receipt reference').fill(`E2E-${uniqueSuffix()}`);
        await page.getByLabel('Shopify Return ID').fill('gid://shopify/Return/100');
        await page.getByLabel('Shopify fulfillment line ID').fill('gid://shopify/FulfillmentLineItem/200');
        await page.getByLabel('Shopify location ID').fill('gid://shopify/Location/300');
        await page.getByLabel('Received quantity').fill('1');
        await page.getByRole('button', { name: 'Record receipt' }).click();

        await noCrash(page);
        await expect(page).toHaveURL(/\/warehouse-receipts/);
    });
});

test.describe('import freshness', () => {
    test('the grace window is saved', async ({ page }) => {
        resetRateLimits();
        await page.goto('/issues/import-freshness');
        await page.getByLabel('Hours').fill('36');
        await page.getByRole('button', { name: 'Save grace window' }).click();
        await noCrash(page);

        await page.goto('/issues/import-freshness');
        await expect(page.getByLabel('Hours')).toHaveValue('36');
    });

    test('a grace window outside 1 to 720 hours is refused', async ({ page }) => {
        resetRateLimits();
        await page.goto('/issues/import-freshness');
        await page.getByLabel('Hours').evaluate((input) => { input.removeAttribute('max'); input.value = '9999'; });
        await page.getByRole('button', { name: 'Save grace window' }).click();
        await noCrash(page);
        await expect(page.locator('p.text-red-600, p.text-red-400, [role="alert"]').first()).toBeVisible();
    });
});

test.describe('print queue customer context', () => {
    test('a saved filter is created and deleted', async ({ page }) => {
        const name = `E2E context ${uniqueSuffix()}`;
        await page.goto('/print-queue/customer-context');
        const form = page.locator('form[action$="/customer-context/filters"]');
        await form.getByLabel('Filter name').fill(name);
        await form.locator('button[type="submit"]').click();
        await noCrash(page);
        await expect(page.locator('main')).toContainText(name);

        acceptNextConfirm(page);
        await page.locator('form[data-confirm="Delete this saved filter?"] button').first().click();
        await noCrash(page);
        await expect(page.locator('main')).not.toContainText(name);
    });
});

test.describe('job queue', () => {
    test('a failed job is retried and another is forgotten', async ({ page }) => {
        await page.goto('/jobs');
        const retryRow = page.locator('tr', { hasText: 'E2E retry job' });
        await expect(retryRow).toBeVisible();
        await retryRow.getByRole('button', { name: 'Retry' }).click();
        await noCrash(page);
        await expect(page.locator('tr', { hasText: 'E2E retry job' })).toHaveCount(0);

        acceptNextConfirm(page);
        await page.locator('tr', { hasText: 'E2E forget job' }).getByRole('button', { name: 'Forget' }).click();
        await noCrash(page);
        await expect(page.locator('tr', { hasText: 'E2E forget job' })).toHaveCount(0);
    });
});

test.describe('history pages', () => {
    for (const path of ['/run-logs', '/push-logs', '/report-trends', '/saved-reports', '/operations/review', '/admin/action-log', '/admin/health', '/admin/config-check', '/admin/health/incidents', '/admin/webhook-health']) {
        test(`${path} renders and its filters submit`, async ({ page }) => {
            const errors = trackBrowserErrors(page);
            await page.goto(path);
            await noCrash(page);
            const filter = page.locator('main form[method="GET"]').first();
            if (await filter.count()) {
                await filter.locator('button[type="submit"]').first().click();
                await page.waitForLoadState('load');
                await noCrash(page);
            }
            expect(errors.filter((error) => !error.includes('Failed to load resource'))).toEqual([]);
        });
    }

    test('the operator action log records an ignored order', async ({ page }) => {
        const orderNumber = uniqueSuffix();
        await page.goto('/ignored-orders');
        await page.getByLabel('Order number').fill(orderNumber);
        await page.getByRole('button', { name: 'Ignore order' }).click();
        await expect(page.getByText(`Order #${orderNumber} is ignored.`)).toBeVisible();

        await page.goto('/admin/action-log?category=operator');
        await expect(page.locator('tr', { hasText: orderNumber }).first()).toBeVisible();
    });
});

test.describe('mobile layout', () => {
    test.use({ viewport: { width: 390, height: 844 } });

    for (const path of ['/dashboard', '/issues', '/ignored-orders', '/carrier-claims', '/packaging', '/reports', '/orders/lookup', '/admin/settings', '/admin/users', '/print-queue', '/admin/report-schedules', '/admin/webhook-health', '/jobs', '/mcp/settings', '/packaging/report']) {
        test(`${path} does not scroll sideways on a phone`, async ({ page }) => {
            await page.goto(path);
            const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
            expect(overflow, `${path} is ${overflow}px wider than the screen`).toBeLessThanOrEqual(1);
        });
    }
});
