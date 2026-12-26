import { test, expect } from '@playwright/test';
import { adminState, acceptNextConfirm, downloadText, resetRateLimits, runInApp, uniqueSuffix } from './support.js';

test.use({ storageState: adminState });

// Print-queue pages share a limit of 10 requests a minute per user.
test.beforeEach(() => resetRateLimits());

const noCrash = async (page) => expect(page.getByText(/Internal Server Error|Whoops, looks like|ErrorException|TypeError/)).toHaveCount(0);

const csrfToken = async (page) => page.locator('meta[name="csrf-token"]').getAttribute('content');

/** ShipStation is unreachable or not configured here, so every check ends in a readable warning. */
const shipStationFailure = /ShipStation is not configured completely|could not be (completed|read)/;

/**
 * Counts the dev store's rows of a store-owned model, read straight from the E2E app.
 *
 * @param {string} relation
 * @param {string} orderNumber
 * @returns {number}
 */
const storedCount = (relation, orderNumber) => Number(runInApp(`echo App\\Models\\Store::where('slug', 'dev-store')->first()->${relation}()->where('order_number', '${orderNumber}')->count();`));

test.describe('ShipStation checks without network access', () => {
    for (const [path, button] of [['/print-queue/consolidation', 'Find candidates'], ['/print-queue/drift-audit', 'Check open orders'], ['/print-queue/dimensions', 'Check open orders']]) {
        test(`${path} explains why it has no result`, async ({ page }) => {
            await page.goto(path);
            await page.getByRole('button', { name: button }).click();

            await expect(page).toHaveURL(/generate=1/);
            await noCrash(page);
            await expect(page.getByText(shipStationFailure)).toBeVisible();
        });
    }

    test('the consolidation export returns to the review with the reason instead of a file', async ({ page }) => {
        await page.goto('/print-queue/consolidation/export?window=5');

        await expect(page).toHaveURL(/\/print-queue\/consolidation\?window=5$/);
        await noCrash(page);
        await expect(page.getByText(shipStationFailure)).toBeVisible();
    });

    test('the consolidation window must be between 0 and 30 days', async ({ page }) => {
        await page.goto('/print-queue/consolidation');
        await page.locator('#window').evaluate((input) => input.removeAttribute('max'));
        await page.locator('#window').fill('31');
        await page.getByRole('button', { name: 'Find candidates' }).click();

        await noCrash(page);
        await expect(page.locator('#window ~ p')).toContainText('30');
    });
});

test.describe('review decisions', () => {
    test('a consolidation decision is saved and cleared', async ({ page }) => {
        const orderNumber = `E2E${uniqueSuffix()}`;
        await page.goto('/print-queue/consolidation');
        const token = await csrfToken(page);

        const saved = await page.request.post('/print-queue/consolidation/decisions', { form: { _token: token, order_number: `#${orderNumber}`, decision: 'excluded', window: '3' } });
        expect(saved.status()).toBe(200);
        expect(await saved.text()).toContain('Decision saved.');
        expect(storedCount('consolidationDecisions', orderNumber)).toBe(1);

        await page.request.post('/print-queue/consolidation/decisions', { form: { _token: token, order_number: orderNumber, decision: 'clear' } });
        expect(storedCount('consolidationDecisions', orderNumber)).toBe(0);
    });

    test('a consolidation decision outside the allowed values is refused', async ({ page }) => {
        await page.goto('/print-queue/consolidation');
        const response = await page.request.post('/print-queue/consolidation/decisions', { form: { _token: await csrfToken(page), order_number: '5001', decision: 'shipped' }, maxRedirects: 0 });

        expect(response.status()).toBe(302);
        expect(storedCount('consolidationDecisions', '5001')).toBe(0);
    });

    test('a drift review is saved for its fingerprint and cleared', async ({ page }) => {
        const orderNumber = `E2E${uniqueSuffix()}`;
        await page.goto('/print-queue/drift-audit');
        const token = await csrfToken(page);

        const saved = await page.request.post('/print-queue/drift-audit/reviews', { form: { _token: token, order_number: orderNumber, decision: 'reviewed', fingerprint: 'a'.repeat(64) } });
        expect(saved.status()).toBe(200);
        expect(await saved.text()).toContain('Decision saved.');
        expect(storedCount('driftReviews', orderNumber)).toBe(1);

        await page.request.post('/print-queue/drift-audit/reviews', { form: { _token: token, order_number: orderNumber, decision: 'clear' } });
        expect(storedCount('driftReviews', orderNumber)).toBe(0);
    });

    test('a drift review without a valid fingerprint is refused', async ({ page }) => {
        const orderNumber = `E2E${uniqueSuffix()}`;
        await page.goto('/print-queue/drift-audit');
        const response = await page.request.post('/print-queue/drift-audit/reviews', { form: { _token: await csrfToken(page), order_number: orderNumber, decision: 'reviewed', fingerprint: 'short' }, maxRedirects: 0 });

        expect(response.status()).toBe(302);
        expect(storedCount('driftReviews', orderNumber)).toBe(0);
    });
});

test.describe('pick list', () => {
    test('a template is saved with its columns, selected and deleted', async ({ page }) => {
        const name = `E2E template ${uniqueSuffix()}`;
        await page.goto('/print-queue/pick-list');
        await page.locator('#template_name').fill(name);
        const columns = page.locator('input[name="columns[]"]');
        for (const column of await columns.all()) {
            await column.uncheck();
        }
        await columns.nth(0).check();
        await columns.nth(1).check();
        await page.locator('#sort').selectOption({ index: 1 });
        await page.getByRole('button', { name: 'Save template' }).click();

        await expect(page.getByText('Pick-list template saved.')).toBeVisible();
        await expect(page).toHaveURL(/template=\d+/);
        await expect(page.locator('#template option:checked')).toHaveText(name);
        await expect(page.locator('#template_name')).toHaveValue(name);
        await expect(page.locator('input[name="columns[]"]:checked')).toHaveCount(2);

        acceptNextConfirm(page);
        await page.getByRole('button', { name: 'Delete template' }).click();
        await expect(page.getByText('Pick-list template deleted.')).toBeVisible();
        await expect(page.locator('#template option', { hasText: name })).toHaveCount(0);
    });

    test('a template without columns is refused', async ({ page }) => {
        await page.goto('/print-queue/pick-list');
        await page.locator('#template_name').fill(`E2E empty ${uniqueSuffix()}`);
        for (const column of await page.locator('input[name="columns[]"]').all()) {
            await column.uncheck();
        }
        await page.getByRole('button', { name: 'Save template' }).click();

        await noCrash(page);
        await expect(page.getByText('Pick-list template saved.')).toHaveCount(0);
        await expect(page.locator('fieldset p.text-red-600, fieldset p.text-red-400').first()).toBeVisible();
    });

    test('the seeded snapshot downloads as CSV', async ({ page }) => {
        await page.goto('/print-queue/pick-list');
        await page.locator('a[href*="/print-queue/pick-list/snapshots/"]').first().click();
        const csv = await downloadText(page, page.getByRole('link', { name: 'Download CSV' }));

        expect(csv).toContain('SKU-1');
    });
});
