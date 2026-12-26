import { test, expect } from '@playwright/test';
import { adminState, acceptNextConfirm, confirmPassword, runInApp, uniqueSuffix } from './support.js';

test.use({ storageState: adminState });

const noCrash = async (page) => expect(page.getByText(/Internal Server Error|Whoops/)).toHaveCount(0);

test.describe('appearance and notifications', () => {
    test('the site name and a custom link are saved and shown in the layout', async ({ page }) => {
        await page.goto('/admin/settings');
        await page.getByLabel('Site name').fill('E2E Ops');
        await page.locator('#custom_link_label_0').fill('Runbook');
        await page.locator('#custom_link_url_0').fill('https://example.com/runbook');
        await page.getByRole('button', { name: 'Save appearance' }).click();
        await noCrash(page);

        await page.goto('/dashboard');
        await expect(page.locator('.sidebar .brand')).toContainText('E2E Ops');
        await expect(page.getByRole('link', { name: 'Runbook' })).toHaveAttribute('href', 'https://example.com/runbook');
        await expect(page).toHaveTitle(/E2E Ops/);

        await page.goto('/admin/settings');
        await page.getByLabel('Site name').fill('Shopify Ops');
        await page.locator('#custom_link_label_0').fill('');
        await page.locator('#custom_link_url_0').fill('');
        await page.getByRole('button', { name: 'Save appearance' }).click();
        await noCrash(page);
    });

    test('a site logo upload that is not an image is refused', async ({ page }) => {
        await page.goto('/admin/settings');
        await page.getByLabel('Site logo').setInputFiles({ name: 'logo.png', mimeType: 'image/png', buffer: Buffer.from('not an image') });
        await page.getByRole('button', { name: 'Save appearance' }).click();

        await noCrash(page);
        await expect(page.locator('p.text-red-600, p.text-red-400, .error-msg').first()).toBeVisible();
    });

    test('Slack, Discord and email rules are saved per tab', async ({ page }) => {
        await page.goto('/admin/slack-rules');
        await page.locator('#slack_audit_min_missing').fill('3');
        await page.getByRole('button', { name: 'Save Slack rules' }).click();
        await noCrash(page);
        await expect(page.locator('#slack_audit_min_missing')).toHaveValue('3');

        await page.getByRole('tab', { name: 'Discord' }).click();
        await page.locator('#discord_scan_min_rows').fill('7');
        await page.getByRole('button', { name: 'Save Discord rules' }).click();
        await noCrash(page);
        await page.goto('/admin/discord-rules');
        await expect(page.locator('#discord_scan_min_rows')).toHaveValue('7');

        await page.goto('/admin/email-rules');
        await page.getByLabel('Default alert email').fill('alerts@local.test');
        await page.getByRole('button', { name: 'Save email rules' }).click();
        await noCrash(page);
        await page.goto('/admin/email-rules');
        await expect(page.getByLabel('Default alert email')).toHaveValue('alerts@local.test');
    });

    test('SKU aliases are saved and enabled', async ({ page }) => {
        await page.goto('/admin/sku-aliases');
        await page.getByLabel('Enable SKU aliases for new reports').check();
        await page.getByLabel('Alias SKU 1').fill('OLD-TEE');
        await page.getByLabel('Master SKU 1').fill('TEE');
        await page.getByRole('button', { name: 'Save' }).click();
        await noCrash(page);

        await page.goto('/admin/sku-aliases');
        await expect(page.getByLabel('Enable SKU aliases for new reports')).toBeChecked();
        await expect(page.getByLabel('Alias SKU 1')).toHaveValue('OLD-TEE');
        await expect(page.getByLabel('Master SKU 1')).toHaveValue('TEE');
    });
});

test.describe('issue workflow rules', () => {
    test('a rule is created and deleted', async ({ page }) => {
        const source = `e2e_tool_${uniqueSuffix()}`;
        await page.goto('/admin/issue-workflows');
        const form = page.locator('form[action$="/admin/issue-workflows"]');
        await form.getByLabel('Source tool').fill(source);
        await form.locator('select[name="escalation_user_id"]').selectOption({ index: 1 });
        await form.getByRole('button', { name: 'Save rule' }).click();
        await noCrash(page);
        const row = page.locator('tr, li, article', { hasText: source }).last();
        await expect(row).toBeVisible();

        acceptNextConfirm(page);
        await row.getByRole('button', { name: 'Delete' }).click();
        await expect(page.getByText(source)).toHaveCount(0);
    });
});

