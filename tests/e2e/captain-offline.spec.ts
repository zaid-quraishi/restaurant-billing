import { expect, test } from './fixtures';
import { seedBill } from './money';

// The queue retries every few seconds.
const RETRY = { timeout: 15_000 };

test.use({ expectFailures: true, viewport: { width: 390, height: 844 } });

test('rounds sent offline all arrive later, and a refused one does not hold up the rest', async ({
    page,
}) => {
    seedBill([{ name: 'E2E Dosa', price: 80, gstRate: 5, qty: 1 }], 0, 'paid');
    const send = async (table: string) => {
        await page.getByRole('button', { name: new RegExp(`^${table}\\b`) }).click();
        await page.getByLabel('Add E2E Dosa').first().click();
        await page.getByRole('button', { name: /^Send 1 ·/ }).click();
    };

    // Two sends hang and then fail together, the case where one could overwrite the other.
    let dropConnection = () => {};
    const dropped = new Promise<void>((resolve) => {
        dropConnection = resolve;
    });
    await page.route('**/api/orders', async (route) => {
        await dropped;
        await route.abort('connectionfailed');
    });

    await page.goto('/captain');
    await send('T1');
    await page.getByRole('button', { name: 'Change table' }).click();
    await send('T2');
    dropConnection();
    await expect(page.getByText('2 to sync')).toBeVisible();

    // Back online: the server refuses the round for T1. The newest route wins, so no retry can
    // slip through in between.
    const received: string[] = [];
    await page.route('**/api/orders', async (route) => {
        const body = route.request().postDataJSON();
        received.push(body.uuid);
        if (received.length === 1) {
            await route.fulfill({
                status: 422,
                json: { message: 'One of these dishes is no longer available.' },
            });
        } else {
            await route.continue();
        }
    });

    await expect(page.getByRole('alert')).toContainText('T1: not sent to the kitchen. 1× E2E Dosa', RETRY);
    await expect(page.getByText('to sync')).toHaveCount(0, RETRY);
    expect(new Set(received).size).toBe(2);
    expect(received).toHaveLength(2);

    const floor = await (await page.request.get('/api/floor')).json();
    expect(floor.map((t: { name: string; open_bills: number }) => [t.name, t.open_bills])).toEqual([
        ['T1', 0],
        ['T2', 1],
    ]);
});
