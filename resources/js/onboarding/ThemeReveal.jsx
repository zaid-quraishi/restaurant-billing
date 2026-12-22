import { AlertCircle } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { cn } from '../ui';

// Curated warm defaults for the "or pick a shade" row — always shown, so a
// greyscale logo (or a skipped upload) still has real, tasteful colours to
// choose from instead of the reveal silently failing.
export const DEFAULT_PALETTE = [
    { name: 'Saffron', hex: '#ef6c1a' },
    { name: 'Terracotta', hex: '#c1440e' },
    { name: 'Forest', hex: '#2f6b4f' },
    { name: 'Indigo', hex: '#3730a3' },
    { name: 'Plum', hex: '#7c2d6b' },
];

const HEX_RE = /^#[0-9a-fA-F]{6}$/;

// Scoped keyframes for the one-time entry reveal (logo settle + accent pulse).
// The global app.css prefers-reduced-motion rule zeroes these automatically,
// and the `reduced` prop additionally skips mounting the pulse ring.
const STYLES = `
@keyframes onbLogoSettle { 0% { transform: scale(.6) translateY(18px); opacity: 0; } 100% { transform: scale(1) translateY(0); opacity: 1; } }
.onb-logo-settle { animation: onbLogoSettle .32s cubic-bezier(.2,.8,.2,1) both; }
@keyframes onbPulseRing { 0% { transform: scale(.7); opacity: .85; } 100% { transform: scale(2.8); opacity: 0; } }
.onb-pulse-ring { animation: onbPulseRing .6s ease-out both; }
`;

// Local error line — mirrors main.jsx's ErrorBox styling. Kept in-file rather
// than imported to avoid a circular dependency with the main entry module.
function ErrorLine({ children }) {
    if (!children) return null;
    return (
        <div className="animate-pop flex items-start gap-2 rounded-xl border border-red-200 bg-red-50 px-3 py-2.5 text-left text-sm font-medium text-red-600">
            <AlertCircle className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
            <span>{children}</span>
        </div>
    );
}

function Swatch({ hex, name, selected, onPick, busy }) {
    return (
        <button
            type="button"
            disabled={busy}
            onClick={() => onPick(hex)}
            aria-label={name ? `Use ${name}` : `Use ${hex}`}
            aria-pressed={selected}
            className={cn(
                'flex flex-col items-center gap-1.5 rounded-xl p-2 transition hover:bg-stone-50 active:scale-95 disabled:opacity-50',
                selected && 'bg-stone-50',
            )}
        >
            <span
                className={cn(
                    'h-11 w-11 rounded-full shadow-soft ring-1 ring-black/10 transition',
                    selected && 'ring-2 ring-offset-2 ring-offset-warm ring-brand-500',
                )}
                style={{ background: hex }}
            />
            {name && <span className="text-[11px] font-semibold text-stone-500">{name}</span>}
        </button>
    );
}

/**
 * AccentChooser — the step-4 colour-choice screen. ALWAYS visible once the
 * step settles: there is no phase gate that can strand the owner without the
 * continue buttons. The owner chooses their accent from (a) swatches derived
 * from their logo, (b) five curated presets, or (c) a free native colour
 * picker. Every pick calls `onPickAccent(hex)` — a LOCAL, no-network live
 * preview: the whole wizard re-themes instantly because everything uses the
 * `brand-*` CSS-var utilities. The network write happens later, once, when the
 * owner commits via one of the `children` buttons.
 *
 * On first arrival with a logo-derived accent, a brief one-time settle/pulse
 * animation plays over the logo tile (guarded by a ref so re-picks never
 * replay it) and applies that first accent so the wizard visibly takes on the
 * brand colour.
 */
