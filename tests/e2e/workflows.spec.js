import { test, expect } from '@playwright/test';
import { adminState, acceptNextConfirm, confirmPassword } from './support.js';

test.use({ storageState: adminState });

test.describe('operator workflows', () => {
    test('an order is ignored and then restored to audits', async ({ page }) => {
        const orderNumber = `${Date.now()}`.slice(-7);
        await page.goto('/ignored-orders');
        await page.getByLabel('Order number').fill(`#${orderNumber}`);
        await page.getByLabel('Reason (optional)', { exact: true }).fill('E2E duplicate');
        await page.getByRole('button', { name: 'Ignore order' }).click();

        await expect(page.getByText(`Order #${orderNumber} is ignored.`)).toBeVisible();
        const row = page.locator('tr', { hasText: orderNumber });
        await expect(row).toContainText('E2E duplicate');

        page.once('dialog', (dialog) => dialog.accept());
        await row.locator('form[data-confirm] button[type="submit"]').click();
        await expect(page.getByText('Order restored to audits.')).toBeVisible();
        await expect(page.locator('tr', { hasText: orderNumber })).toHaveCount(0);
    });

    test('dismissing the confirmation keeps the ignored order', async ({ page }) => {
        const orderNumber = `${Date.now()}`.slice(-7);
        await page.goto('/ignored-orders');
        await page.getByLabel('Order number').fill(orderNumber);
        await page.getByRole('button', { name: 'Ignore order' }).click();
        const row = page.locator('tr', { hasText: orderNumber });

        page.once('dialog', (dialog) => dialog.dismiss());
        await row.locator('form[data-confirm] button[type="submit"]').click();
        await page.reload();
        await expect(page.locator('tr', { hasText: orderNumber })).toHaveCount(1);
    });

    test('repeat offenders from the audit trends are ignored together and restored together', async ({ page }) => {
        await page.goto('/report-trends');
        await page.getByLabel('Select order 5301', { exact: true }).check();
        await page.getByLabel('Select order 5302', { exact: true }).check();
        await page.getByLabel('Reason for ignoring selected orders').fill('E2E repeat offender');
        await page.getByRole('button', { name: 'Ignore selected' }).click();
        await expect(page.getByText(/2 orders ignored/i)).toBeVisible();

        await page.goto('/ignored-orders');
        for (const number of ['5301', '5302']) {
            await expect(page.locator('tr', { hasText: number })).toContainText('E2E repeat offender');
            await page.getByLabel(`Select order #${number}`, { exact: true }).check();
        }
        acceptNextConfirm(page);
        await page.getByRole('button', { name: 'Unignore selected' }).click();
        await expect(page.getByText('2 orders restored to audits.')).toBeVisible();
        await expect(page.locator('tr', { hasText: '5301' })).toHaveCount(0);
        await expect(page.locator('tr', { hasText: '5302' })).toHaveCount(0);
    });

    test('a CSV of order numbers is imported, skipping its header row', async ({ page }) => {
        const base = Number(`${Date.now()}`.slice(-6));
        const numbers = [`${base}1`, `${base}2`];
        await page.goto('/ignored-orders');
        await page.getByLabel('CSV file').setInputFiles({ name: 'ignored.csv', mimeType: 'text/csv', buffer: Buffer.from(`order_number\n#${numbers[0]}\n${numbers[1]}\n`) });
        await page.getByLabel('Import reason (optional)').fill('E2E import');
        await page.getByRole('button', { name: 'Import CSV' }).click();

        await expect(page.getByText(/2 orders imported/i)).toBeVisible();
        for (const number of numbers) {
            await expect(page.locator('tr', { hasText: number })).toContainText('E2E import');
        }
    });

    test('an import that is not a CSV is refused', async ({ page }) => {
        await page.goto('/ignored-orders');
        await page.getByLabel('CSV file').setInputFiles({ name: 'orders.png', mimeType: 'image/png', buffer: Buffer.from('89504e470d0a1a0a0000000d49484452', 'hex') });
        await page.getByRole('button', { name: 'Import CSV' }).click();

        await expect(page.getByText(/orders imported/i)).toHaveCount(0);
        await expect(page.locator('#ignored-file[aria-invalid="true"]')).toBeVisible();
    });

    test('a packaging material is created and opened', async ({ page }) => {
        const name = `E2E box ${Date.now()}`;
        await page.goto('/packaging');
        await page.getByLabel('Name').fill(name);
        await page.getByLabel('Low-stock threshold').fill('5');
        await page.locator('form[action$="/packaging"] button[type="submit"]').click();

        await expect(page).toHaveURL(/\/packaging\/\d+$/);
        await expect(page.getByRole('alert')).toContainText('Material saved.');
        await expect(page.getByRole('heading', { level: 1 })).toHaveText(name);

        await page.goto('/packaging');
        await page.getByRole('link', { name }).first().click();
        await expect(page.getByRole('heading', { level: 1 })).toHaveText(name);
    });
});

/**
 * @param {import('@playwright/test').Page} page
 * @param {{ name: string, email: string }} user
 */
async function submitNewUser(page, { name, email }) {
    await page.goto('/admin/users/create');
    await page.getByLabel('Name').fill(name);
    await page.getByLabel('Email').fill(email);
    await page.getByLabel('Role').selectOption('operator');
    await page.getByLabel('Password', { exact: true }).fill('e2e-password-123');
    await page.getByLabel('Confirm password').fill('e2e-password-123');
    await page.getByLabel('Dev Store').check();
    await page.getByRole('button', { name: 'Save user' }).click();
}

test.describe('administration', () => {
    test.beforeEach(async ({ page }) => {
        await confirmPassword(page);
    });

    test('an admin adds a user once their password is confirmed', async ({ page }) => {
        const user = { name: 'E2E Operator', email: `e2e-${Date.now()}@local.test` };
        await submitNewUser(page, user);

        await expect(page.getByText('User created.')).toBeVisible();
        await page.goto('/admin/users');
        await expect(page.getByText(user.email)).toBeVisible();
    });

    test('an email that is already taken keeps the admin on the form with an error', async ({ page }) => {
        await submitNewUser(page, { name: 'Duplicate', email: 'dev-operator@local.test' });

        await expect(page).toHaveURL(/\/admin\/users\/create$/);
        await expect(page.getByText(/already been taken/)).toBeVisible();
    });
});
