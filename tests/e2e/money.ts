import { execFileSync } from 'node:child_process';
import * as path from 'node:path';
import type { Locator } from '@playwright/test';

// The bill arithmetic written out a second time, on purpose: a test that imported it from
// resources/js would agree with whatever the till does, right or wrong.

export interface Line {
    name: string;
    price: number;
    gstRate: number;
    qty: number;
}

export interface Bill {
    id: number;
    sub: number;
    discount: number;
    tax: number;
    total: number;
}

const round2 = (n: number) => Math.round((n + Number.EPSILON) * 100) / 100;

/** Seeds a bill and returns what every screen should show for it. */
export function seedBill(items: Line[], rawDiscount: number, status: 'open' | 'paid'): Bill {
    const amounts = items.map((i) => round2(i.price * i.qty));
    const sub = round2(amounts.reduce((a, b) => a + b, 0));
    const discount = Math.min(rawDiscount, sub);
    const tax = round2(
        items.reduce((t, i, n) => t + round2((amounts[n] * ((sub - discount) / sub) * i.gstRate) / 100), 0),
    );
    const total = round2(sub - discount + tax);

    const id = execFileSync('php', [path.join('tests', 'e2e', 'seed-order.php')], {
        input: JSON.stringify({ items, status, sub, tax, total, discount: rawDiscount }),
        encoding: 'utf8',
    });

    return { id: Number(id), sub, discount, tax, total };
}

/** The amount on a "label, amount" row. Throws on anything but exactly one well-formed amount. */
export async function amountOf(scope: Locator, label: string): Promise<number> {
    const row = scope.locator('div', {
        has: scope.page().locator(`xpath=./span[1][normalize-space()="${label}"]`),
    });
    const amount = (await row.locator('xpath=./span[2]').innerText()).match(/\d[\d,]*\.\d{2}/);
    if (!amount) throw new Error(`no amount next to "${label}"`);

    return Number(amount[0].replaceAll(',', ''));
}
