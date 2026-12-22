import { scan } from './axe';
import { expect, test } from './fixtures';
import { type Bill, seedBill } from './money';
import * as probe from './probes';

let bill: Bill;

test.beforeAll(() => {
    bill = seedBill(
        [
            { name: 'E2E Idli', price: 60, gstRate: 5, qty: 2 },
            { name: 'E2E Filter Coffee', price: 40, gstRate: 12, qty: 1 },
        ],
        20,
        'open',
    );
});

for (const screen of ['pos', 'kds', 'captain', 'floor']) {
    test(`accessibility: /${screen}`, async ({ page }) => {
        await page.goto(`/${screen}`);
        await expect(page.locator(`#${screen} header`).first()).toBeVisible();
        await page.waitForLoadState('networkidle');

        expect(await scan(page)).toEqual([]);
    });
}

for (const [device, width, height] of [
    ['phone', 375, 812],
    ['tablet', 768, 1024],
    ['desktop', 1280, 800],
] as const) {
    test(`the till has no layout defects on a ${device}`, async ({ page }) => {
        await page.setViewportSize({ width, height });
        await page.goto(`/pos?bill=${bill.id}`);
        await expect(page.getByLabel('Search menu')).toBeVisible();
        await page.waitForLoadState('networkidle');

        expect([
            ...(await probe.sidewaysScroll(page)),
            ...(await probe.clippedText(page, '#pos')),
            ...(await probe.overlappingText(page, '#pos')),
            ...(await probe.invisibleText(page, '#pos')),
            ...(await probe.brokenImages(page)),
            ...(await probe.coveredControls(page, '#pos')),
            ...(await probe.smallTargets(page, '#pos')),
        ]).toEqual([]);

        // Measured on a plain load: opening a takeaway bill by link hides the table list on purpose.
        await page.goto('/pos');
        await page.waitForLoadState('networkidle');
        expect(await probe.layoutShift(page)).toBeLessThan(0.1);
    });
}

test('the amounts on the bill panel form one column', async ({ page }) => {
    await page.goto(`/pos?bill=${bill.id}`);
    await expect(page.locator('#pos aside[aria-label="Bill"]')).toContainText(`Bill #${bill.id}`);

    const edges = await probe.amountColumn(page, '#pos aside[aria-label="Bill"]');
    expect(edges.length).toBeGreaterThan(2);
    expect(Math.max(...edges) - Math.min(...edges)).toBeLessThanOrEqual(2);
});

// Printable width of a roll at 96dpi.
for (const [paper, mm] of [
    ['thermal80', 72],
    ['thermal58', 48],
] as const) {
    test(`the receipt fits ${paper}`, async ({ page }) => {
        await page.setViewportSize({ width: Math.round((mm / 25.4) * 96), height: 1200 });
        await page.emulateMedia({ media: 'print' });
        await page.goto(`/orders/${bill.id}/receipt?paper=${paper}`);
        await expect(page.locator('.receipt')).toBeVisible();

        expect([
            ...(await probe.sidewaysScroll(page)),
            ...(await probe.overlappingText(page, 'body')),
            ...(await probe.invisibleText(page, 'body')),
        ]).toEqual([]);
    });
}
