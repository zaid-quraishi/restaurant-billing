import {
    AlertCircle,
    ArrowLeft,
    ArrowRight,
    Camera,
    Check,
    ChefHat,
    Clock,
    Copy,
    ImagePlus,
    IndianRupee,
    Loader2,
    MapPin,
    MessageCircle,
    PartyPopper,
    Phone,
    QrCode,
    ShoppingCart,
    Sparkles,
    Users as UsersIcon,
} from 'lucide-react';
import QRCode from 'qrcode';
import { useEffect, useMemo, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { accentStyle } from '../accent';
import { initPwaInstall } from '../pwa';
import { Button, cn } from '../ui';
import AccentChooser from './ThemeReveal';

const csrf = document.querySelector('meta[name=csrf-token]')?.content || '';
const TOTAL_STEPS = 7;
const STEP_LABELS = ['Welcome', 'Menu', 'Logo', 'Reveal', 'Business', 'Staff', 'Done'];
const SKIPPABLE = new Set([2, 3, 5, 6]);

// Scoped keyframes — the global app.css reduced-motion rule neutralises these
// automatically, same guarantee menu-import's imwSweep relies on.
const STYLES = `
@keyframes onbSlide { from { opacity: 0; transform: translateY(14px); } to { opacity: 1; transform: none; } }
.onb-slide { animation: onbSlide .38s cubic-bezier(.2,.8,.2,1) both; }
@keyframes onbSkeleton { 0%, 100% { opacity: .55; } 50% { opacity: 1; } }
.onb-skeleton { animation: onbSkeleton 1.3s ease-in-out infinite; }
`;

const FALLBACK_STATE = {
    owner_name: null,
    restaurant_name: null,
    logo_url: null,
    accent_color: null,
    onboarding: { status: 'active', current_step: 1, skipped: [] },
    progress: { menu: false, logo: false, business: false, staff: false },
    business: { address: '', hours: '', phone: '', upi_id: '', upi_name: '' },
    storefront_url: '/',
    login_url: '/login',
};

async function post(path, body) {
    let res;
    try {
        res = await fetch(path, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, Accept: 'application/json' },
            body: JSON.stringify(body),
            // manual: a stray 3xx becomes an opaqueredirect (ok:false → throws)
            // instead of being read as a silent success.
            redirect: 'manual',
            // keepalive: lets this write survive a bump()-then-navigation so the
            // resume-pointer isn't cancelled by window.location.href.
            keepalive: true,
        });
    } catch {
        throw new Error("Couldn't reach the server — check your connection and try again.");
    }
    if (res.status === 429) throw new Error('Please wait a moment and try again.');
    const data = await res.json().catch(() => ({}));
    if (!res.ok)
        throw new Error(
            data.message ||
                Object.values(data.errors || {})[0]?.[0] ||
                'Something went wrong — please try again.',
        );
    return data;
}

async function postForm(path, formData) {
    let res;
    try {
        res = await fetch(path, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' },
            body: formData,
            redirect: 'manual',
        });
    } catch {
        throw new Error("Couldn't reach the server — check your connection and try again.");
    }
    if (res.status === 429) throw new Error('Please wait a moment and try again.');
    const data = await res.json().catch(() => ({}));
    if (!res.ok)
        throw new Error(
            data.message ||
                Object.values(data.errors || {})[0]?.[0] ||
                'Something went wrong — please try again.',
        );
    return data;
}

// Best-effort bookkeeping — never blocks the UI on failure. Derived progress
// (MenuItem::exists() etc.) is the real source of truth; this only tracks the
// resume pointer + explicit skips.
function bump(step, action, currentStep) {
    post('/welcome/step', { step, action, current_step: currentStep }).catch(() => {});
}

const inputCls =
    'w-full rounded-xl border border-line bg-cream/40 p-2.5 text-sm transition focus:border-brand-400 focus:bg-white focus:outline-none focus:ring-2 focus:ring-brand-200 disabled:cursor-not-allowed disabled:opacity-60';

function ErrorBox({ children }) {
    if (!children) return null;
    return (
        <div className="animate-pop flex items-start gap-2 rounded-xl border border-red-200 bg-red-50 px-3 py-2.5 text-left text-sm font-medium text-red-600">
            <AlertCircle className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
            <span>{children}</span>
        </div>
    );
}

