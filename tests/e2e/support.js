import { execFileSync } from 'node:child_process';
import { appEnv } from './environment.js';
import { expect } from '@playwright/test';

export const adminState = 'tests/e2e/.auth/admin.json';
export const operatorState = 'tests/e2e/.auth/operator.json';

/** Password the dev-login shortcut gives the users it creates. */
export const devPassword = 'password';

/**
 * Collects uncaught page errors and console errors (CSP violations included) while a test runs.
 *
 * @param {import('@playwright/test').Page} page
 * @returns {string[]}
 */
export function trackBrowserErrors(page) {
    const errors = [];
    page.on('pageerror', (error) => errors.push(`${page.url()}: ${error.message}`));
    page.on('console', (message) => {
        if (message.type() === 'error') {
            errors.push(`${page.url()}: ${message.text()}`);
        }
    });

    return errors;
}

/**
 * Asserts the page rendered without a Laravel exception screen.
 *
 * @param {import('@playwright/test').Page} page
 * @param {import('@playwright/test').Response | null} response
 */
export async function expectHealthyPage(page, response) {
    expect(response, `no response for ${page.url()}`).not.toBeNull();
    expect(response.status(), `${page.url()} returned ${response.status()}`).toBeLessThan(400);
    await expect(page.locator('html')).toHaveAttribute('lang', 'en');
    await expect(page.getByText(/Internal Server Error|Whoops|ErrorException|QueryException/)).toHaveCount(0);
}

/**
 * Accepts the next window.confirm() the page opens (forms marked data-confirm).
 *
 * @param {import('@playwright/test').Page} page
 */
export function acceptNextConfirm(page) {
    page.once('dialog', (dialog) => dialog.accept());
}

/** A short value unique to this run, for names and order numbers. */
export function uniqueSuffix() {
    return `${Date.now()}`.slice(-7);
}

/**
 * Confirms the signed-in user's password so password.confirm routes let the next requests through.
 *
 * @param {import('@playwright/test').Page} page
 */
export async function confirmPassword(page) {
    await page.goto('/user/confirm-password');
    await page.getByLabel('Password').fill(devPassword);
    await page.getByRole('button', { name: 'Continue' }).click();
    await expect(page).not.toHaveURL(/confirm-password/);
}

/**
 * Empties the E2E app's cache, which holds the rate-limiter counters, so a test can submit more
 * throttled forms (e.g. reports: 5 a minute per user) than one minute allows.
 */
export function resetRateLimits() {
    execFileSync('php', ['artisan', 'cache:clear', '--no-interaction'], { env: { ...process.env, ...appEnv }, stdio: 'ignore' });
}

/**
 * Runs PHP inside the E2E app (php artisan tinker) and returns what it echoes, for setup that
 * the browser cannot reach on its own, such as a password reset token sent by mail.
 *
 * @param {string} code
 * @returns {string}
 */
export function runInApp(code) {
    return execFileSync('php', ['artisan', 'tinker', '--no-interaction', '--execute', code], { env: { ...process.env, ...appEnv }, encoding: 'utf8' }).trim();
}

/**
 * Clicks a link that downloads a file and returns the file's text.
 *
 * @param {import('@playwright/test').Page} page
 * @param {import('@playwright/test').Locator} link
 * @returns {Promise<string>}
 */
export async function downloadText(page, link) {
    const [download] = await Promise.all([page.waitForEvent('download'), link.click()]);
    const stream = await download.createReadStream();
    const chunks = [];
    for await (const chunk of stream) {
        chunks.push(chunk);
    }

    return Buffer.concat(chunks).toString('utf8');
}
