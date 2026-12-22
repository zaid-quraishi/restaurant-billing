// Auto-accent: build a full brand ramp from a logo colour, as CSS custom
// properties. Every existing `brand-*` Tailwind utility re-themes for free;
// no accent → undefined → the saffron defaults in app.css stand.
// Shared by the storefront (shop/main.jsx) and the onboarding theme reveal
// (onboarding/ThemeReveal.jsx) — one recolor mechanism, two call sites.
const hexToRgb = (h) => {
    const m = /^#?([0-9a-f]{6})$/i.exec((h || '').trim());
    if (!m) return null;
    const n = parseInt(m[1], 16);
    return [(n >> 16) & 255, (n >> 8) & 255, n & 255];
};
const clamp = (x) => Math.max(0, Math.min(255, Math.round(x)));
const toHex = (a) => `#${a.map((x) => clamp(x).toString(16).padStart(2, '0')).join('')}`;
const mix = (a, b, t) => a.map((c, i) => c * (1 - t) + b[i] * t);

export function accentStyle(hex) {
    const raw = hexToRgb(hex);
    if (!raw) return undefined;
    const W = [255, 255, 255],
        K = [0, 0, 0];
    const lum = (0.299 * raw[0] + 0.587 * raw[1] + 0.114 * raw[2]) / 255;
    // Darken very light accents so white CTA text stays legible; extreme
    // pastels are the known ceiling — pick a stronger logo colour if a button looks weak.
    const base = lum > 0.62 ? mix(raw, K, (lum - 0.5) * 0.9) : raw;
    const style = { '--shop-accent': toHex(raw), '--color-brand-500': toHex(base) };
    const tints = { 50: 0.92, 100: 0.84, 200: 0.7, 300: 0.5, 400: 0.24 };
    const shades = { 600: 0.14, 700: 0.3, 800: 0.44, 900: 0.56 };
    for (const k in tints) style[`--color-brand-${k}`] = toHex(mix(base, W, tints[k]));
    for (const k in shades) style[`--color-brand-${k}`] = toHex(mix(base, K, shades[k]));
    style['--shadow-brand'] = `0 4px 14px -3px rgb(${base.map(clamp).join(' ')} / 0.40)`;
    return style;
}