function Field({ label, icon: Icon, children }) {
    return (
        <div>
            <label className="mb-1 flex items-center gap-1.5 text-sm font-semibold text-ink">
                {Icon && <Icon className="h-3.5 w-3.5 text-stone-400" aria-hidden="true" />}
                {label}
            </label>
            {children}
        </div>
    );
}

const BACKABLE = new Set([3, 5, 6]);

// ==================================================================== Header
function Header({ step, onSkip, onBack, name }) {
    const pct = Math.round((step / TOTAL_STEPS) * 100);
    return (
        <header className="sticky top-0 z-20 border-b border-line bg-surface/90 shadow-soft backdrop-blur">
            <div className="mx-auto flex max-w-xl items-center gap-3 px-4 py-3">
                {BACKABLE.has(step) ? (
                    <button
                        type="button"
                        onClick={onBack}
                        aria-label="Back"
                        className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-stone-100 text-stone-500 transition hover:bg-stone-200 active:scale-90"
                    >
                        <ArrowLeft className="h-5 w-5" aria-hidden="true" />
                    </button>
                ) : (
                    <span className="brand-mark flex h-9 w-9 shrink-0 items-center justify-center rounded-lg font-black text-white shadow-brand ring-1 ring-white/20">
                        {(name || 'R').charAt(0).toUpperCase()}
                    </span>
                )}
                <div className="min-w-0 flex-1">
                    <div className="font-display truncate text-[15px] font-bold leading-tight text-ink">
                        Getting set up
                    </div>
                    <div className="text-[11px] font-semibold text-stone-400">
                        Step {step} of {TOTAL_STEPS} · {STEP_LABELS[step - 1]}
                    </div>
                </div>
                {SKIPPABLE.has(step) && (
                    <button
                        type="button"
                        onClick={onSkip}
                        className="shrink-0 text-xs font-semibold text-stone-400 underline underline-offset-2 transition hover:text-stone-600"
                    >
                        Set up later
                    </button>
                )}
            </div>
            <div className="h-1 w-full bg-line">
                <div
                    className="h-full bg-brand-500 transition-all duration-300 ease-out"
                    style={{ width: `${pct}%` }}
                />
            </div>
        </header>
    );
}

// ==================================================================== Step 1
function StepWelcome({ loading, name, restaurantName, onNext, onExplore }) {
    if (loading) {
        return (
            <div className="mx-auto flex max-w-md flex-col items-center gap-4 py-10 text-center">
                <div className="onb-skeleton h-16 w-16 rounded-2xl bg-stone-200" />
                <div className="onb-skeleton h-7 w-56 rounded-lg bg-stone-200" />
                <div className="onb-skeleton h-4 w-72 rounded-lg bg-stone-200" />
            </div>
        );
    }
    return (
        <div className="onb-slide mx-auto flex max-w-md flex-col items-center gap-6 py-10 text-center">
            <div className="brand-mark flex h-16 w-16 items-center justify-center rounded-2xl text-3xl font-black text-white shadow-brand ring-1 ring-white/20">
                {(name || 'R').charAt(0).toUpperCase()}
            </div>
            <div>
                <h1 className="font-display text-3xl font-bold leading-tight text-ink">
                    Welcome{name ? `, ${name}` : ''} 👋
                </h1>
                <p className="mt-2 text-[15px] text-stone-500">
                    Let's get {restaurantName || 'your restaurant'} ready to take orders — about 2 minutes.
                </p>
            </div>
            <Button size="lg" className="w-full" onClick={onNext}>
                <Sparkles className="h-5 w-5" aria-hidden="true" />
                Let's go
            </Button>
            <button
                type="button"
                onClick={onExplore}
                className="text-sm font-semibold text-stone-400 underline underline-offset-2 transition hover:text-stone-600"
            >
                I'll explore on my own
            </button>
        </div>
    );
}

// ==================================================================== Step 2
function StepMenu({ onSkip }) {
    return (
        <div className="onb-slide mx-auto max-w-md space-y-5 py-8 text-center">
            <div className="brand-mark mx-auto flex h-14 w-14 items-center justify-center rounded-2xl text-white shadow-brand">
                <Camera className="h-7 w-7" aria-hidden="true" />
            </div>
            <div>
                <h1 className="font-display text-2xl font-bold text-ink">
                    Snap your menu — we'll build it for you
                </h1>
                <p className="mt-1.5 text-[15px] text-stone-500">
                    Photograph your printed menu and our AI reads every dish, price and category. No typing.
                </p>
            </div>
            <div className="space-y-2.5">
                <Button
                    size="lg"
                    className="w-full"
                    onClick={() => {
                        bump('menu', 'done', 2);
                        window.location.href = '/menu-import?from=onboarding';
                    }}
                >
                    <Sparkles className="h-5 w-5" aria-hidden="true" />
                    Import with AI
                </Button>
                <a
                    href="/admin/menu-items"
                    className="block text-sm font-semibold text-brand-600 hover:text-brand-700"
                >
                    Add dishes manually instead
                </a>
            </div>
            <button
                type="button"
                onClick={onSkip}
                className="text-sm font-semibold text-stone-400 underline underline-offset-2 transition hover:text-stone-600"
            >
                Skip — I'll add my menu later
            </button>
        </div>
    );
}