test.describe('replenishment', () => {
    test('a supplier, an item and an inbound delivery are added, received and removed', async ({ page }) => {
        const suffix = uniqueSuffix();
        await page.goto('/admin/replenishment');

        const supplierForm = page.locator('form[action$="/replenishment/suppliers"]');
        await supplierForm.getByLabel('Name').fill(`Supplier ${suffix}`);
        await supplierForm.getByLabel('Lead time (days)').fill('7');
        await supplierForm.getByLabel('Cover (days)').fill('30');
        await supplierForm.getByRole('button', { name: 'Save' }).click();
        await noCrash(page);
        await expect(page.getByText(`Supplier ${suffix}`).first()).toBeVisible();

        const itemForm = page.locator('form[action$="/replenishment/items"]');
        await itemForm.getByLabel('SKU').fill(`SKU-${suffix}`);
        await itemForm.getByLabel('Supplier').selectOption({ label: `Supplier ${suffix}` });
        await itemForm.getByLabel('Units per case').fill('12');
        await itemForm.getByRole('button', { name: 'Save' }).click();
        await noCrash(page);
        await expect(page.locator('tr', { hasText: `SKU-${suffix}` }).first()).toBeVisible();

        const inboundForm = page.locator('form[action$="/replenishment/inbound"]');
        await inboundForm.getByLabel('SKU').fill(`SKU-${suffix}`);
        await inboundForm.getByLabel('Quantity').fill('48');
        await inboundForm.getByLabel('Expected on').fill(new Date(Date.now() + 5 * 86_400_000).toISOString().slice(0, 10));
        await inboundForm.getByRole('button', { name: 'Add' }).click();
        await noCrash(page);
        const delivery = page.locator('tr', { hasText: `SKU-${suffix}` }).filter({ has: page.locator('form[action*="/replenishment/inbound/"]') }).first();
        await expect(delivery).toBeVisible();
        await delivery.getByRole('button', { name: 'Received' }).click();
        await noCrash(page);

        const item = page.locator('tr', { hasText: `SKU-${suffix}` }).filter({ has: page.locator('form[action*="/replenishment/items/"]') });
        acceptNextConfirm(page);
        await item.getByRole('button', { name: 'Remove' }).click();
        await noCrash(page);
        await expect(page.locator('tr', { hasText: `SKU-${suffix}` }).filter({ has: page.locator('form[action*="/replenishment/items/"]') })).toHaveCount(0);
    });

    test('a replenishment CSV is imported', async ({ page }) => {
        await page.goto('/admin/replenishment');
        await page.getByLabel('CSV file').setInputFiles({ name: 'items.csv', mimeType: 'text/csv', buffer: Buffer.from('sku,supplier\nCSV-SKU-1,Seeded supplier\n') });
        await page.getByRole('button', { name: 'Import' }).click();
        await noCrash(page);
        await expect(page.locator('[role="alert"], .text-red-600').first()).toBeVisible();
    });
});

test.describe('report schedules', () => {
    test('a schedule is created, edited, enabled, paused and run', async ({ page }) => {
        const name = `E2E schedule ${uniqueSuffix()}`;
        await page.goto('/admin/report-schedules');
        await page.getByRole('link', { name: 'Schedule backlog history' }).click();
        await page.getByLabel('Name').fill(name);
        await page.getByLabel('Time', { exact: true }).fill('06:30');
        await page.getByRole('button', { name: 'Save schedule' }).click();
        await noCrash(page);

        await page.goto('/admin/report-schedules');
        const row = page.locator('tr', { hasText: name });
        await expect(row).toBeVisible();

        await row.getByRole('link', { name: 'Edit' }).click();
        await page.getByLabel('Frequency').selectOption('weekly');
        await page.getByRole('button', { name: 'Save schedule' }).click();
        await noCrash(page);

        await page.goto('/admin/report-schedules');
        await page.locator('tr', { hasText: name }).getByRole('button', { name: 'Enable' }).click();
        await expect(page.locator('tr', { hasText: name }).getByRole('button', { name: 'Pause' })).toBeVisible();
        await page.locator('tr', { hasText: name }).getByRole('button', { name: 'Pause' }).click();
        await expect(page.locator('tr', { hasText: name }).getByRole('button', { name: 'Enable' })).toBeVisible();

        await page.locator('tr', { hasText: name }).getByRole('button', { name: 'Run now' }).click();
        await noCrash(page);
    });
});

test.describe('MCP access', () => {
    test('a token is created once its password is confirmed, then revoked', async ({ page }) => {
        await confirmPassword(page);
        const tokenName = `E2E client ${uniqueSuffix()}`;
        await page.goto('/mcp/settings');
        await page.getByLabel('Token name').fill(tokenName);
        await page.getByRole('button', { name: 'Create token' }).click();
        await noCrash(page);
        await expect(page.getByText(tokenName).first()).toBeVisible();

        acceptNextConfirm(page);
        await page.locator('tr, li', { hasText: tokenName }).last().getByRole('button', { name: 'Revoke' }).click();
        await noCrash(page);
        await expect(page.locator('tr, li', { hasText: tokenName }).getByRole('button', { name: 'Revoke' })).toHaveCount(0);
    });

    test('a Klaviyo connection is saved and disconnected', async ({ page }) => {
        const account = `e2e-${uniqueSuffix()}`;
        await page.goto('/mcp/settings');
        await page.getByLabel('Provider').selectOption('klaviyo');
        await page.getByLabel('Klaviyo account identifier (optional)').fill(account);
        await page.getByRole('button', { name: 'Save connection' }).click();
        await noCrash(page);
        const connection = page.locator('tr, li, article', { hasText: account }).last();
        await expect(connection).toBeVisible();

        acceptNextConfirm(page);
        await connection.getByRole('button', { name: 'Disconnect' }).click();
        await noCrash(page);
        await expect(page.getByText(account)).toHaveCount(0);
    });
});

