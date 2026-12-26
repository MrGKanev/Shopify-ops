import { test, expect } from '@playwright/test';
import { adminState, operatorState, trackBrowserErrors } from './support.js';

/** Links that log out, download files, leave for an outside service or open third-party dashboards. */
const skippedPaths = [
    /^\/logout/,
    /\/export(\/|$)/,
    /\/download(\/|$)/,
    /\/template(\/|$)/,
    /\/documents\/\d+$/,
    /^\/auth\/google/,
    /\/callback$/,
    /(^|\/)(horizon|pulse|telescope)(\/|$)/,
    /\.(json|csv|txt|xml)$/,
    /^\/(metrics|ready|up)$/,
];
const maximumPages = 400;

/**
 * Visits every same-origin page reachable from the dashboard, one URL per path, and fails on any
 * error status, Laravel exception screen, uncaught script error or console error (CSP included).
 *
 * @param {import('@playwright/test').Page} page
 * @param {string} origin
 * @returns {Promise<{ visited: string[], failures: string[] }>}
 */
async function crawl(page, origin) {
    const errors = trackBrowserErrors(page);
    const queue = ['/dashboard'];
    const seen = new Set(queue);
    const visited = [];
    const failures = [];

    while (queue.length > 0 && visited.length < maximumPages) {
        const target = queue.shift();
        const errorCountBefore = errors.length;
        const response = await page.goto(target, { waitUntil: 'load' });
        visited.push(target);

        const status = response?.status() ?? 0;
        if (status >= 400 || status === 0) {
            failures.push(`${target} -> HTTP ${status}`);
            continue;
        }
        if (!(response.headers()['content-type'] ?? '').startsWith('text/html')) {
            continue;
        }
        if (await page.locator('body').getByText(/Internal Server Error|Whoops, looks like|ErrorException|QueryException/).count()) {
            failures.push(`${target} -> exception screen`);
        }
        const accessibilityProblems = await page.evaluate(() => {
            const problems = [];
            if (document.querySelectorAll('h1').length === 0) {
                problems.push('no h1');
            }
            for (const image of document.querySelectorAll('img:not([alt])')) {
                problems.push(`img without alt: ${image.getAttribute('src')}`);
            }
            for (const control of document.querySelectorAll('input:not([type="hidden"]):not([type="submit"]):not([type="button"]), select, textarea')) {
                const labelled = control.labels?.length || control.getAttribute('aria-label') || control.getAttribute('aria-labelledby') || control.getAttribute('title');
                if (!labelled && control.offsetParent !== null) {
                    problems.push(`unlabelled ${control.tagName.toLowerCase()}[name="${control.getAttribute('name')}"]`);
                }
            }
            for (const button of document.querySelectorAll('button')) {
                if (!button.textContent.trim() && !button.getAttribute('aria-label') && !button.getAttribute('title') && button.offsetParent !== null) {
                    problems.push(`button without a name: ${button.outerHTML.slice(0, 80)}`);
                }
            }

            const cyrillic = (document.querySelector('main')?.innerText ?? '').match(/[\u0400-\u04FF][\u0400-\u04FF\s,.:;!?()-]{3,}/g);
            if (cyrillic) {
                problems.push(`untranslated Bulgarian text in an English page: ${[...new Set(cyrillic)].slice(0, 3).join(' | ')}`);
            }

            return problems;
        });
        failures.push(...accessibilityProblems.map((problem) => `${target} -> ${problem}`));
        if (errors.length > errorCountBefore) {
            failures.push(...errors.slice(errorCountBefore).map((error) => `${target} -> ${error}`));
        }

        const hrefs = await page.locator('a[href]').evaluateAll((links) => links.map((link) => link.href));
        for (const href of hrefs) {
            const url = new URL(href);
            if (url.origin !== origin || skippedPaths.some((pattern) => pattern.test(url.pathname)) || seen.has(url.pathname)) {
                continue;
            }
            seen.add(url.pathname);
            queue.push(url.pathname + url.search);
        }
    }

    test.info().annotations.push({ type: 'pages visited', description: String(visited.length) });

    return { visited, failures };
}

test.describe('crawl as admin', () => {
    test.use({ storageState: adminState });

    test('every reachable page renders without errors', async ({ page, baseURL }) => {
        test.setTimeout(10 * 60_000);
        const { visited, failures } = await crawl(page, new URL(baseURL).origin);

        expect(visited.length, 'the crawl reached too few pages').toBeGreaterThan(40);
        expect(failures).toEqual([]);
    });
});

test.describe('crawl as operator', () => {
    test.use({ storageState: operatorState });

    test('every page an operator is linked to renders without errors', async ({ page, baseURL }) => {
        test.setTimeout(10 * 60_000);
        const { visited, failures } = await crawl(page, new URL(baseURL).origin);

        expect(visited.length).toBeGreaterThan(10);
        expect(visited.filter((path) => path.startsWith('/admin/'))).toEqual([]);
        expect(failures).toEqual([]);
    });

    test('administration pages are forbidden', async ({ page }) => {
        for (const path of ['/admin/settings', '/admin/users', '/admin/stores', '/admin/backups']) {
            const response = await page.goto(path);
            expect(response?.status(), path).toBe(403);
        }
    });
});
