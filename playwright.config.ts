import { randomUUID } from 'node:crypto';
import { defineConfig, devices } from '@playwright/test';
import { AUTH_STATE_PATH } from './tests/e2e/fixtures';

const PORT = 8734;

// Set here so global setup, the PHP server and the test workers all share them. The
// database is wiped on every run, so it is always the test database.
process.env.DB_DATABASE = 'billing_test';
process.env.OWNER_PASSWORD ??= randomUUID();

export default defineConfig({
    testDir: 'tests/e2e',
    globalSetup: './tests/e2e/global-setup.ts',
    // One database and one PHP server, so one test at a time.
    workers: 1,
    forbidOnly: !!process.env.CI,
    retries: process.env.CI ? 1 : 0,
    reporter: 'list',
    use: {
        baseURL: `http://127.0.0.1:${PORT}`,
        trace: 'on-first-retry',
        reducedMotion: 'reduce',
    },
    projects: [
        {
            // Reuses the session from global setup, so the suite stays under the login rate limit.
            name: 'signed-in',
            testIgnore: /guest\.spec\.ts$/,
            use: { ...devices['Desktop Chrome'], storageState: AUTH_STATE_PATH },
        },
        {
            name: 'guest',
            testMatch: /guest\.spec\.ts$/,
            use: { ...devices['Desktop Chrome'] },
        },
    ],
    webServer: {
        command: `php artisan serve --port=${PORT}`,
        url: `http://127.0.0.1:${PORT}/up`,
        reuseExistingServer: false,
        timeout: 60_000,
        env: { APP_URL: `http://127.0.0.1:${PORT}`, SESSION_SECURE_COOKIE: 'false' },
    },
});
