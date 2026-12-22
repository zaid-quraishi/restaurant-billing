// "Install app" support — one module, imported by every screen's entry (shop,
// pos, kds, captain, floor, onboarding) so install UX + the service worker
// registration behave identically everywhere instead of six copies of the same
// beforeinstallprompt dance. Vanilla JS (no React) since it only ever touches
// document.body directly, outside whatever island happens to be mounted.
const DISMISS_KEY = 'pwa.install.dismissedAt';
const DISMISS_DAYS = 14;

export const isStandalone = () =>
    window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;

export const isIOS = () => /iPad|iPhone|iPod/.test(navigator.userAgent) && !window.MSStream;

// Exposed for InstallButton (ui.jsx) — the header's "Install app" button needs
// the SAME captured beforeinstallprompt event this module intercepts below, so
// tapping it calls the real browser prompt instead of a second capture. A tiny
// pub-sub since the header button can mount/unmount independently of when the
// event actually fires.
let deferredPrompt = null;
const promptListeners = new Set();
function setDeferredPrompt(e) {
    deferredPrompt = e;
    promptListeners.forEach((fn) => {
        fn(e);
    });
}
export const getDeferredPrompt = () => deferredPrompt;
export function onInstallPromptChange(fn) {
    promptListeners.add(fn);
    return () => promptListeners.delete(fn);
}

const recentlyDismissed = () => {
    const at = Number(localStorage.getItem(DISMISS_KEY) || 0);
    return at > 0 && Date.now() - at < DISMISS_DAYS * 86400000;
};

// theme-color meta is set server-side (see partials/pwa-meta.blade.php) —
// reuse it here so the banner matches the restaurant's accent everywhere, with no
// dependency on whichever React island (or none) happens to be mounted on this page.
function themeAccent() {
    return document.querySelector('meta[name="theme-color"]')?.content || '#ef6c1a';
}

function banner({ text, actionLabel, onAction }) {
    const el = document.createElement('div');
    el.className = 'flex items-center gap-3 px-4 py-2.5 text-sm font-semibold text-white';
    el.style.backgroundColor = themeAccent();
    el.innerHTML = `
        <span class="flex-1 leading-tight">${text}</span>
        ${actionLabel ? `<button type="button" class="shrink-0 rounded-lg bg-white/20 px-3 py-1.5 font-bold active:scale-95">${actionLabel}</button>` : ''}
        <button type="button" aria-label="Dismiss" class="shrink-0 text-lg leading-none text-white/80 active:scale-90">&times;</button>
    `;
    const buttons = el.querySelectorAll('button');
    const actionBtn = actionLabel ? buttons[0] : null;
    const closeBtn = actionLabel ? buttons[1] : buttons[0];
    if (actionBtn)
        actionBtn.addEventListener('click', () => {
            onAction();
            el.remove();
        });
    closeBtn.addEventListener('click', () => {
        localStorage.setItem(DISMISS_KEY, String(Date.now()));
        el.remove();
    });
    document.body.prepend(el);
    return el;
}

export function initPwaInstall() {
    if ('serviceWorker' in navigator) {
        window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js').catch(() => {}));
    }

    if (isStandalone()) return;

    // Chrome/Edge/Android: fires when the browser itself decides the page is
    // installable. Always capture it (InstallButton needs it even when the
    // one-time banner below is being skipped because it was already
    // dismissed) — e.preventDefault() suppresses the native mini-infobar in
    // favour of our own UI either way.
    window.addEventListener(
        'beforeinstallprompt',
        (e) => {
            e.preventDefault();
            setDeferredPrompt(e);
            if (!recentlyDismissed()) {
                banner({
                    text: 'Install this app for quick, full-screen access.',
                    actionLabel: 'Install',
                    onAction: () => {
                        e.prompt();
                    },
                });
            }
        },
        { once: true },
    );

    window.addEventListener('appinstalled', () => {
        localStorage.setItem(DISMISS_KEY, String(Date.now()));
        setDeferredPrompt(null);
    });

    // iOS Safari never fires beforeinstallprompt — there's no programmatic install,
    // so point at the manual Share sheet instead. (iOS Chrome/Firefox don't support
    // home-screen install at all; the hint is harmless there, just not actionable.)
    if (isIOS() && !recentlyDismissed()) {
        banner({ text: 'Install this app: tap Share, then "Add to Home Screen".' });
    }
}
