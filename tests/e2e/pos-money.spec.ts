import type { Locator } from '@playwright/test';
import { expect, test } from './fixtures';
import { amountOf, type Bill, seedBill } from './money';

const THALI_AND_LASSI = [
    { name: 'E2E Thali', price: 220, gstRate: 5, qty: 1 },
    { name: 'E2E Lassi', price: 60, gstRate: 12, qty: 2 },
];

async function expectAmounts(scope: Locator, bill: Bill, totalLabel: string): Promise<void> {
    await expect.poll(() => amountOf(scope, 'Sub Total')).toBe(bill.sub);
    expect(await amountOf(scope, 'GST')).toBe(bill.tax);
    expect(await amountOf(scope, totalLabel)).toBe(bill.total);
    if (bill.discount > 0) expect(await amountOf(scope, 'Discount')).toBe(bill.discount);
}

for (const [name, discount] of [
    ['without a discount', 0],
    ['with a discount', 150],
    ['with a discount larger than the bill', 999],
] as const) {
    test(`live bill ${name}: every line and the grand total are right`, async ({ page }) => {
        const bill = seedBill(THALI_AND_LASSI, discount, 'open');

        await page.goto(`/pos?bill=${bill.id}`);
        const panel = page.locator('aside', { hasText: 'Grand Total' });
        await expect(panel.getByText(new RegExp(`Bill #${bill.id}\\b`))).toBeVisible();

        await expectAmounts(panel, bill, 'Grand Total');
    });
}

test('reprint list: a paid bill shows its discount capped at the goods value', async ({ page }) => {
    const bill = seedBill(THALI_AND_LASSI, 999, 'paid');
    expect(bill.total).toBe(0);

    await page.goto('/pos');
    await page.getByRole('button', { name: 'Previous' }).click();
    await page.getByRole('button', { name: new RegExp(`#${bill.id}\\b`) }).click();

    await expectAmounts(page.getByRole('dialog', { name: `Bill #${bill.id}` }), bill, 'Total');
});
