import { scan } from './axe';
import { expect, OWNER_EMAIL, ownerPassword, test } from './fixtures';

test('a guest is sent to the login page, and signing in returns to the till', async ({ page }) => {
    await page.goto('/pos');
    await expect(page).toHaveURL(/\/login$/);

    await page.locator('#login').fill(OWNER_EMAIL);
    await page.locator('#password').fill(ownerPassword());
    await page.getByRole('button', { name: 'Sign in' }).click();

    await expect(page).toHaveURL(/\/pos$/);
    await expect(page.getByLabel('Search menu')).toBeVisible();
});

for (const [path, ready] of [
    ['/login', 'form'],
    ['/', '#shop h1'],
]) {
    test(`accessibility: ${path}`, async ({ page }) => {
        await page.goto(path);
        await expect(page.locator(ready).first()).toBeVisible();
        await page.waitForLoadState('networkidle');

        expect(await scan(page)).toEqual([]);
    });
}
