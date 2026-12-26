import { test as setup, expect } from '@playwright/test';
import { adminState, operatorState } from './support.js';

for (const [role, button, state] of [
    ['admin', 'Login as Admin', adminState],
    ['operator', 'Login as User', operatorState],
]) {
    setup(`sign in as ${role} through the dev shortcut`, async ({ page }) => {
        await page.goto('/login');
        await page.getByRole('button', { name: button }).click();
        await expect(page).toHaveURL(/\/dashboard$/);
        await page.context().storageState({ path: state });
    });
}