// ==================================================================== Step 3
function StepLogo({ onUploaded, onSkip }) {
    const [preview, setPreview] = useState(null);
    const [file, setFile] = useState(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [dragOver, setDragOver] = useState(false);
    const fileRef = useRef(null);

    function pick(f) {
        if (!f) return;
        if (f.type === 'image/heic' || f.type === 'image/heif' || /\.heic$|\.heif$/i.test(f.name)) {
            setError(
                "iPhone HEIC photos aren't supported here. In your iPhone's Camera settings choose 'Most Compatible', or upload a PNG/JPG.",
            );
            return;
        }
        if (f.type === 'image/svg+xml' || /\.svg$/i.test(f.name)) {
            setError('SVG logos aren’t supported — export a PNG or JPG, or skip and pick a colour manually.');
            return;
        }
        if (!f.type.startsWith('image/')) {
            setError("That's not an image we can read — try a PNG or JPG.");
            return;
        }
        setError('');
        setFile(f);
        const r = new FileReader();
        r.onload = () => setPreview(r.result);
        r.readAsDataURL(f);
    }

    async function use() {
        if (!file || busy) return;
        setBusy(true);
        setError('');
        try {
            const fd = new FormData();
            fd.append('logo', file);
            const { logo_url: logoUrl, accent, candidates } = await postForm('/welcome/logo', fd);
            onUploaded({ logoUrl, accent, candidates });
        } catch (e) {
            setError(e.message);
        } finally {
            setBusy(false);
        }
    }

    return (
        <div className="onb-slide mx-auto max-w-md space-y-5 py-6 text-center">
            <div>
                <h1 className="font-display text-2xl font-bold text-ink">Add your logo</h1>
                <p className="mt-1.5 text-[15px] text-stone-500">
                    This becomes your app + website logo. We'll pick a colour from it to theme everything.
                </p>
            </div>

            <input
                ref={fileRef}
                type="file"
                accept="image/*"
                className="sr-only"
                onChange={(e) => {
                    pick(e.target.files?.[0]);
                    e.target.value = '';
                }}
            />

            <div
                role="button"
                tabIndex={0}
                onClick={() => fileRef.current?.click()}
                onKeyDown={(e) => {
                    if (e.key === 'Enter' || e.key === ' ') {
                        e.preventDefault();
                        fileRef.current?.click();
                    }
                }}
                onDragOver={(e) => {
                    e.preventDefault();
                    setDragOver(true);
                }}
                onDragLeave={() => setDragOver(false)}
                onDrop={(e) => {
                    e.preventDefault();
                    setDragOver(false);
                    pick(e.dataTransfer.files?.[0]);
                }}
                className={cn(
                    'mx-auto flex max-w-xs cursor-pointer flex-col items-center justify-center gap-3 rounded-2xl border-2 border-dashed px-4 py-10 text-center transition duration-200 active:scale-[.99]',
                    dragOver
                        ? 'border-brand-500 bg-brand-100 scale-[1.01]'
                        : 'border-brand-300 bg-brand-50 hover:border-brand-400 hover:bg-brand-100',
                )}
            >
                {preview ? (
                    <img
                        src={preview}
                        alt="Your logo preview"
                        className="h-20 w-20 rounded-xl object-cover shadow-soft"
                    />
                ) : (
                    <div className="flex h-14 w-14 items-center justify-center rounded-full bg-white/70 text-brand-500 shadow-soft">
                        <ImagePlus className="h-6 w-6" aria-hidden="true" />
                    </div>
                )}
                <span className="font-semibold text-brand-700">
                    {preview ? 'Looking good — tap to change' : 'Tap or drag your logo in'}
                </span>
                <span className="text-xs text-stone-500">PNG or JPG — any size, we'll optimize it</span>
            </div>

            <ErrorBox>{error}</ErrorBox>

            <div className="space-y-2.5">
                <Button size="lg" className="w-full" disabled={!file || busy} onClick={use}>
                    {busy ? (
                        <>
                            <Loader2 className="h-5 w-5 animate-spin" aria-hidden="true" />
                            Reading your logo's colour…
                        </>
                    ) : (
                        <>
                            <Check className="h-5 w-5" aria-hidden="true" />
                            Use this logo
                        </>
                    )}
                </Button>
                <button
                    type="button"
                    onClick={onSkip}
                    className="text-sm font-semibold text-stone-400 underline underline-offset-2 transition hover:text-stone-600"
                >
                    No logo yet? Skip — we'll keep the classic saffron look
                </button>
            </div>
        </div>
    );
}

// ==================================================================== Step 4
function StepReveal({
    accent,
    candidates,
    ownerName,
    restaurantName,
    logoUrl,
    reduced,
    onApplyAccent,
    onContinue,
    onStartNow,
    onReupload,
}) {
    const [busy, setBusy] = useState(false);
    const [pickError, setPickError] = useState('');

    // Every pick is LOCAL ONLY — set the selection and live-preview the theme.
    // No network per pick; the whole wizard re-themes via the brand-* CSS vars.
    const pick = (hex) => {
        accent.set(hex);
        onApplyAccent(hex);
    };

    // Commit once, on continue: POST /welcome/theme only when there's an accent
    // to persist. `hex` defaults to the current selection but is passed
    // explicitly (null) by the keep-default path, which fires before the
    // accent.set(null) re-render lands.
    async function commitAndContinue(next, hex = accent.value) {
        setBusy(true);
        setPickError('');
        try {
            if (hex) await post('/welcome/theme', { accent: hex });
            next();
        } catch (e) {
            setPickError(e.message);
        } finally {
            setBusy(false);
        }
    }

    return (
        <div className="onb-slide">
            <AccentChooser
                accentHex={accent.value}
                candidates={candidates}
                ownerName={ownerName}
                restaurantName={restaurantName}
                logoUrl={logoUrl}
                reduced={reduced}
                onApplyAccent={onApplyAccent}
                onPickAccent={pick}
                onReupload={onReupload}
                error={pickError}
                busy={busy}
            >
                <Button
                    size="lg"
                    className="w-full"
                    onClick={() => commitAndContinue(onContinue)}
                    disabled={busy}
                >
                    <ArrowRight className="h-5 w-5" aria-hidden="true" />
                    Love it — continue
                </Button>
                <button
                    type="button"
                    onClick={() => commitAndContinue(onStartNow)}
                    disabled={busy}
                    className="w-full text-sm font-semibold text-brand-600 underline underline-offset-2 transition hover:text-brand-700 disabled:opacity-50"
                >
                    Start using the app now
                </button>
                <button
                    type="button"
                    onClick={() => {
                        accent.set(null);
                        onApplyAccent(undefined);
                        commitAndContinue(onContinue, null);
                    }}
                    disabled={busy}
                    className="w-full text-sm font-semibold text-stone-400 underline underline-offset-2 transition hover:text-stone-600 disabled:opacity-50"
                >
                    Keep the classic saffron look
                </button>
            </AccentChooser>
        </div>
    );
}

// ==================================================================== Step 5
function StepBusiness({ initial, onSaved, onSkip }) {
    const [f, setF] = useState(initial);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const set = (k) => (e) => setF((s) => ({ ...s, [k]: e.target.value }));

    async function save() {
        if (busy) return;
        setBusy(true);
        setError('');
        try {
            await post('/welcome/business', f);
            onSaved();
        } catch (e) {
            setError(e.message);
        } finally {
            setBusy(false);
        }
    }

    return (
        <div className="onb-slide mx-auto max-w-md space-y-4 py-6">
            <div className="text-center">
                <h1 className="font-display text-2xl font-bold text-ink">Business details</h1>
                <p className="mt-1.5 text-[15px] text-stone-500">
                    Your storefront and receipts need these — collect once, low-friction. All optional.
                </p>
            </div>

            <div className="space-y-3 rounded-2xl border border-line bg-surface p-4 shadow-panel">
                <Field label="Address" icon={MapPin}>
                    <textarea
                        rows={2}
                        maxLength={1000}
                        value={f.address || ''}
                        onChange={set('address')}
                        placeholder="Shop no., street, area, city"
                        className={cn(inputCls, 'resize-none')}
                    />
                </Field>
                <Field label="Opening hours" icon={Clock}>
                    <input
                        maxLength={255}
                        value={f.hours || ''}
                        onChange={set('hours')}
                        placeholder="e.g. 11 AM – 11 PM, all days"
                        className={inputCls}
                    />
                </Field>
                <Field label="Phone" icon={Phone}>
                    <input
                        maxLength={50}
                        value={f.phone || ''}
                        onChange={set('phone')}
                        placeholder="10-digit mobile number"
                        className={inputCls}
                    />
                </Field>
                <Field label="UPI ID" icon={IndianRupee}>
                    <input
                        maxLength={255}
                        value={f.upi_id || ''}
                        onChange={set('upi_id')}
                        placeholder="yourshop@upi"
                        className={inputCls}
                    />
                    <p className="mt-1 text-xs text-stone-400">
                        So diners can pay your bill QR and order online.
                    </p>
                </Field>
                <Field label="UPI payee name">
                    <input
                        maxLength={255}
                        value={f.upi_name || ''}
                        onChange={set('upi_name')}
                        placeholder="Name shown on the payment app"
                        className={inputCls}
                    />
                </Field>
            </div>

            <ErrorBox>{error}</ErrorBox>

            <div className="space-y-2.5">
                <Button size="lg" className="w-full" onClick={save} disabled={busy}>
                    {busy ? (
                        <>
                            <Loader2 className="h-5 w-5 animate-spin" aria-hidden="true" />
                            Saving…
                        </>
                    ) : (
                        <>
                            <Check className="h-5 w-5" aria-hidden="true" />
                            Save &amp; continue
                        </>
                    )}
                </Button>
                <button
                    type="button"
                    onClick={onSkip}
                    className="mx-auto block text-sm font-semibold text-stone-400 underline underline-offset-2 transition hover:text-stone-600"
                >
                    Set up later
                </button>
            </div>
        </div>
    );
}

// ==================================================================== Step 6
const ROLES = [
    { key: 'cashier', label: 'Cashier', desc: 'Signs in on the POS till', icon: ShoppingCart },
    { key: 'waiter', label: 'Waiter', desc: 'Signs in on the floor screen', icon: UsersIcon },
    { key: 'kitchen', label: 'Kitchen', desc: 'Signs in on the kitchen display', icon: ChefHat },
];

function ShareCard({ cred, loginUrl, restaurantName }) {
    const [qr, setQr] = useState(null);
    const [copied, setCopied] = useState(false);

    useEffect(() => {
        QRCode.toDataURL(loginUrl, { width: 220, margin: 1, color: { dark: '#1c1714', light: '#ffffff' } })
            .then(setQr)
            .catch(() => {});
    }, [loginUrl]);

    const shareText = `Your login for ${restaurantName || 'your restaurant'}:\nURL: ${loginUrl}\nUsername: ${cred.username}\nPassword: ${cred.password}`;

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
                ta.value = shareText;
                ta.setAttribute('readonly', '');
                ta.style.position = 'fixed';
                ta.style.top = '-9999px';
                document.body.appendChild(ta);
                ta.select();
                const ok = document.execCommand('copy');
                document.body.removeChild(ta);
                if (ok) done();
            } catch {
                /* nothing more we can do — leave the visible text to copy by hand */
            }
        };
        if (navigator.clipboard?.writeText) {
            navigator.clipboard.writeText(shareText).then(done).catch(legacyCopy);
        } else {
            legacyCopy();
        }
    }

    return (
        <div className="animate-pop space-y-3 rounded-2xl border border-line bg-surface p-4 text-left shadow-panel">
            {cred.renamed && (
                <p className="text-xs font-medium text-amber-600">
                    We picked "{cred.username}" — that one was taken.
                </p>
            )}
            <div className="rounded-xl bg-warm p-3 ring-1 ring-line">
                <div className="text-[11px] font-bold uppercase tracking-wide text-stone-400">Username</div>
                <div className="tnum text-lg font-bold text-ink">{cred.username}</div>
                <div className="mt-2 text-[11px] font-bold uppercase tracking-wide text-stone-400">
                    Password
                </div>
                <div className="tnum text-lg font-bold text-ink">{cred.password}</div>
            </div>
            <p className="text-xs text-stone-400">
                Only your team can sign in here — it's your restaurant's private login. Password is shown
                once; reset it anytime from Staff.
            </p>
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
                    href={`https://wa.me/?text=${encodeURIComponent(shareText)}`}
                    target="_blank"
                    rel="noreferrer"
                    className="inline-flex h-9 items-center justify-center gap-2 rounded-xl bg-emerald-600 px-3 text-sm font-semibold text-white shadow-[0_4px_14px_-3px_rgb(5_150_105/0.4)] transition hover:bg-emerald-700 active:scale-[.97]"
                >
                    <MessageCircle className="h-4 w-4" aria-hidden="true" />
                    WhatsApp
                </a>
                {qr && (
                    <span className="inline-flex items-center gap-2 rounded-xl border border-line bg-cream px-2 py-1 text-xs font-semibold text-stone-500">
                        <QrCode className="h-4 w-4" aria-hidden="true" /> scan below
                    </span>
                )}
            </div>
            {qr && (
                <img
                    src={qr}
                    alt={`QR code for the staff login link, ${loginUrl}`}
                    className="mx-auto h-32 w-32 rounded-lg ring-1 ring-line"
                />
            )}
        </div>
    );
}

