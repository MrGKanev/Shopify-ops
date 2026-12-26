import { test, expect } from '@playwright/test';
import { adminState, acceptNextConfirm, downloadText, uniqueSuffix } from './support.js';

test.use({ storageState: adminState });

test.describe('carrier claims', () => {
    test('a claim is opened, updated, noted, reimbursed and given a document', async ({ page }) => {
        const reference = `E2E-${uniqueSuffix()}`;
        await page.goto('/carrier-claims/create');
        await page.getByLabel('Provider', { exact: true }).fill('UPS');
        await page.getByLabel('Claim reference').fill(reference);
        await page.getByLabel('Order number').fill('5001');
        await page.getByLabel('Goods requested').fill('42.50');
        await page.getByRole('button', { name: 'Save claim' }).click();

        await expect(page).toHaveURL(/\/carrier-claims\/\d+$/);
        await expect(page.getByText('Carrier claim saved.')).toBeVisible();
        await expect(page.getByRole('heading', { level: 1 })).toContainText(reference);

        await page.locator('#status').selectOption('submitted');
        await page.getByLabel('Submitted on').fill(new Date().toISOString().slice(0, 10));
        await page.getByLabel('I checked these dates in the carrier or insurer portal').check();
        await page.getByRole('button', { name: 'Save claim' }).click();
        await expect(page.getByText('Carrier claim saved.')).toBeVisible();
        await expect(page.locator('#status')).toHaveValue('submitted');

        await page.getByLabel('Note').fill('Called the carrier.');
        await page.getByRole('button', { name: 'Add note' }).click();
        await expect(page.getByText('Note added.')).toBeVisible();
        await expect(page.getByText('Called the carrier.')).toBeVisible();

        await page.getByLabel('Amount', { exact: true }).fill('12.00');
        await page.getByLabel('Received on').fill(new Date().toISOString().slice(0, 10));
        await page.getByLabel('Where you saw it').fill('Carrier portal');
        await page.getByRole('button', { name: 'Record reimbursement' }).click();
        await expect(page.getByText('Reimbursement recorded.')).toBeVisible();

        await page.getByLabel('Document').setInputFiles({ name: 'label.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF') });
        await page.getByRole('button', { name: 'Upload document' }).click();
        await expect(page.getByText('label.pdf')).toBeVisible();

        acceptNextConfirm(page);
        await page.locator('form[data-confirm] button', { hasText: 'Delete' }).first().click();
        await expect(page.getByText('label.pdf')).toHaveCount(0);

        await page.goto('/carrier-claims');
        await expect(page.getByText(reference)).toBeVisible();
    });

    test('a claim without a provider and reference is refused', async ({ page }) => {
        await page.goto('/carrier-claims/create');
        await page.locator('#provider').evaluate((input) => input.removeAttribute('required'));
        await page.locator('#external_reference').evaluate((input) => input.removeAttribute('required'));
        await page.getByRole('button', { name: 'Save claim' }).click();

        await expect(page).toHaveURL(/\/carrier-claims\/create$/);
        await expect(page.getByText(/provider field is required/i)).toBeVisible();
    });

    test('the status filter narrows the claim list', async ({ page }) => {
        await page.goto('/carrier-claims?status=denied');
        await expect(page.locator('main')).not.toContainText('E2E-');
    });

    test('a verified deadline policy is saved, offered on the claim form and deleted', async ({ page }) => {
        const rule = `File within 60 days (E2E ${uniqueSuffix()})`;
        await page.goto('/carrier-claims');
        await page.locator('#policy_provider').fill('DHL');
        await page.locator('#policy_description').fill(rule);
        await page.locator('#policy_source_url').fill('https://example.com/dhl-terms');
        await page.locator('#policy_verified_on').fill(new Date().toISOString().slice(0, 10));
        await page.getByRole('button', { name: 'Save policy' }).click();

        await expect(page.getByText('Policy saved.')).toBeVisible();
        const item = page.locator('li', { hasText: rule });
        await expect(item).toBeVisible();
        await expect(item.getByRole('link', { name: 'Source' })).toHaveAttribute('href', 'https://example.com/dhl-terms');

        await page.goto('/carrier-claims/create');
        await expect(page.locator('main')).toContainText(rule);

        await page.goto('/carrier-claims');
        acceptNextConfirm(page);
        await page.locator('li', { hasText: rule }).getByRole('button', { name: 'Delete' }).click();
        await expect(page.getByText('Policy deleted.')).toBeVisible();
        await expect(page.locator('li', { hasText: rule })).toHaveCount(0);
    });

    test('a policy whose source is not an https link is refused', async ({ page }) => {
        await page.goto('/carrier-claims');
        await page.locator('#policy_provider').fill('DHL');
        await page.locator('#policy_description').fill('Plain http source');
        await page.locator('#policy_source_url').fill('http://example.com/terms');
        await page.locator('#policy_verified_on').fill(new Date().toISOString().slice(0, 10));
        await page.getByRole('button', { name: 'Save policy' }).click();

        await expect(page.getByText(/source url/i)).toBeVisible();
        await expect(page.getByText('Policy saved.')).toHaveCount(0);
        await expect(page.locator('li', { hasText: 'Plain http source' })).toHaveCount(0);
    });

    test('the claim list downloads as CSV with the seeded claim', async ({ page }) => {
        await page.goto('/carrier-claims');
        const csv = await downloadText(page, page.getByRole('link', { name: 'Download CSV' }));
        const [header, ...rows] = csv.replace(/^\uFEFF/, '').trim().split(/\r?\n/);

        expect(header).toContain('Provider,Account,Reference,Order');
        expect(rows.length).toBeGreaterThan(0);
    });
});
