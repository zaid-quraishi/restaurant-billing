import type { Page } from '@playwright/test';

// Layout defects measured in the DOM. Unlike screenshots, these give the same answer on
// every platform. Each probe returns a description per defect; an empty list means clean.

/** Installs the helpers the probes share inside the page. */
async function inPage<T>(page: Page, scope: string, probe: (root: Element, h: Helpers) => T): Promise<T> {
    return page.evaluate(
        ({ scope, probe }) => {
            const root = document.querySelector(scope);
            if (!root) throw new Error(`"${scope}" matched nothing`);
            const label = (el: Element) =>
                `<${el.tagName.toLowerCase()}> "${(el.getAttribute('aria-label') || el.textContent || '').trim().slice(0, 40)}"`;
            const texts = () =>
                [...root.querySelectorAll<HTMLElement>('*')].filter(
                    (el) =>
                        el.children.length === 0 &&
                        el.textContent?.trim() &&
                        el.checkVisibility() &&
                        !el.closest('.sr-only'),
                );
            const controls = () =>
                [
                    ...root.querySelectorAll<HTMLElement>(
                        'a[href], button, input:not([type=hidden]), select, textarea',
                    ),
                ].filter((el) => el.checkVisibility() && el.getBoundingClientRect().width > 0);
            return new Function(`return (${probe})`)()(root, { label, texts, controls });
        },
        { scope, probe: probe.toString() },
    ) as Promise<T>;
}

interface Helpers {
    label: (el: Element) => string;
    texts: () => HTMLElement[];
    controls: () => HTMLElement[];
}

export const sidewaysScroll = (page: Page) =>
    page.evaluate(() => {
        const px = document.documentElement.scrollWidth - document.documentElement.clientWidth;
        return px > 1 ? [`page scrolls sideways by ${px}px`] : [];
    });

export const clippedText = (page: Page, scope: string) =>
    inPage(page, scope, (_root, h) =>
        h
            .texts()
            // Single-line truncation with an ellipsis is a design choice.
            .filter((el) => el.scrollWidth - el.clientWidth > 1 && getComputedStyle(el).display !== 'inline')
            .filter((el) => getComputedStyle(el).textOverflow !== 'ellipsis')
            .map((el) => `clipped: ${h.label(el)}`),
    );

export const overlappingText = (page: Page, scope: string) =>
    inPage(page, scope, (_root, h) => {
        const boxes = h.texts().map((el) => ({ el, r: el.getBoundingClientRect() }));
        return boxes.flatMap((a, i) =>
            boxes
                .slice(i + 1)
                .filter(
                    (b) =>
                        Math.min(a.r.right, b.r.right) - Math.max(a.r.left, b.r.left) > 2 &&
                        Math.min(a.r.bottom, b.r.bottom) - Math.max(a.r.top, b.r.top) > 2,
                )
                .map((b) => `overlap: ${h.label(a.el)} and ${h.label(b.el)}`),
        );
    });

export const invisibleText = (page: Page, scope: string) =>
    inPage(page, scope, (_root, h) =>
        h
            .texts()
            .filter((el) => {
                const r = el.getBoundingClientRect();
                return r.width < 1 || r.height < 1 || /^rgba\(.*, 0\)$/.test(getComputedStyle(el).color);
            })
            .map((el) => `invisible: ${h.label(el)}`),
    );

export const brokenImages = (page: Page) =>
    page.evaluate(() =>
        [...document.images]
            .filter((img) => img.complete && img.naturalWidth === 0)
            .map((img) => `broken image: ${img.src}`),
    );

export const coveredControls = (page: Page, scope: string) =>
    inPage(page, scope, (_root, h) =>
        h
            .controls()
            .filter((el) => {
                const r = el.getBoundingClientRect();
                const hit = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
                return hit !== null && !el.contains(hit);
            })
            .map((el) => `covered: ${h.label(el)}`),
    );

/** WCAG 2.2 target size, minimum: 24 by 24 CSS pixels. */
export const smallTargets = (page: Page, scope: string) =>
    inPage(page, scope, (_root, h) =>
        h
            .controls()
            .map((el) => ({ el, r: el.getBoundingClientRect() }))
            .filter(({ r }) => Math.min(r.width, r.height) < 24)
            .map(({ el, r }) => `too small (${Math.round(r.width)}x${Math.round(r.height)}): ${h.label(el)}`),
    );

/** Right edges of the amounts in a bill panel; they must form one column. */
export const amountColumn = (page: Page, scope: string) =>
    inPage(page, scope, (root) =>
        [...root.querySelectorAll('div.justify-between:not(.rounded-xl) > span:last-child')].map((el) =>
            Math.round(el.getBoundingClientRect().right),
        ),
    );

export const layoutShift = (page: Page) =>
    page.evaluate(
        () =>
            new Promise<number>((resolve) => {
                let total = 0;
                new PerformanceObserver((list) => {
                    for (const e of list.getEntries() as unknown as {
                        value: number;
                        hadRecentInput: boolean;
                    }[])
                        if (!e.hadRecentInput) total += e.value;
                }).observe({ type: 'layout-shift', buffered: true });
                setTimeout(() => resolve(total), 1000);
            }),
    );
