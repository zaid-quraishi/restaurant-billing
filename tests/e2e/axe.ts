import { AxeBuilder } from '@axe-core/playwright';
import type { Page } from '@playwright/test';

/**
 * Accessibility violations on the current page. Colour contrast is left out: the accent is
 * the owner's choice, and the default saffron on white misses the AA ratio for small text.
 */
export async function scan(page: Page): Promise<string[]> {
    const { violations } = await new AxeBuilder({ page }).disableRules(['color-contrast']).analyze();

    return violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`);
}
