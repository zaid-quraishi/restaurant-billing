import { execSync } from 'node:child_process';
import * as fs from 'node:fs';
import * as path from 'node:path';
import { chromium, type FullConfig } from '@playwright/test';
import { AUTH_STATE_PATH, OWNER_EMAIL, ownerPassword } from './fixtures';

/** An empty database with one owner, and that owner's signed-in session on disk. */
export default async function globalSetup(config: FullConfig): Promise<void> {
    const run = (command: string) => execSync(command, { stdio: 'inherit' });
    run('php artisan migrate:fresh --force');
    run(`php artisan app:create-owner ${OWNER_EMAIL} --restaurant="E2E Kitchen"`);

    const browser = await chromium.launch();
    const page = await browser.newPage({ baseURL: config.projects[0].use.baseURL });
    await page.goto('/login');
    await page.locator('#login').fill(OWNER_EMAIL);
    await page.locator('#password').fill(ownerPassword());
    await page.getByRole('button', { name: 'Sign in' }).click();
    await page.waitForURL('**/admin');

    fs.mkdirSync(path.dirname(AUTH_STATE_PATH), { recursive: true });
    await page.context().storageState({ path: AUTH_STATE_PATH });
    await browser.close();
}