export default function AccentChooser({
    accentHex,
    candidates = [],
    ownerName,
    restaurantName,
    logoUrl,
    reduced,
    onApplyAccent,
    onPickAccent,
    onReupload,
    error,
    busy,
    children,
}) {
    const [intro, setIntro] = useState(false); // true while the one-time reveal plays
    const startedRef = useRef(false);

    // De-dupe the logo candidates (case-insensitively) and cap at 5.
    const logoSwatches = useMemo(() => {
        const seen = new Set();
        return (candidates || [])
            .filter((h) => HEX_RE.test(h || '') && !seen.has(h.toLowerCase()) && seen.add(h.toLowerCase()))
            .slice(0, 5);
    }, [candidates]);

    // Native picker + hex field state. The text field mirrors the live accent
    // and only fires a pick once it holds a valid #RRGGBB value.
    const [hexText, setHexText] = useState(accentHex || '');
    useEffect(() => {
        setHexText(accentHex || '');
    }, [accentHex]);
    const nativeValue = HEX_RE.test(accentHex || '') ? accentHex.toLowerCase() : '#ef6c1a';

    // One-time entry reveal. Empty deps + ref guard => plays only on the first
    // arrival, never on subsequent re-picks (accentHex changes every pick).
    useEffect(() => {
        if (startedRef.current) return undefined;
        startedRef.current = true;
        if (!accentHex) return undefined; // greyscale / skipped — nothing to reveal
        if (reduced) {
            onApplyAccent(accentHex);
            return undefined;
        }
        setIntro(true);
        const timers = [
            setTimeout(() => onApplyAccent(accentHex), 260), // re-theme mid-reveal
            setTimeout(() => setIntro(false), 900),
        ];
        return () => timers.forEach(clearTimeout);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const eq = (a, b) => a && b && a.toLowerCase() === b.toLowerCase();

    return (
        <div className="mx-auto flex max-w-md flex-col items-center gap-5 py-8 text-center">
            <style>{STYLES}</style>

            <div className="relative flex h-24 w-24 items-center justify-center">
                {intro && (
                    <span
                        className="onb-pulse-ring absolute inset-0 rounded-full"
                        style={{ background: accentHex }}
                        aria-hidden="true"
                    />
                )}
                <div
                    className={cn(
                        'relative flex h-20 w-20 items-center justify-center overflow-hidden rounded-2xl bg-white shadow-panel ring-1 ring-line',
                        intro && 'onb-logo-settle',
                    )}
                >
                    {logoUrl ? (
                        <img src={logoUrl} alt="Your logo" className="h-full w-full object-cover" />
                    ) : (
                        <span className="brand-mark flex h-full w-full items-center justify-center text-2xl font-black text-white">
                            {(restaurantName || 'R').charAt(0).toUpperCase()}
                        </span>
                    )}
                </div>
            </div>

            <div className="space-y-1">
                <h1 className="font-display text-2xl font-bold text-ink">
                    Choose your colour{ownerName ? `, ${ownerName}` : ''}
                </h1>
                <p className="text-[15px] text-stone-500">
                    Tap a shade to see your whole app change instantly. Pick anything you like.
                </p>
            </div>

            {logoSwatches.length > 0 && (
                <div className="w-full space-y-2">
                    <div className="text-[11px] font-bold uppercase tracking-wide text-stone-400">
                        From your logo
                    </div>
                    <div className="flex flex-wrap items-start justify-center gap-2">
                        {logoSwatches.map((hex) => (
                            <Swatch
                                key={hex}
                                hex={hex}
                                selected={eq(accentHex, hex)}
                                busy={busy}
                                onPick={onPickAccent}
                            />
                        ))}
                    </div>
                </div>
            )}

            <div className="w-full space-y-2">
                <div className="text-[11px] font-bold uppercase tracking-wide text-stone-400">
                    {logoSwatches.length > 0 ? 'Or pick a shade' : 'Pick a shade'}
                </div>
                <div className="flex flex-wrap items-start justify-center gap-2">
                    {DEFAULT_PALETTE.map((p) => (
                        <Swatch
                            key={p.hex}
                            hex={p.hex}
                            name={p.name}
                            selected={eq(accentHex, p.hex)}
                            busy={busy}
                            onPick={onPickAccent}
                        />
                    ))}
                </div>
            </div>

            <div className="w-full space-y-2">
                <div className="text-[11px] font-bold uppercase tracking-wide text-stone-400">
                    Or your exact brand colour
                </div>
                <div className="mx-auto flex max-w-xs items-center justify-center gap-2">
                    <input
                        type="color"
                        value={nativeValue}
                        disabled={busy}
                        onChange={(e) => onPickAccent(e.target.value)}
                        aria-label="Pick a custom colour"
                        className="h-11 w-14 cursor-pointer rounded-xl border border-line bg-surface p-1 disabled:opacity-50"
                    />
                    <input
                        type="text"
                        inputMode="text"
                        value={hexText}
                        disabled={busy}
                        placeholder="#RRGGBB"
                        maxLength={7}
                        onChange={(e) => {
                            const v = e.target.value;
                            setHexText(v);
                            if (HEX_RE.test(v)) onPickAccent(v);
                        }}
                        aria-label="Hex colour code"
                        className="tnum w-32 rounded-xl border border-line bg-cream/40 px-3 py-2.5 text-center text-sm font-semibold uppercase tracking-wide transition focus:border-brand-400 focus:bg-white focus:outline-none focus:ring-2 focus:ring-brand-200 disabled:opacity-50"
                    />
                </div>
            </div>

            <div className="w-full space-y-3">
                <ErrorLine>{error}</ErrorLine>
                {children}
                {onReupload && (
                    <button
                        type="button"
                        onClick={onReupload}
                        className="text-xs font-semibold text-stone-400 underline underline-offset-2 transition hover:text-stone-600"
                    >
                        Upload a different logo
                    </button>
                )}
            </div>
        </div>
    );
}
