import { test, expect } from '@playwright/test';
import { adminState, downloadText, resetRateLimits, runInApp, trackBrowserErrors } from './support.js';

test.use({ storageState: adminState });

/**
 * Search and order tools. Shopify and ShipStation are unreachable here, so each submission
 * must come back as a page with a readable message, never an exception screen.
 */
const tools = [
    { path: '/orders/lookup', fill: { order_number: '5001' }, submit: 'Search' },
    { path: '/orders/compare', fill: { order_a: '5001', order_b: '5002' }, submit: 'Compare' },
    { path: '/orders/timeline', fill: { order_number: '5001' }, submit: 'Load timeline' },
    { path: '/orders/tracking', fill: { orders: '5001\n5002' }, submit: 'Load tracking' },
    { path: '/orders/tag-search', fill: { tag: 'vip' }, submit: 'Search' },
    { path: '/orders/spot-check', fill: { orders: '#5001\n#5002' }, submit: 'Run spot-check' },
    { path: '/orders/packing-slip', fill: { order_number: '5001' }, submit: 'Preview' },
    { path: '/orders/remediation', fill: { order_numbers: '5001' }, submit: 'Preview changes' },
    { path: '/customers/lookup', fill: { email: 'customer@example.com' }, submit: 'Look up' },
    { path: '/metafields', fill: { orders: '5001' }, submit: 'Look up' },
];

test.describe('order and customer tools without network access', () => {
    test.beforeEach(() => resetRateLimits());

    for (const tool of tools) {
        test(`${tool.path} answers a lookup without crashing`, async ({ page }) => {
            const errors = trackBrowserErrors(page);
            await page.goto(tool.path);
            const form = page.locator('main form').filter({ has: page.locator(`[name="${Object.keys(tool.fill)[0]}"]`) }).first();
            for (const [name, value] of Object.entries(tool.fill)) {
                await form.locator(`[name="${name}"]`).fill(value);
            }
            const response = page.waitForResponse((candidate) => candidate.request().isNavigationRequest() && candidate.request().frame() === page.mainFrame());
            await form.getByRole('button', { name: tool.submit, exact: true }).click();
            expect((await response).status()).toBeLessThan(500);
            await page.waitForLoadState('load');

            await expect(page.getByText(/Internal Server Error|Whoops, looks like|ErrorException|TypeError/)).toHaveCount(0);
            expect(errors.filter((error) => !error.includes('Failed to load resource'))).toEqual([]);
        });
    }

    test('push to ShipStation asks for confirmation and fails gracefully', async ({ page }) => {
        await page.goto('/orders/push');
        await page.locator('#push_order_number').fill('5001');
        page.once('dialog', (dialog) => dialog.accept());
        await page.getByRole('button', { name: 'Push to ShipStation' }).click();
        await page.waitForLoadState('load');
        await expect(page.getByText(/Internal Server Error|Whoops, looks like/)).toHaveCount(0);
    });

    test('dismissing the push confirmation sends nothing', async ({ page }) => {
        await page.goto('/orders/push');
        await page.locator('#push_order_number').fill('5001');
        let posted = false;
        page.on('request', (request) => { posted ||= request.method() === 'POST'; });
        page.once('dialog', (dialog) => dialog.dismiss());
        await page.getByRole('button', { name: 'Push to ShipStation' }).click();
        await page.waitForTimeout(500);
        expect(posted).toBe(false);
    });

    test('a customs check for an order Shopify cannot return fails gracefully', async ({ page }) => {
        resetRateLimits();
        await page.goto('/orders/push');
        await page.locator('#push_order_number').fill('5001');
        page.once('dialog', (dialog) => dialog.accept());
        await page.getByRole('button', { name: 'Check customs', exact: true }).click();
        await page.waitForLoadState('load');

        await expect(page.getByText(/Internal Server Error|Whoops, looks like/)).toHaveCount(0);
        await expect(page.locator('#push-order-number-error')).toContainText('Customs data could not be checked');
        await expect(page.locator('#push_order_number')).toHaveValue('5001');
    });

    test('an order note that Shopify cannot save keeps the form with an error', async ({ page }) => {
        resetRateLimits();
        await page.goto('/orders/push');
        await page.locator('#note_order_number').fill('5001');
        await page.locator('#order_id').fill('65075001');
        await page.locator('#note').fill('Leave at the back door.');
        await page.getByRole('button', { name: 'Save note' }).click();

        await expect(page.getByText(/Internal Server Error|Whoops, looks like/)).toHaveCount(0);
        await expect(page.locator('#note-error')).toBeVisible();
        await expect(page.getByText('Note saved for order')).toHaveCount(0);
    });

    test('an order note with a Shopify ID that is not numeric is refused', async ({ page }) => {
        resetRateLimits();
        await page.goto('/orders/push');
        await page.locator('#note_order_number').fill('5001');
        await page.locator('#order_id').fill('gid://shopify/Order/1');
        await page.getByRole('button', { name: 'Save note' }).click();

        await expect(page.locator('#order-id-error')).toBeVisible();
    });

    test('confirming a reviewed remediation runs it and reports the failure readably', async ({ page }) => {
        resetRateLimits();
        const group = runInApp(`$group = (string) Illuminate\\Support\\Str::uuid(); App\\Models\\RemediationRun::create(['store_id' => App\\Models\\Store::where('slug', 'dev-store')->value('id'), 'user_id' => App\\Models\\User::where('email', 'dev-admin@local.test')->value('id'), 'group_uuid' => $group, 'order_number' => '5001', 'shopify_id' => '1', 'action' => 'add_tag', 'status' => 'draft', 'plan' => ['options' => [], 'fingerprint' => str_repeat('a', 64), 'diff' => [], 'steps' => [['type' => 'shopify', 'description' => 'Add tag', 'variables' => []]]], 'expires_at' => now()->addMinutes(15)]); echo $group;`);

        await page.goto(`/orders/remediation/${group}`);
        await expect(page.getByText('0 / 1 steps confirmed')).toBeVisible();
        await page.getByLabel(/I reviewed the changes/).check();
        await page.getByRole('button', { name: 'Apply reviewed changes' }).click();

        await expect(page).toHaveURL(new RegExp(`/orders/remediation/${group}$`));
        await expect(page.getByText(/Internal Server Error|Whoops, looks like/)).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Apply reviewed changes' })).toHaveCount(0);
        await expect(page.locator('main')).toContainText('failed');
    });

    test('a remediation group of another user or none at all cannot be confirmed', async ({ page }) => {
        await page.goto('/orders/remediation');
        const token = await page.locator('meta[name="csrf-token"]').getAttribute('content');
        const response = await page.request.post('/orders/remediation/confirm', { form: { _token: token, group_uuid: '00000000-0000-4000-8000-000000000000', confirmed: '1' }, maxRedirects: 0 });

        expect(response.status()).toBe(404);
    });

    test('markup typed as an order number is refused and shown as text', async ({ page }) => {
        const payload = '<img src=x onerror=window.__xss=1>';
        await page.goto('/orders/lookup');
        await page.locator('#order_number').fill(payload);
        await page.getByRole('button', { name: 'Search', exact: true }).click();

        await expect(page).toHaveURL(/\/orders\/lookup/);
        await expect(page.getByText(/Internal Server Error|Whoops/)).toHaveCount(0);
        await expect(page.locator('main img[src="x"]')).toHaveCount(0);
        expect(await page.evaluate(() => window.__xss)).toBeUndefined();
    });
});

