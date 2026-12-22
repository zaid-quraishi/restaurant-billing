import * as path from 'node:path';
import { test as base, expect } from '@playwright/test';

export const OWNER_EMAIL = 'owner@e2e.test';
export const ownerPassword = () => process.env.OWNER_PASSWORD as string;

export const AUTH_STATE_PATH = path.resolve('test-results', '.auth', 'owner.json');

// Every test fails if its page logs a console error, throws, or gets a failed or 4xx/5xx
// response.
export const test = base.extend<{ expectFailures: boolean; cleanPage: undefined }>({
    // For tests that break the network on purpose.
    expectFailures: [false, { option: true }],
    cleanPage: [
        async ({ page, expectFailures }, use) => {
            const problems: string[] = [];
            page.on('console', (m) => m.type() === 'error' && problems.push(`console: ${m.text()}`));
            page.on('pageerror', (e) => problems.push(`exception: ${e.message}`));
            page.on('requestfailed', (r) => {
                // A page that navigates away cancels its own polling requests.
                if (r.failure()?.errorText !== 'net::ERR_ABORTED')
                    problems.push(`request failed: ${r.url()}`);
            });
            page.on('response', (r) => r.status() >= 400 && problems.push(`HTTP ${r.status()}: ${r.url()}`));

            await use(undefined);

            if (!expectFailures) expect(problems).toEqual([]);
        },
        { auto: true },
    ],
});

export { expect };