function StepStaff({ loginUrl, restaurantName, onDone, onSkip }) {
    const [role, setRole] = useState(null);
    const [name, setName] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [cred, setCred] = useState(null);
    const [addedCount, setAddedCount] = useState(0);

    async function generate() {
        if (!name.trim() || !role || busy) return;
        setBusy(true);
        setError('');
        try {
            const res = await post('/welcome/staff', { name: name.trim(), role });
            setCred(res);
            setAddedCount((c) => c + 1);
        } catch (e) {
            setError(e.message);
        } finally {
            setBusy(false);
        }
    }

    function addAnother() {
        setRole(null);
        setName('');
        setCred(null);
        setError('');
    }

    return (
        <div className="onb-slide mx-auto max-w-md space-y-4 py-6 text-center">
            <div>
                <h1 className="font-display text-2xl font-bold text-ink">Add your team</h1>
                <p className="mt-1.5 text-[15px] text-stone-500">
                    Create a login for each cashier, waiter or kitchen hand — hand it over on the spot.
                </p>
            </div>

            {!cred && (
                <>
                    <div className="grid grid-cols-3 gap-2">
                        {ROLES.map((r) => (
                            <button
                                key={r.key}
                                type="button"
                                onClick={() => setRole(r.key)}
                                className={cn(
                                    'flex flex-col items-center gap-1.5 rounded-xl border p-3 transition active:scale-95',
                                    role === r.key
                                        ? 'border-brand-400 bg-brand-50 shadow-soft'
                                        : 'border-line bg-surface hover:border-brand-200',
                                )}
                            >
                                <r.icon
                                    className={cn(
                                        'h-5 w-5',
                                        role === r.key ? 'text-brand-600' : 'text-stone-400',
                                    )}
                                    aria-hidden="true"
                                />
                                <span className="text-xs font-bold text-ink">{r.label}</span>
                                <span className="text-[10px] text-stone-400">{r.desc}</span>
                            </button>
                        ))}
                    </div>

                    {role && (
                        <div className="animate-pop space-y-2.5 text-left">
                            <Field label="Their name">
                                <input
                                    value={name}
                                    onChange={(e) => setName(e.target.value)}
                                    placeholder="e.g. Ravi Kumar"
                                    className={inputCls}
                                />
                            </Field>
                            <ErrorBox>{error}</ErrorBox>
                            <Button
                                size="lg"
                                className="w-full"
                                onClick={generate}
                                disabled={!name.trim() || busy}
                            >
                                {busy ? (
                                    <>
                                        <Loader2 className="h-5 w-5 animate-spin" aria-hidden="true" />
                                        Creating…
                                    </>
                                ) : (
                                    <>
                                        <Sparkles className="h-5 w-5" aria-hidden="true" />
                                        Generate login
                                    </>
                                )}
                            </Button>
                        </div>
                    )}
                </>
            )}

            {cred && <ShareCard cred={cred} loginUrl={loginUrl} restaurantName={restaurantName} />}

            <div className="space-y-2.5 pt-1">
                {cred ? (
                    <>
                        <Button variant="outline" size="lg" className="w-full" onClick={addAnother}>
                            <UsersIcon className="h-5 w-5" aria-hidden="true" />
                            Add another
                        </Button>
                        <Button size="lg" className="w-full" onClick={onDone}>
                            <Check className="h-5 w-5" aria-hidden="true" />
                            Done
                        </Button>
                    </>
                ) : (
                    <button
                        type="button"
                        onClick={addedCount > 0 ? onDone : onSkip}
                        className="text-sm font-semibold text-stone-400 underline underline-offset-2 transition hover:text-stone-600"
                    >
                        {addedCount > 0 ? 'Done adding staff' : "Skip — I'll add my team later"}
                    </button>
                )}
            </div>
        </div>
    );
}