test.describe('local search', () => {
    test('global search finds a seeded ignored order', async ({ page }) => {
        await page.goto('/search?q=5201');
        await expect(page.locator('main')).toContainText('5201');
        await expect(page.locator('main')).toContainText('Seeded duplicate');
    });

    test('global search with no match says so', async ({ page }) => {
        await page.goto('/search?q=999999999');
        await expect(page.getByText(/Internal Server Error|Whoops/)).toHaveCount(0);
        await expect(page.locator('main')).not.toContainText('Seeded duplicate');
    });
});

test.describe('shipping billing', () => {
    test('a seeded billing entry gets a dispute status', async ({ page }) => {
        await page.goto('/shipping-billing');
        await page.getByText('Review transaction').first().click();
        const form = page.locator('form[action*="/shipping-billing/"]').filter({ has: page.locator('select[name="dispute_status"]') }).first();
        await form.locator('select[name="dispute_status"]').selectOption('review');
        await form.locator('textarea[name="review_note"]').fill('Charged twice');
        await form.locator('button[type="submit"]').click();

        await expect(page.getByText(/Internal Server Error|Whoops/)).toHaveCount(0);
        await page.goto('/shipping-billing');
        await expect(page.locator('main')).toContainText('review');
        await expect(page.locator('select[name="dispute_status"]').first()).toHaveValue('review');
    });

    test('a CSV without the expected columns is refused', async ({ page }) => {
        resetRateLimits();
        await page.goto('/shipping-billing');
        const form = page.locator('form[action$="/shipping-billing/preview"]');
        await form.getByLabel('Source account reference').fill('e2e-account');
        await form.getByLabel('Statement reference').fill('E2E statement');
        await form.getByLabel('CSV').setInputFiles({ name: 'statement.csv', mimeType: 'text/csv', buffer: Buffer.from('foo,bar\n1,2\n') });
        await form.getByRole('button', { name: 'Preview import' }).click();

        await expect(page.getByText(/Internal Server Error|Whoops/)).toHaveCount(0);
        await expect(page.locator('p.text-red-600, p.text-red-400, [role="alert"]').first()).toBeVisible();
    });

    test('the billing template and the transactions download as CSV', async ({ page }) => {
        await page.goto('/shipping-billing');
        const template = await downloadText(page, page.getByRole('link', { name: 'Download billing template' }));
        expect(template.replace(/^\uFEFF/, '').trim().split(/\r?\n/)[0]).toMatch(/^shipstation_store_id,transaction_id,shipment_id,order_id,order_number,/);

        await page.goto('/shipping-billing');
        const transactions = await downloadText(page, page.getByRole('link', { name: 'Download transactions CSV' }));
        expect(transactions.replace(/^\uFEFF/, '').trim().split(/\r?\n/).length).toBeGreaterThan(1);
    });
});
