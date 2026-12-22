import { Check, Copy, Download, LayoutGrid, LogOut, MessageCircle, X } from 'lucide-react';
import QRCode from 'qrcode';
import React from 'react';
import { getDeferredPrompt, isIOS, isStandalone, onInstallPromptChange } from './pwa';

// tiny classnames joiner
export const cn = (...a) => a.filter(Boolean).join(' ');

// Sign-out control — posts to /logout with the CSRF token. `dark` for the KDS.
export function LogoutButton({ dark = false }) {
    const token = document.querySelector('meta[name=csrf-token]')?.content || '';
    return (
        <form method="POST" action="/logout">
            <input type="hidden" name="_token" value={token} />
            <button
                type="submit"
                aria-label="Sign out"
                className={cn(
                    'flex h-8 w-8 items-center justify-center rounded-lg transition active:scale-90',
                    dark
                        ? 'bg-white/10 text-stone-300 hover:bg-white/20'
                        : 'bg-stone-100 text-stone-500 hover:bg-stone-200',
                )}
            >
                <LogOut className="h-4 w-4" aria-hidden="true" />
            </button>
        </form>
    );
}

// Indian-format rupee, e.g. ₹1,299.00
export const rupee = (n) =>
    `₹${Number(n || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

export function Button({ variant = 'primary', size = 'md', className, ...p }) {
    const base =
        'inline-flex items-center justify-center gap-2 font-semibold rounded-xl transition duration-200 ease-out ' +
        'active:scale-[.97] disabled:opacity-40 disabled:pointer-events-none select-none touch-manipulation ' +
        'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 focus-visible:ring-offset-cream';
    const sizes = { sm: 'h-9 px-3 text-sm', md: 'h-12 px-4 text-[15px]', lg: 'h-14 px-5 text-base' };
    const variants = {
        primary: 'bg-brand-500 text-white shadow-brand hover:bg-brand-600 hover:-translate-y-px',
        ghost: 'bg-stone-100 text-stone-700 hover:bg-stone-200',
        outline:
            'border border-line bg-surface text-stone-700 shadow-soft hover:bg-stone-50 hover:border-stone-300',
        danger: 'bg-red-500 text-white shadow-[0_4px_14px_-3px_rgb(239_68_68/0.4)] hover:bg-red-600 hover:-translate-y-px',
        success:
            'bg-emerald-600 text-white shadow-[0_4px_14px_-3px_rgb(5_150_105/0.4)] hover:bg-emerald-700 hover:-translate-y-px',
        dark: 'bg-ink text-white shadow-card hover:bg-stone-800 hover:-translate-y-px',
    };
    return <button className={cn(base, sizes[size], variants[variant], className)} {...p} />;
}

export function Card({ className, ...p }) {
    return <div className={cn('bg-surface rounded-2xl border border-line shadow-card', className)} {...p} />;
}

// Veg / non-veg square-dot badge (Indian menu convention)
export function VegDot({ veg }) {
    return (
        <span
            className={cn(
                'inline-flex h-3.5 w-3.5 items-center justify-center rounded-[3px] border',
                veg ? 'border-emerald-600' : 'border-red-600',
            )}
        >
            <span className={cn('h-1.5 w-1.5 rounded-full', veg ? 'bg-emerald-600' : 'bg-red-600')} />
            <span className="sr-only">{veg ? 'Veg' : 'Non-veg'}</span>
        </span>
    );
}

// Elements a focus trap should cycle through.
const FOCUSABLE =
    'a[href],button:not([disabled]),textarea:not([disabled]),input:not([disabled]),select:not([disabled]),[tabindex]:not([tabindex="-1"])';

// Module-level: counts every Sheet that has ever pushed a history entry, and
// doubles as "whose entry is currently on top" — so a hardware/gesture BACK
// only closes the most-recently-opened (topmost) sheet, and stacked sheets
// close one level at a time instead of all together.
let sheetDepth = 0;

// Bottom sheet on mobile, centered dialog on larger screens.
// A11y: focus-trapped while open, Escape closes, focus returns to whatever
// opened it.
// History: opening pushes one state entry (no URL change, so this coexists
// with e.g. shop's own path router, whose popstate handler just re-reads the
// unchanged pathname). While open, popstate closes it. A UI-initiated close
// (✕/scrim/Escape/swipe) walks that entry back off via history.back() instead
// of just calling onClose(), so the stack never grows unbounded across a
// normal open→close→open cycle.
export function Sheet({ open, onClose, children, title }) {
    const startY = React.useRef(null);
    const panelRef = React.useRef(null);
    const restoreFocus = React.useRef(null);
    const historyIdRef = React.useRef(null); // this instance's slot in sheetDepth, while open

    // UI-initiated close: if our entry is still the live top of the stack, pop
    // it — the resulting popstate is caught by the effect below (still
    // attached, since we haven't actually closed yet) and is what calls
    // onClose(), so it fires exactly once either way.
    const requestClose = () => {
        if (historyIdRef.current !== null && historyIdRef.current === sheetDepth) window.history.back();
        else onClose();
    };

    // Trap Tab, close on Escape, and hand focus back to the trigger on close.
    React.useEffect(() => {
        if (!open) return;
        restoreFocus.current = document.activeElement;
        const panel = panelRef.current;
        const focusables = () => Array.from(panel?.querySelectorAll(FOCUSABLE) || []);
        (focusables()[0] || panel)?.focus();

        const onKeyDown = (e) => {
            if (e.key === 'Escape') {
                requestClose();
                return;
            }
            if (e.key !== 'Tab') return;
            const items = focusables();
            if (!items.length) return;
            const first = items[0],
                last = items[items.length - 1];
            if (e.shiftKey && document.activeElement === first) {
                e.preventDefault();
                last.focus();
            } else if (!e.shiftKey && document.activeElement === last) {
                e.preventDefault();
                first.focus();
            }
        };
        document.addEventListener('keydown', onKeyDown);
        return () => {
            document.removeEventListener('keydown', onKeyDown);
            restoreFocus.current?.focus?.();
        };
    }, [open]);

    // A sheet closed by a parent that bypasses requestClose (e.g.
    // pos's closeSheets() flipping several `open` flags directly to switch
    // mobile tabs) leaves its history entry unpopped — harmless, it costs one
    // extra no-op back press until a real back/UI close pops it.
    React.useEffect(() => {
        if (!open) return;
        const myId = ++sheetDepth;
        historyIdRef.current = myId;
        window.history.pushState({ __sheet: myId }, '');

        const onPopState = () => {
            if (historyIdRef.current !== sheetDepth) return; // a nested sheet's entry was popped, not mine
            sheetDepth--;
            onClose();
        };
        window.addEventListener('popstate', onPopState);
        return () => {
            window.removeEventListener('popstate', onPopState);
            historyIdRef.current = null;
        };
    }, [open]);

    if (!open) return null;
    const reduceMotion =
        typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    // Swipe the header down to dismiss (mobile).
    const onTouchStart = (e) => {
        startY.current = e.touches[0].clientY;
    };
    const onTouchEnd = (e) => {
        if (startY.current != null && e.changedTouches[0].clientY - startY.current > 55) requestClose();
        startY.current = null;
    };
    return (
        <div
            className="fixed inset-0 z-50 flex items-end justify-center sm:items-center"
            role="dialog"
            aria-modal="true"
            aria-label={title || 'Dialog'}
        >
            <div
                className={cn(!reduceMotion && 'animate-fade', 'absolute inset-0 bg-ink/50')}
                onClick={requestClose}
            />
            <div
                ref={panelRef}
                tabIndex={-1}
                className={cn(
                    !reduceMotion && 'animate-sheet',
                    'relative flex max-h-[92dvh] w-full flex-col overflow-hidden overscroll-contain rounded-t-3xl bg-surface p-5 pb-[max(1.25rem,env(safe-area-inset-bottom))] shadow-float ring-1 ring-black/5 outline-none sm:max-w-md sm:rounded-3xl',
                )}
            >
                {/* Grab bar + close — swipe down or tap ✕ to dismiss */}
                <div onTouchStart={onTouchStart} onTouchEnd={onTouchEnd} className="relative shrink-0">
                    <div className="mx-auto mb-3 h-1.5 w-10 rounded-full bg-stone-300 sm:hidden" />
                    <button
                        type="button"
                        onClick={requestClose}
                        aria-label="Close"
                        className="absolute -top-1.5 right-0 flex h-8 w-8 items-center justify-center rounded-full bg-stone-100 text-stone-500 transition hover:bg-stone-200 active:scale-90"
                    >
                        <X className="h-4 w-4" aria-hidden="true" />
                    </button>
                    {title && (
                        <div className="font-display mb-3 px-8 text-center text-lg font-bold">{title}</div>
                    )}
                </div>
                <div className="min-h-0 flex-1 overflow-auto overscroll-contain">{children}</div>
            </div>
        </div>
    );
}

// Small pill for status (online/offline/pending)
export function Pill({ tone = 'neutral', children }) {
    const tones = {
        neutral: 'bg-stone-100 text-stone-600 ring-stone-200',
        brand: 'bg-brand-50 text-brand-700 ring-brand-200',
        success: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
        danger: 'bg-red-50 text-red-700 ring-red-200',
    };
    return (
        <span
            className={cn(
                'inline-flex items-center rounded-full px-2.5 py-1 text-xs font-semibold ring-1 ring-inset',
                tones[tone],
            )}
        >
            {children}
        </span>
    );
}

// Logo <img> with an initials-badge fallback — swaps in on load failure (a
// stale/moved asset) instead of leaving a broken-image icon on the till or
// storefront header.
export function LogoImg({ src, name, imgClassName, badgeClassName }) {
    const [failed, setFailed] = React.useState(false);
    if (src && !failed) {
        return <img src={src} alt={name || ''} onError={() => setFailed(true)} className={imgClassName} />;
    }
    return (
        <span
            className={cn(
                'brand-mark flex items-center justify-center font-black text-white shadow-brand',
                badgeClassName,
            )}
        >
            {(name || '?').charAt(0).toUpperCase()}
        </span>
    );
}

// ---- PWA install ----------------------------------------------------------
// Reads the beforeinstallprompt event pwa.js captured (see initPwaInstall) so
// this can offer an explicit, always-there "Install app" affordance beyond
// the one-time dismissible banner. iOS Safari never fires that event — there's
// no programmatic install there, so it shows the manual Share-sheet hint
// instead. Hides itself once already running standalone.
export function InstallButton({ variant = 'icon', dark = false, className }) {
    const [prompt, setPrompt] = React.useState(() => getDeferredPrompt());
    const [installed, setInstalled] = React.useState(() => isStandalone());
    React.useEffect(() => {
        const off = onInstallPromptChange(setPrompt);
        const onInstalled = () => setInstalled(true);
        window.addEventListener('appinstalled', onInstalled);
        return () => {
            off();
            window.removeEventListener('appinstalled', onInstalled);
        };
    }, []);

    if (installed) return null;
    if (!prompt && !isIOS()) return null; // not installable here (no captured prompt yet, or an unsupported browser)

    const label = prompt ? 'Install app' : 'Add to Home Screen';
    const onClick = prompt ? () => prompt.prompt() : undefined;
    const hint = !prompt ? 'Tap Share, then "Add to Home Screen"' : null;

    if (variant === 'icon') {
        return (
            <button
                type="button"
                onClick={onClick}
                disabled={!onClick}
                aria-label={hint || label}
                title={hint || label}
                className={cn(
                    'flex h-8 w-8 items-center justify-center rounded-lg transition active:scale-90',
                    dark
                        ? 'bg-white/10 text-stone-300 hover:bg-white/20'
                        : 'bg-stone-100 text-stone-500 hover:bg-stone-200',
                    className,
                )}
            >
                <Download className="h-4 w-4" aria-hidden="true" />
            </button>
        );
    }
    return (
        <button
            type="button"
            onClick={onClick}
            disabled={!onClick}
            className={cn(
                'flex w-full items-center gap-3 rounded-xl border border-line bg-surface px-3 py-3 text-left font-semibold text-ink shadow-soft transition hover:border-brand-300 active:scale-[.98] disabled:opacity-70',
                className,
            )}
        >
            <Download className="h-5 w-5 text-brand-500" aria-hidden="true" />
            <span>{label}</span>
            {hint && <span className="ml-auto text-xs font-medium text-stone-400">{hint}</span>}
        </button>
    );
}

// ---- App switcher -----------------------------------------------------------
const SCREENS = {
    admin: { name: 'Admin', href: '/admin', letter: 'A', color: 'bg-ink' },
    pos: { name: 'Till', href: '/pos', letter: 'T', color: 'bg-brand-500' },
    kds: { name: 'KDS', href: '/kds', letter: 'K', color: 'bg-stone-700' },
    captain: { name: 'Captain', href: '/captain', letter: 'C', color: 'bg-sky-600' },
    floor: { name: 'Floor', href: '/floor', letter: 'F', color: 'bg-emerald-600' },
};
const ROLE_SCREENS = {
    owner: ['admin', 'pos', 'kds', 'captain', 'floor'],
    cashier: ['pos', 'floor'],
    waiter: ['captain', 'floor'],
    kitchen: ['kds'],
};

// Jump between the screens THIS signed-in user can reach — plain full-page
// links (each role screen is a separate installed PWA too, so a real
// navigation is correct here, not client-side routing) plus a way to share
// any of them to a coworker via ShareApp.
export function AppSwitcher({ variant = 'icon', dark = false, className }) {
    const [open, setOpen] = React.useState(false);
    const role = document.querySelector('meta[name="user-role"]')?.content || '';
    const screens = (ROLE_SCREENS[role] || []).map((k) => SCREENS[k]).filter(Boolean);
    if (!screens.length) return null;

    return (
        <>
            {variant === 'icon' ? (
                <button
                    type="button"
                    onClick={() => setOpen(true)}
                    aria-label="Switch app"
                    className={cn(
                        'flex h-8 w-8 items-center justify-center rounded-lg transition active:scale-90',
                        dark
                            ? 'bg-white/10 text-stone-300 hover:bg-white/20'
                            : 'bg-stone-100 text-stone-500 hover:bg-stone-200',
                        className,
                    )}
                >
                    <LayoutGrid className="h-4 w-4" aria-hidden="true" />
                </button>
            ) : (
                <button
                    type="button"
                    onClick={() => setOpen(true)}
                    className={cn(
                        'flex w-full items-center gap-3 rounded-xl border border-line bg-surface px-3 py-3 text-left font-semibold text-ink shadow-soft transition hover:border-brand-300 active:scale-[.98]',
                        className,
                    )}
                >
                    <LayoutGrid className="h-5 w-5 text-brand-500" aria-hidden="true" />
                    Switch app
                </button>
            )}
            <Sheet open={open} onClose={() => setOpen(false)} title="Switch app">
                <div className="space-y-1.5">
                    {screens.map((s) => (
                        <a
                            key={s.href}
                            href={s.href}
                            className="flex items-center gap-3 rounded-xl border border-line bg-surface px-3 py-3 font-semibold text-ink shadow-soft transition hover:border-brand-300 active:scale-[.98]"
                        >
                            <span
                                className={cn(
                                    'flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-sm font-black text-white',
                                    s.color,
                                )}
                            >
                                {s.letter}
                            </span>
                            {s.name}
                        </a>
                    ))}
                </div>
                <div className="mt-4 border-t border-line pt-4">
                    <ShareApp url={location.origin + location.pathname} title="Share this app's link" />
                </div>
            </Sheet>
        </>
    );
}

// Share a URL to a coworker — WhatsApp deep link, copy, and a QR code to
// scan.
export function ShareApp({ url, title = 'Share' }) {
    const [qr, setQr] = React.useState(null);
    const [copied, setCopied] = React.useState(false);

    React.useEffect(() => {
        QRCode.toDataURL(url, { width: 200, margin: 1, color: { dark: '#1c1714', light: '#ffffff' } })
            .then(setQr)
            .catch(() => setQr(null));
    }, [url]);

    function copy() {
        const done = () => {
            setCopied(true);
            setTimeout(() => setCopied(false), 1800);
        };
        // Fallback for insecure/older contexts where navigator.clipboard is
        // undefined or rejects — a hidden textarea + execCommand('copy').
        const legacyCopy = () => {
            try {
                const ta = document.createElement('textarea');
                ta.value = url;
                ta.setAttribute('readonly', '');
                ta.style.position = 'fixed';
                ta.style.top = '-9999px';
                document.body.appendChild(ta);
                ta.select();
                const ok = document.execCommand('copy');
                document.body.removeChild(ta);
                if (ok) done();
            } catch {
                /* nothing more we can do — the link is still visible to copy by hand */
            }
        };
        if (navigator.clipboard?.writeText) navigator.clipboard.writeText(url).then(done).catch(legacyCopy);
        else legacyCopy();
    }

    return (
        <div className="space-y-3 text-left">
            <div className="text-[11px] font-bold uppercase tracking-wide text-stone-400">{title}</div>
            <div className="truncate rounded-lg bg-warm px-2.5 py-1.5 text-xs font-medium text-stone-500 ring-1 ring-line">
                {url}
            </div>
            <div className="flex flex-wrap gap-2">
                <Button variant="outline" size="sm" onClick={copy}>
                    {copied ? (
                        <>
                            <Check className="h-4 w-4" aria-hidden="true" />
                            Copied
                        </>
                    ) : (
                        <>
                            <Copy className="h-4 w-4" aria-hidden="true" />
                            Copy
                        </>
                    )}
                </Button>
                <a
                    href={`https://wa.me/?text=${encodeURIComponent(url)}`}
                    target="_blank"
                    rel="noreferrer"
                    className="inline-flex h-9 items-center justify-center gap-2 rounded-xl bg-emerald-600 px-3 text-sm font-semibold text-white shadow-[0_4px_14px_-3px_rgb(5_150_105/0.4)] transition hover:bg-emerald-700 active:scale-[.97]"
                >
                    <MessageCircle className="h-4 w-4" aria-hidden="true" />
                    WhatsApp
                </a>
            </div>
            {qr && (
                <img
                    src={qr}
                    alt={`QR code for ${url}`}
                    className="mx-auto h-32 w-32 rounded-lg ring-1 ring-line"
                />
            )}
        </div>
    );
}
