import { test, expect } from '@playwright/test';
import { adminState, acceptNextConfirm, downloadText, resetRateLimits, uniqueSuffix } from './support.js';

test.use({ storageState: adminState });

test.describe('packaging materials', () => {
    test('stock entries are recorded, reversed and reported', async ({ page }) => {
        await page.goto('/packaging');
        await page.getByRole('link', { name: 'Seeded mailer' }).first().click();
        await expect(page.getByRole('heading', { level: 1 })).toHaveText('Seeded mailer');

        await page.getByLabel('Entry type').selectOption({ label: 'Receipt' });
        await page.getByLabel('Location', { exact: true }).fill('Warehouse');
        await page.getByLabel('Quantity').fill('25');
        await page.getByLabel('Note', { exact: true }).fill('E2E delivery');
        await page.getByLabel('I confirm this matches what physically happened.').check();
        await page.getByRole('button', { name: 'Record entry' }).click();
        await expect(page.getByRole('alert').first()).toBeVisible();
        const entry = page.locator('tr', { hasText: 'E2E delivery' });
        await expect(entry).toBeVisible();

        await entry.getByLabel('Reason').fill('Entered twice');
        await entry.getByRole('button', { name: 'Reverse' }).click();
        await expect(page.locator('tr', { hasText: 'Entered twice' }).first()).toBeVisible();

        await page.getByLabel('Package type').fill('Small box');
        await page.getByLabel('Units per package').fill('2');
        await page.getByRole('button', { name: 'Save recipe' }).click();
        await expect(page.getByText('Small box').first()).toBeVisible();

        await page.getByRole('link', { name: 'Usage report' }).click();
        await expect(page).toHaveURL(/\/packaging\/report/);
        await expect(page.getByText(/Internal Server Error|Whoops/)).toHaveCount(0);
    });

    test('the usage report downloads as CSV', async ({ page }) => {
        await page.goto('/packaging/report');
        const csv = await downloadText(page, page.getByRole('link', { name: 'Download CSV' }));

        expect(csv.replace(/^\uFEFF/, '').trim().split(/\r?\n/)[0]).toContain(',');
    });

    test('an adjustment without a note is refused', async ({ page }) => {
        await page.goto('/packaging');
        await page.getByRole('link', { name: 'Seeded mailer' }).first().click();
        await page.getByLabel('Entry type').selectOption({ label: 'Adjustment' });
        await page.getByLabel('Location', { exact: true }).fill('Warehouse');
        await page.getByLabel('Quantity').fill('-3');
        await page.getByLabel('I confirm this matches what physically happened.').check();
        await page.getByRole('button', { name: 'Record entry' }).click();

        await expect(page.locator('p.text-red-600, p.text-red-400').first()).toBeVisible();
    });
});

test.describe('scan and pack', () => {
    test('scanning every item of a seeded session completes it', async ({ page }) => {
        await page.goto('/packing');
        await page.locator('tr', { hasText: '#5101' }).getByRole('link', { name: 'Open' }).click();
        await expect(page.getByRole('heading', { level: 1 })).toContainText('#5101');

        for (let scan = 0; scan < 2; scan++) {
            await page.getByLabel('Scan SKU or barcode').fill('TEE');
            await page.getByRole('button', { name: 'Record scan' }).click();
            await expect(page.getByText(/Internal Server Error|Whoops/)).toHaveCount(0);
        }
        await expect(page.getByRole('button', { name: 'Recheck order and verify package' })).toBeEnabled();
    });

    test('an unknown barcode is rejected', async ({ page }) => {
        await page.goto('/packing');
        await page.locator('tr', { hasText: '#5101' }).getByRole('link', { name: 'Open' }).click();
        await page.getByLabel('Scan SKU or barcode').fill('NOT-IN-ORDER');
        await page.getByRole('button', { name: 'Record scan' }).click();

        await expect(page.locator('[role="alert"], .text-red-600').first()).toBeVisible();
    });

    test('starting a session for an order Shopify cannot reach fails gracefully', async ({ page }) => {
        await page.goto('/packing');
        await page.getByLabel('Order number').fill(uniqueSuffix());
        await page.getByRole('button', { name: 'Start or resume packing' }).click();

        await expect(page.getByText(/Internal Server Error|Whoops/)).toHaveCount(0);
        await expect(page).toHaveURL(/\/packing$/);
    });
});

test.describe('operational fields', () => {
    test.beforeEach(() => resetRateLimits());

    test('a field and a saved filter are created and deleted', async ({ page }) => {
        const alias = `E2E field ${uniqueSuffix()}`;
        await page.goto('/operational-fields');
        await page.getByLabel('Name', { exact: true }).fill(alias);
        await page.getByLabel('Identifier').fill(`custom.e2e_${uniqueSuffix()}`);
        await page.getByRole('button', { name: 'Save field' }).click();
        const row = page.locator('tr', { hasText: alias });
        await expect(row).toBeVisible();

        await page.getByLabel('Filter name').fill('E2E filter');
        await page.getByLabel('Field', { exact: true }).selectOption({ label: alias });
        await page.getByLabel('Text', { exact: true }).fill('PO-1');
        await page.getByRole('button', { name: 'Save current filter' }).click();
        await expect(page.getByText('E2E filter').first()).toBeVisible();

        acceptNextConfirm(page);
        await page.locator('form[data-confirm="Delete this saved filter?"] button').first().click();
        await expect(page.getByText('E2E filter')).toHaveCount(0);

        acceptNextConfirm(page);
        await page.locator('tr', { hasText: alias }).getByRole('button', { name: 'Delete' }).click();
        await expect(page.locator('tr', { hasText: alias })).toHaveCount(0);
    });
});

test.describe('print queue', () => {
    test.beforeEach(() => resetRateLimits());

    test('adding an order that ShipStation cannot confirm fails gracefully', async ({ page }) => {
        await page.goto('/print-queue');
        await page.getByLabel('Order number').fill(uniqueSuffix());
        await page.getByRole('button', { name: 'Add', exact: true }).click();

        await expect(page.getByText(/Internal Server Error|Whoops/)).toHaveCount(0);
        await expect(page).toHaveURL(/\/print-queue/);
    });

    test('the pick list and its seeded snapshot open', async ({ page }) => {
        await page.goto('/print-queue/pick-list');
        await expect(page.getByText(/Internal Server Error|Whoops/)).toHaveCount(0);
        await expect(page.locator('main')).toContainText('Seeded template');

        await page.locator('a[href*="/print-queue/pick-list/snapshots/"]').first().click();
        await expect(page).toHaveURL(/\/print-queue\/pick-list\/snapshots\/\d+$/);
        await expect(page.locator('main')).toContainText('SKU-1');
    });
});
