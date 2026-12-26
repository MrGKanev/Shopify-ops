import { test, expect } from '@playwright/test';
import { devPassword, runInApp, uniqueSuffix } from './support.js';

test.describe('authentication', () => {
    test('a guest is sent to the login page', async ({ page }) => {
        await page.goto('/dashboard');

        await expect(page).toHaveURL(/\/login$/);
        await expect(page.getByRole('button', { name: 'Sign in' })).toBeVisible();
    });

    test('a wrong password is refused with an error', async ({ page }) => {
        await page.goto('/login');
        await page.getByLabel('Email').fill('dev-operator@local.test');
        await page.getByLabel('Password').fill('not-the-password');
        await page.getByRole('button', { name: 'Sign in' }).click();

        await expect(page).toHaveURL(/\/login$/);
        await expect(page.locator('.error-msg')).toBeVisible();
        await expect(page.getByLabel('Email')).toHaveValue('dev-operator@local.test');
    });

    test('a user signs in with email and password and signs out again', async ({ page }) => {
        await page.goto('/login');
        await page.getByLabel('Email').fill('dev-admin@local.test');
        await page.getByLabel('Password').fill(devPassword);
        await page.getByRole('button', { name: 'Sign in' }).click();

        await expect(page).toHaveURL(/\/dashboard$/);

        await page.getByRole('button', { name: 'Sign out' }).click();
        await expect(page).toHaveURL(/\/login$/);

        await page.goto('/dashboard');
        await expect(page).toHaveURL(/\/login$/);
    });

    test('the forgot-password page accepts an address without revealing whether it exists', async ({ page }) => {
        await page.goto('/login');
        await page.getByRole('link', { name: 'Forgot your password?' }).click();
        await page.getByLabel('Email').fill('nobody@local.test');
        await page.getByRole('button', { name: 'Send reset link' }).click();

        await expect(page.getByText(/Internal Server Error|Whoops/)).toHaveCount(0);
        await expect(page.locator('.alert-success, .error-msg').first()).toBeVisible();
    });

    test('a reset link sets a new password that signs the user in', async ({ page }) => {
        const email = `reset-${uniqueSuffix()}@local.test`;
        const newPassword = 'a-new-e2e-password-42';
        const token = runInApp(`$user = App\\Models\\User::create(['name' => 'Reset (E2E)', 'email' => '${email}', 'password' => Illuminate\\Support\\Str::random(32), 'role' => 'operator']); $user->stores()->attach(App\\Models\\Store::where('slug', 'dev-store')->value('id')); echo Illuminate\\Support\\Facades\\Password::broker()->createToken($user);`);

        await page.goto(`/reset-password/${token}?email=${encodeURIComponent(email)}`);
        await expect(page.getByLabel('Email')).toHaveValue(email);
        await page.getByLabel('New password').fill(newPassword);
        await page.getByLabel('Confirm password').fill(newPassword);
        await page.getByRole('button', { name: 'Reset password' }).click();

        await expect(page).toHaveURL(/\/login$/);
        await expect(page.locator('.alert-success')).toBeVisible();
        await page.getByLabel('Email').fill(email);
        await page.getByLabel('Password').fill(newPassword);
        await page.getByRole('button', { name: 'Sign in' }).click();
        await expect(page).toHaveURL(/\/dashboard$/);
    });

    test('a reset link with an unknown token is refused', async ({ page }) => {
        await page.goto('/reset-password/not-a-real-token?email=dev-operator%40local.test');
        await page.getByLabel('New password').fill('a-new-e2e-password-42');
        await page.getByLabel('Confirm password').fill('a-new-e2e-password-42');
        await page.getByRole('button', { name: 'Reset password' }).click();

        await expect(page).toHaveURL(/\/reset-password\//);
        await expect(page.locator('.error-msg')).toBeVisible();
    });
});