test.describe('stores and users', () => {
    test('a second store is added and the switcher changes the active store', async ({ page }) => {
        const slug = `e2e-${uniqueSuffix()}`;
        await page.goto('/admin/stores/create');
        await page.getByLabel('Store name').fill(`E2E ${slug}`);
        await page.getByLabel('Internal slug').fill(slug);
        await page.getByLabel('Shopify store').fill(slug);
        await page.getByLabel('Shopify access token').fill('shpat_e2e');
        await page.locator('form[action$="/admin/stores"] button[type="submit"]').click();
        await noCrash(page);

        await page.goto('/admin/stores');
        await expect(page.locator('main')).toContainText(`E2E ${slug}`);

        await page.goto('/dashboard');
        const switcher = page.locator('[data-store-switcher] select');
        await expect(switcher).toBeVisible();
        await switcher.selectOption({ label: `E2E ${slug}` });
        await expect(page.locator('.sidebar .store')).toContainText(slug);
        await page.locator('[data-store-switcher] select').selectOption({ label: 'Dev Store' });
        await expect(page.locator('.sidebar .store')).toContainText('dev-store');
    });

    test('an existing user is edited', async ({ page }) => {
        await confirmPassword(page);
        await page.goto('/admin/users');
        await page.locator('tr', { hasText: 'dev-operator@local.test' }).getByRole('link').first().click();
        await expect(page).toHaveURL(/\/admin\/users\/\d+\/edit$/);
        await page.getByLabel('Name').fill('Operator (Dev)');
        await page.locator('form button[type="submit"]').last().click();
        await expect(page.getByText('User updated.')).toBeVisible();
    });
});

test.describe('maintenance tools', () => {
    test('the application cache is flushed', async ({ page }) => {
        await page.goto('/dashboard');
        const flush = page.locator('form[action$="/admin/cache/flush"] button');
        await expect(flush).toBeVisible();
        await flush.click();
        await noCrash(page);
        await expect(page).toHaveURL(/\/dashboard$/);
    });

    test('API health checks fail gracefully without network access', async ({ page }) => {
        await page.goto('/admin/api-health');
        await page.locator('form[action$="/admin/api-health"] button').first().click();
        await noCrash(page);
    });

    test('a failed webhook event is retried', async ({ page }) => {
        await page.goto('/admin/webhook-events');
        const retry = page.locator('form[action*="/retry"] button').first();
        await expect(retry).toBeVisible();
        await retry.click();
        await noCrash(page);
    });
});

test.describe('test notifications without a configured channel', () => {
    test('the send buttons are disabled and a forced send is answered without a server error', async ({ page }) => {
        await page.goto('/admin/api-health');
        for (const action of ['test-email', 'test-slack', 'test-discord']) {
            await expect(page.locator(`form[action$="/admin/api-health/${action}"] button[type="submit"]`)).toBeDisabled();
        }

        const token = await page.locator('meta[name="csrf-token"]').getAttribute('content');
        for (const action of ['test-email', 'test-slack', 'test-discord']) {
            const response = await page.request.post(`/admin/api-health/${action}`, { form: { _token: token, email: 'dev-admin@local.test' } });
            expect(response.status(), action).toBeLessThan(500);
        }
    });
});

test.describe('banned IPs', () => {
    test.afterAll(() => runInApp('App\\Models\\LoginAttempt::query()->delete();'));

    test('an IP banned after repeated failed sign-ins is listed and unbanned', async ({ page, browser }) => {
        const guest = await browser.newContext({ storageState: { cookies: [], origins: [] } });
        const login = await guest.newPage();
        for (let attempt = 0; attempt < 10; attempt++) {
            await login.goto('/login');
            await login.getByLabel('Email').fill(`ban-${attempt}-${uniqueSuffix()}@local.test`);
            await login.getByLabel('Password').fill('not-the-password');
            await login.getByRole('button', { name: 'Sign in' }).click();
        }
        await expect(login.locator('.error-msg')).toContainText('Too many failed attempts');

        await page.goto('/admin/banned-ips');
        const row = page.locator('tr', { hasText: '127.0.0.1' });
        await expect(row).toBeVisible();
        acceptNextConfirm(page);
        await row.getByRole('button', { name: 'Unban' }).click();
        await expect(page.getByText('Unbanned 127.0.0.1.')).toBeVisible();
        await expect(page.getByText('No banned IPs.')).toBeVisible();

        await login.goto('/login');
        await login.getByLabel('Email').fill('dev-operator@local.test');
        await login.getByLabel('Password').fill('password');
        await login.getByRole('button', { name: 'Sign in' }).click();
        await expect(login).toHaveURL(/\/dashboard$/);
        await guest.close();
    });
});