// ==================================================================== Step 7
function StepDone({ ownerName, progress, storefrontUrl, loginUrl }) {
    const tiles = [
        { label: 'Menu', done: progress.menu },
        { label: 'Look', done: progress.logo },
        { label: 'Team', done: progress.staff },
    ];
    return (
        <div className="onb-slide mx-auto max-w-md py-8 text-center">
            <svg viewBox="0 0 52 52" className="mx-auto h-20 w-20" role="img" aria-label="Success">
                <circle cx="26" cy="26" r="24" fill="none" stroke="#059669" strokeWidth="3" />
                <path
                    fill="none"
                    stroke="#059669"
                    strokeWidth="4"
                    strokeLinecap="round"
                    strokeLinejoin="round"
                    d="M14 27l8 8 16-16"
                />
            </svg>
            <h1 className="font-display mt-4 text-2xl font-bold text-ink">
                <PartyPopper className="mr-1.5 inline-block h-6 w-6 text-brand-500" aria-hidden="true" />
                You're live{ownerName ? `, ${ownerName}` : ''}.
            </h1>
            <div className="mx-auto mt-5 grid max-w-xs grid-cols-3 gap-2">
                {tiles.map((t) => (
                    <div
                        key={t.label}
                        className={cn(
                            'rounded-xl border p-2.5',
                            t.done ? 'border-emerald-200 bg-emerald-50' : 'border-line bg-surface',
                        )}
                    >
                        <div
                            className={cn(
                                'text-sm font-bold',
                                t.done ? 'text-emerald-700' : 'text-stone-400',
                            )}
                        >
                            {t.done ? '✓' : '—'}
                        </div>
                        <div className="text-[11px] font-semibold text-stone-500">{t.label}</div>
                    </div>
                ))}
            </div>
            {!(progress.menu && progress.logo && progress.business && progress.staff) && (
                <p className="mt-3 text-xs text-stone-400">
                    Anything skipped stays on your dashboard checklist — finish it anytime.
                </p>
            )}
            <div className="mx-auto mt-6 space-y-2 rounded-2xl border border-line bg-surface p-4 text-left shadow-panel">
                <div>
                    <div className="text-[11px] font-bold uppercase tracking-wide text-stone-400">
                        Your storefront
                    </div>
                    <a
                        href={storefrontUrl}
                        className="break-all text-sm font-semibold text-brand-600 hover:underline"
                    >
                        {storefrontUrl}
                    </a>
                </div>
                <div>
                    <div className="text-[11px] font-bold uppercase tracking-wide text-stone-400">
                        Staff login
                    </div>
                    <a
                        href={loginUrl}
                        className="break-all text-sm font-semibold text-brand-600 hover:underline"
                    >
                        {loginUrl}
                    </a>
                </div>
            </div>
            <a
                href="/admin"
                className="mt-6 inline-flex h-12 w-full items-center justify-center gap-2 rounded-xl bg-brand-500 px-5 text-[15px] font-semibold text-white shadow-brand transition duration-200 ease-out hover:-translate-y-px hover:bg-brand-600 active:scale-[.97]"
            >
                <ArrowRight className="h-5 w-5" aria-hidden="true" />
                Go to my dashboard
            </a>
        </div>
    );
}

