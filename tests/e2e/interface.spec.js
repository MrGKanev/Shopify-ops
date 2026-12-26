import { test, expect } from '@playwright/test';
import { adminState, trackBrowserErrors } from './support.js';

test.use({ storageState: adminState });

test.describe('shared interface', () => {
    test('the theme toggle switches to dark mode and remembers it', async ({ page }) => {
        await page.goto('/dashboard');
        await page.locator('#js-theme-toggle').click();
        await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');

        await page.reload();
        await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');

        await page.locator('#js-theme-toggle').click();
        await expect(page.locator('html')).not.toHaveAttribute('data-theme', 'dark');
    });

    test('the sidebar collapses and stays collapsed after navigation', async ({ page }) => {
        await page.goto('/dashboard');
        await page.locator('#js-sidebar-collapse').click();
        await expect(page.locator('#js-sidebar')).toHaveClass(/collapsed/);

        await page.goto('/push-logs');
        await expect(page.locator('#js-sidebar')).toHaveClass(/collapsed/);
    });

    test('the mobile menu opens and the overlay closes it', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await page.goto('/dashboard');
        await page.locator('#js-hamburger').click();
        await expect(page.locator('#js-sidebar')).toHaveClass(/open/);

        await page.locator('#js-overlay').click({ position: { x: 380, y: 400 } });
        await expect(page.locator('#js-sidebar')).not.toHaveClass(/open/);
    });

    test('the command palette opens with Ctrl+K, finds a page and navigates to it', async ({ page }) => {
        const errors = trackBrowserErrors(page);
        await page.goto('/dashboard');
        const palette = page.locator('[data-command-palette]');

        await page.keyboard.press('Control+k');
        await expect(palette).toBeVisible();
        await expect(page.locator('[data-command-palette-input]')).toBeFocused();

        await page.locator('[data-command-palette-input]').fill('1042');
        await expect(palette.locator('.command-palette-result', { hasText: 'Look up order #1042' })).toBeVisible();

        await page.locator('[data-command-palette-input]').fill('chargebacks');
        await expect(palette.locator('.command-palette-result').first()).toContainText('Disputes');
        await page.keyboard.press('Enter');
        await expect(page).toHaveURL(/\/reports\/disputes$/);

        await page.locator('[data-command-palette-open]').first().click();
        await expect(palette).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(palette).toBeHidden();
        expect(errors).toEqual([]);
    });

    test('tabs show only the selected panel', async ({ page }) => {
        await page.goto('/admin/slack-rules');
        const tabs = page.locator('[data-tabs] [data-tab-target]');
        await expect(tabs.nth(1)).toBeVisible();
        const target = await tabs.nth(1).getAttribute('data-tab-target');

        await tabs.nth(1).click();
        await expect(tabs.nth(1)).toHaveAttribute('aria-selected', 'true');
        await expect(page.locator(`[data-tab-panel="${target}"]`)).toBeVisible();
        await expect(page.locator(`[data-tab-panel]:not([data-tab-panel="${target}"])`).first()).toBeHidden();
    });
});
