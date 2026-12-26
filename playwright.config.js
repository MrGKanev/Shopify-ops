import { defineConfig, devices } from '@playwright/test';
import { appEnv, baseURL } from './tests/e2e/environment.js';

if (process.env.CI) {
    throw new Error('The Playwright E2E suite runs only locally; it is not part of CI.');
}

export default defineConfig({
    testDir: 'tests/e2e',
    outputDir: 'tests/e2e/.results',
    // One SQLite file and PHP's single-process server: run serially.
    fullyParallel: false,
    workers: 1,
    retries: 0,
    timeout: 60_000,
    reporter: [['list'], ['html', { outputFolder: 'tests/e2e/.report', open: 'never' }]],
    use: {
        baseURL,
        locale: 'en-US',
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
        actionTimeout: 10_000,
    },
    projects: [
        { name: 'setup', testMatch: /auth\.setup\.js/ },
        {
            name: 'chromium',
            use: { ...devices['Desktop Chrome'] },
            dependencies: ['setup'],
        },
    ],
    webServer: {
        command: 'sh tests/e2e/serve.sh',
        url: `${baseURL}/login`,
        env: { ...process.env, ...appEnv },
        reuseExistingServer: false,
        timeout: 180_000,
        stdout: 'ignore',
        stderr: 'pipe',
    },
});
