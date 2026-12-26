import { test, expect } from '@playwright/test';
import { adminState } from './support.js';

test.use({ storageState: adminState });

test.describe('operational issues', () => {
    test('triage lists the open seeded issues', async ({ page }) => {
        await page.goto('/issues');
        await expect(page.getByRole('heading', { name: 'Issue triage' })).toBeVisible();
        await expect(page.getByText('Missing order #5001')).toBeVisible();
    });

    test('a notification links to its issue and is marked read', async ({ page }) => {
        await page.goto('/issues');
        const alert = page.locator('li', { hasText: 'Escalated · Stalled shipment #5004' });
        await expect(alert).toBeVisible();
        await expect(alert.getByRole('link')).toHaveAttribute('href', /\/issues\/\d+$/);

        await alert.getByRole('button', { name: 'Mark read' }).click();
        await expect(page).toHaveURL(/\/issues/);
        await expect(page.locator('li', { hasText: 'Escalated · Stalled shipment #5004' })).toHaveCount(0);
    });

    test('the work card saves status, priority, a task and a comment', async ({ page }) => {
        await page.goto('/issues');
        await page.getByRole('link', { name: 'Address check failed #5002' }).first().click();
        await expect(page).toHaveURL(/\/issues\/\d+$/);

        await page.getByLabel('Priority').selectOption('urgent');
        await page.getByLabel('Waiting reason').fill('Waiting for the customer');
        await page.getByLabel('Add task').fill('Email the customer');
        await page.getByRole('button', { name: 'Save work card' }).click();

        await expect(page.getByLabel('Priority')).toHaveValue('urgent');
        await expect(page.getByLabel('Waiting reason')).toHaveValue('Waiting for the customer');
        await expect(page.getByLabel('Task text')).toHaveValue('Email the customer');

        await page.getByLabel('Task complete').check();
        await page.getByRole('button', { name: 'Save work card' }).click();
        await expect(page.getByLabel('Task complete')).toBeChecked();

        await page.getByLabel('Comment').fill('Customer replied, shipping today.');
        await page.getByRole('button', { name: 'Add comment' }).click();
        await expect(page.getByText('Customer replied, shipping today.')).toBeVisible();
    });

    test('an issue is resolved from the triage list', async ({ page }) => {
        await page.goto('/issues');
        const form = page.locator('tr', { hasText: 'Missing order #5001' }).locator('form').filter({ has: page.locator('select[name="status"]') });
        await form.locator('select[name="status"]').selectOption('resolved');
        await form.locator('textarea[name="resolution_note"]').fill('Handled in E2E');
        await form.getByRole('button', { name: 'Save' }).click();

        await expect(page.getByText(/Internal Server Error|Whoops/)).toHaveCount(0);
        await expect(page.locator('.alert, [role="alert"]').first()).toBeVisible();
    });

    test('a carrier claim opened from an issue is linked to it', async ({ page }) => {
        await page.goto('/issues');
        await page.locator('tr', { hasText: 'Stalled shipment #5004' }).getByRole('link', { name: 'Open carrier claim' }).click();
        await expect(page).toHaveURL(/\/carrier-claims\/create\?issue=\d+/);
        await expect(page.locator('input[name="operational_issue_id"]')).not.toHaveValue('');
    });
});