// ======================================================================= App
function App() {
    const [server, setServer] = useState(FALLBACK_STATE);
    const [loading, setLoading] = useState(true);
    const [step, setStepRaw] = useState(1);
    const [accentValue, setAccentValue] = useState(null);
    const [candidates, setCandidates] = useState([]);
    const [rootStyle, setRootStyle] = useState(undefined);
    const reduced = useMemo(
        () =>
            typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches,
        [],
    );

    function setStep(n) {
        const clamped = Math.min(TOTAL_STEPS, Math.max(1, n));
        setStepRaw(clamped);
        window.history.replaceState(null, '', `/welcome?step=${clamped}`);
    }

    useEffect(() => {
        const qsStep = parseInt(new URLSearchParams(window.location.search).get('step'), 10);
        (async () => {
            try {
                const data = await getState();
                setServer(data);
                setAccentValue(data.accent_color || null);
                if (data.accent_color) setRootStyle(accentStyle(data.accent_color));
                const initial =
                    qsStep >= 1 && qsStep <= TOTAL_STEPS ? qsStep : data.onboarding?.current_step || 1;
                setStep(initial);
            } catch {
                // Never block onboarding on a state-fetch failure — fall back to a
                // generic greeting and let the owner proceed anyway. Promote the
                // relative fallback URLs to absolute so the staff QR still scans.
                setServer((s) => ({
                    ...s,
                    login_url: `${location.origin}/login`,
                    storefront_url: location.origin,
                }));
                setStep(qsStep >= 1 && qsStep <= TOTAL_STEPS ? qsStep : 1);
            } finally {
                setLoading(false);
            }
        })();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // Step 7 closes the loop server-side once reached. One-shot retry after 2s
    // so a transient blip doesn't leave onboarding stuck as "active".
    useEffect(() => {
        if (step === TOTAL_STEPS && !loading) {
            post('/welcome/finish', {}).catch(() => {
                setTimeout(() => {
                    post('/welcome/finish', {}).catch(() => {});
                }, 2000);
            });
        }
    }, [step, loading]);

    async function getState() {
        const res = await fetch('/welcome/state', { headers: { Accept: 'application/json' } });
        if (!res.ok) throw new Error('failed');
        return res.json();
    }

    const skipCurrent = () => {
        const map = { 2: 'menu', 3: 'logo', 5: 'business', 6: 'staff' };
        const key = map[step];
        if (key) bump(key, 'skip', step + 1);
        setStep(step + 1);
    };

    return (
        <div style={rootStyle} className="flex min-h-[100dvh] flex-col bg-warm text-ink">
            <style>{STYLES}</style>
            <Header
                step={step}
                onSkip={skipCurrent}
                onBack={() => setStep(step - 1)}
                name={server.restaurant_name}
            />
            <main className="mx-auto w-full max-w-xl flex-1 px-4 py-6 pb-16">
                {step === 1 && (
                    <StepWelcome
                        loading={loading}
                        name={server.owner_name}
                        restaurantName={server.restaurant_name}
                        onNext={() => {
                            bump(null, 'done', 2);
                            setStep(2);
                        }}
                        onExplore={() => {
                            window.location.href = '/admin';
                        }}
                    />
                )}
                {step === 2 && <StepMenu onSkip={skipCurrent} />}
                {step === 3 && (
                    <StepLogo
                        onUploaded={({ logoUrl, accent, candidates: cands }) => {
                            setServer((s) => ({
                                ...s,
                                logo_url: logoUrl,
                                progress: { ...s.progress, logo: true },
                            }));
                            setAccentValue(accent || null);
                            setCandidates(cands || []);
                            bump('logo', 'done', 4);
                            setStep(4);
                        }}
                        onSkip={skipCurrent}
                    />
                )}
                {step === 4 && (
                    <StepReveal
                        accent={{ value: accentValue, set: setAccentValue }}
                        candidates={candidates}
                        ownerName={server.owner_name}
                        restaurantName={server.restaurant_name}
                        logoUrl={server.logo_url}
                        reduced={reduced}
                        onApplyAccent={(hex) => setRootStyle(accentStyle(hex))}
                        onContinue={() => {
                            bump(null, 'done', 5);
                            setStep(5);
                        }}
                        onStartNow={() => {
                            bump(null, 'done', 5);
                            window.location.href = '/admin';
                        }}
                        onReupload={() => setStep(3)}
                    />
                )}
                {step === 5 && (
                    <StepBusiness
                        initial={server.business}
                        onSaved={() => {
                            setServer((s) => ({ ...s, progress: { ...s.progress, business: true } }));
                            setStep(6);
                        }}
                        onSkip={skipCurrent}
                    />
                )}
                {step === 6 && (
                    <StepStaff
                        loginUrl={server.login_url}
                        restaurantName={server.restaurant_name}
                        onDone={() => {
                            setServer((s) => ({ ...s, progress: { ...s.progress, staff: true } }));
                            setStep(7);
                        }}
                        onSkip={skipCurrent}
                    />
                )}
                {step === 7 && (
                    <StepDone
                        ownerName={server.owner_name}
                        progress={server.progress}
                        storefrontUrl={server.storefront_url}
                        loginUrl={server.login_url}
                    />
                )}
            </main>
        </div>
    );
}

initPwaInstall();
createRoot(document.getElementById('onboarding')).render(<App />);
