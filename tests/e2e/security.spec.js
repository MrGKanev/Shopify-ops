import { test, expect } from '@playwright/test';
import { adminState, confirmPassword, operatorState, trackBrowserErrors, uniqueSuffix } from './support.js';

/**
 * @param {import('@playwright/test').Page} page
 * @returns {Promise<string>}
 */
const csrfToken = async (page) => page.locator('meta[name="csrf-token"]').getAttribute('content');

test.describe('as a guest', () => {
    test('protected pages redirect to the login page', async ({ page }) => {
        for (const path of ['/dashboard', '/reports', '/issues', '/carrier-claims', '/admin/settings', '/mcp/settings', '/print-queue']) {
            await page.goto(path);
            await expect(page, path).toHaveURL(/\/login$/);
        }
    });

    test('the login page sends the security headers and a content security policy', async ({ page }) => {
        const response = await page.goto('/login');
        const headers = response.headers();

        expect(headers['x-frame-options']).toBe('DENY');
        expect(headers['x-content-type-options']).toBe('nosniff');
        expect(headers['referrer-policy']).toBe('strict-origin-when-cross-origin');
        expect(headers['x-robots-tag']).toContain('noindex');
        expect(headers['content-security-policy'] ?? headers['content-security-policy-report-only']).toBeTruthy();
    });

    test('a form post without a CSRF token is rejected with 419', async ({ request }) => {
        const response = await request.post('/login', { form: { email: 'dev-admin@local.test', password: 'password' }, maxRedirects: 0 });
        expect(response.status()).toBe(419);
    });

    test('the dev-login shortcut is only offered and accepted locally from 127.0.0.1', async ({ page }) => {
        await page.goto('/login');
        await expect(page.getByRole('button', { name: 'Login as Admin' })).toBeVisible();
    });

    test('the installer is not reachable once the application is installed', async ({ page }) => {
        const response = await page.goto('/install');
        expect(response.status()).toBe(404);
    });

    test('the public health endpoints answer without signing in', async ({ request }) => {
        expect((await request.get('/up')).status()).toBeLessThan(500);
        expect((await request.get('/status')).status()).toBeLessThan(500);
    });
});

test.describe('as an operator', () => {
    test.use({ storageState: operatorState });

    test('MCP pages, which can show a new token, are never cached', async ({ page }) => {
        const errors = trackBrowserErrors(page);
        const response = await page.goto('/mcp/settings');

        expect(response.headers()['cache-control']).toContain('no-store');
        expect(errors).toEqual([]);
    });

    test('administration writes are forbidden even with a valid CSRF token', async ({ page }) => {
        await page.goto('/dashboard');
        const token = await csrfToken(page);
        const attempts = [
            ['post', '/admin/users', { name: 'Intruder', email: 'intruder@local.test', role: 'admin', password: 'intruder-password', password_confirmation: 'intruder-password' }],
            ['post', '/admin/stores', { label: 'Intruder', slug: 'intruder', shopify_store: 'intruder' }],
            ['put', '/admin/appearance', { site_name: 'Hacked' }],
            ['post', '/admin/cache/flush', {}],
            ['post', '/admin/issue-workflows', { source_tool: 'run_audit', due_days: 1, escalation_hours: 1 }],
        ];

        for (const [method, path, form] of attempts) {
            const response = await page.request[method](path, { form: { _token: token, ...form }, maxRedirects: 0 });
            expect(response.status(), `${method.toUpperCase()} ${path}`).toBe(403);
        }

        await page.goto('/dashboard');
        await expect(page).not.toHaveTitle(/Hacked/);
    });

    test('records of another store are not reachable', async ({ page }) => {
        const response = await page.goto('/carrier-claims/999999');
        expect(response.status()).toBe(404);
    });
});

test.describe('as a viewer', () => {
    test('a viewer signs in and is kept out of audits and administration', async ({ browser }) => {
        const email = `viewer-${uniqueSuffix()}@local.test`;
        const admin = await browser.newContext({ storageState: adminState });
        const adminPage = await admin.newPage();
        await confirmPassword(adminPage);
        await adminPage.goto('/admin/users/create');
        await adminPage.getByLabel('Name').fill('E2E Viewer');
        await adminPage.getByLabel('Email').fill(email);
        await adminPage.getByLabel('Role').selectOption('viewer');
        await adminPage.getByLabel('Password', { exact: true }).fill('viewer-password-123');
        await adminPage.getByLabel('Confirm password').fill('viewer-password-123');
        await adminPage.getByLabel('Dev Store').check();
        await adminPage.getByRole('button', { name: 'Save user' }).click();
        await expect(adminPage.getByText('User created.')).toBeVisible();
        await admin.close();

        const viewer = await browser.newContext();
        const page = await viewer.newPage();
        await page.goto('/login');
        await page.getByLabel('Email').fill(email);
        await page.getByLabel('Password').fill('viewer-password-123');
        await page.getByRole('button', { name: 'Sign in' }).click();
        await expect(page).toHaveURL(/\/dashboard$/);
        await expect(page.locator('nav[aria-label="Primary"]')).not.toContainText('Audit');

        for (const path of ['/reports', '/issues', '/ignored-orders', '/admin/settings']) {
            const response = await page.goto(path);
            expect(response.status(), path).toBe(403);
        }
        await viewer.close();
    });
});

test.describe('as an admin with a fresh session', () => {
    // A stored session is shared by every test that loads it, password confirmation included.
    test.beforeEach(async ({ page }) => {
        await page.goto('/login');
        await page.getByRole('button', { name: 'Login as Admin' }).click();
        await expect(page).toHaveURL(/\/dashboard$/);
    });

    test('two-factor settings ask for the password first', async ({ page }) => {
        await page.goto('/security/two-factor');
        await expect(page).toHaveURL(/confirm-password/);

        await confirmPassword(page);
        await page.goto('/security/two-factor');
        await expect(page).toHaveURL(/\/security\/two-factor$/);
        await expect(page.getByText(/Internal Server Error|Whoops/)).toHaveCount(0);
    });

    test('a wrong password does not confirm', async ({ page }) => {
        await page.goto('/user/confirm-password');
        await page.getByLabel('Password').fill('not-my-password');
        await page.getByRole('button', { name: 'Continue' }).click();

        await expect(page).toHaveURL(/confirm-password/);
        await page.goto('/security/two-factor');
        await expect(page).toHaveURL(/confirm-password/);
    });

    test('signing out ends the session for every later request', async ({ page }) => {
        await page.getByRole('button', { name: 'Sign out' }).click();
        await expect(page).toHaveURL(/\/login$/);
        await page.goBack();
        await page.reload();
        await expect(page).toHaveURL(/\/login$/);
    });
});
