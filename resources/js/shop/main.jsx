import {
    ArrowRight,
    Bike,
    CheckCircle2,
    Clock,
    MapPin,
    Menu as MenuIcon,
    Minus,
    Phone,
    Plus,
    ShoppingBag,
    Star,
    Store,
    Trash2,
    Utensils,
} from 'lucide-react';
import QRCode from 'qrcode';
import React, { createContext, useContext, useEffect, useMemo, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { accentStyle } from '../accent';
import { initPwaInstall } from '../pwa';
import { cn, InstallButton, LogoImg, rupee } from '../ui';

// lucide dropped brand icons — inline the Instagram / Facebook glyphs.
const Instagram = (p) => (
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" {...p}>
        <rect x="2.5" y="2.5" width="19" height="19" rx="5" />
        <circle cx="12" cy="12" r="4" />
        <circle cx="17.3" cy="6.7" r="1.1" fill="currentColor" stroke="none" />
    </svg>
);
const Facebook = (p) => (
    <svg viewBox="0 0 24 24" fill="currentColor" {...p}>
        <path d="M14 9h3V6h-3c-1.66 0-3 1.34-3 3v2H9v3h2v6h3v-6h2.5l.5-3H14V9z" />
    </svg>
);

const csrf = document.querySelector('meta[name=csrf-token]')?.content || '';
const CART_KEY = 'shop.cart.v1';
const ORDERS_KEY = 'shop.orders.v1';
const load = (k, d) => {
    try {
        return JSON.parse(localStorage.getItem(k)) ?? d;
    } catch {
        return d;
    }
};
const save = (k, v) => localStorage.setItem(k, JSON.stringify(v));
const round2 = (n) => Math.round((n + Number.EPSILON) * 100) / 100;

// Remember a placed order locally so the customer can find their tracker again — a
// header "Track order" link — even after closing the tab or browsing away. Last 5.
function rememberOrder(o) {
    const list = load(ORDERS_KEY, []).filter((x) => x.uuid !== o.uuid);
    save(ORDERS_KEY, [{ uuid: o.uuid, id: o.id }, ...list].slice(0, 5));
}
const lastOrderUuid = () => load(ORDERS_KEY, [])[0]?.uuid || null;

// Only ever render http(s) links for owner-supplied social/map fields. The server
// already scheme-guards these on every read (ShopController::safeUrl) — this is
// defense-in-depth in case stale/cached content ever slips through.
const safeHref = (url) => (url && /^https?:\/\//i.test(String(url).trim()) ? url : null);
const safeHttpsSrc = (url) => (url && /^https:\/\//i.test(String(url).trim()) ? url : null);

// A few appetizing shots from the bundled library, used for hero/gallery when the
// menu itself is thin on photos. All live under public/lib.
const LIB_HERO = '/lib/butter-chicken.jpg';
const LIB_GALLERY = [
    '/lib/veg-biryani.jpg',
    '/lib/masala-dosa.jpg',
    '/lib/pakora.jpg',
    '/lib/seekh-kebab.jpg',
    '/lib/idli.jpg',
    '/lib/jeera-rice.jpg',
    '/lib/chicken-tikka-masala.jpg',
    '/lib/aloo-paratha.jpg',
];

class ApiError extends Error {
    constructor(message, status, errors) {
        super(message);
        this.status = status;
        this.errors = errors;
    }
}

async function api(path, method = 'GET', body) {
    let res;
    try {
        res = await fetch(path, {
            method,
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, Accept: 'application/json' },
            body: body ? JSON.stringify(body) : undefined,
        });
    } catch {
        throw new ApiError('Network error — please check your connection and try again.', 0);
    }
    if (!res.ok) {
        const e = await res.json().catch(() => ({}));
        if (res.status === 429) {
            // Our own order caps explain themselves; the bare throttle says "Too Many Attempts."
            const own = e.message && e.message !== 'Too Many Attempts.';
            throw new ApiError(own ? e.message : 'Too many requests — please try again shortly.', 429);
        }
        throw new ApiError(e.message || 'Something went wrong — please try again.', res.status, e.errors);
    }
    return res.json();
}
// Laravel validation error bag lookup, e.g. fieldMsg(errs, 'customer.phone').
const fieldMsg = (errs, key) => errs?.[key]?.[0];

const Ctx = createContext(null);
const useShop = () => useContext(Ctx);

function FieldError({ errors, field }) {
    const message = fieldMsg(errors, field);

    return message ? <p className="mt-1 text-xs font-semibold text-red-600">{message}</p> : null;
}

// ---- foods get a warm placeholder tile when no photo is set ----
function Photo({ src, name, className }) {
    if (src)
        return (
            <img
                src={src}
                alt={name}
                loading="lazy"
                className={cn('h-full w-full object-cover', className)}
            />
        );
    return (
        <div
            className={cn(
                'flex h-full w-full items-center justify-center bg-gradient-to-br from-brand-100 to-brand-200',
                className,
            )}
        >
            <Utensils className="h-8 w-8 text-brand-400" aria-hidden="true" />
        </div>
    );
}

function VegDot({ veg }) {
    return (
        <span
            className={cn(
                'inline-flex h-3.5 w-3.5 items-center justify-center rounded-[3px] border',
                veg ? 'border-emerald-600' : 'border-red-600',
            )}
        >
            <span className={cn('h-1.5 w-1.5 rounded-full', veg ? 'bg-emerald-600' : 'bg-red-600')} />
        </span>
    );
}

function Link({ to, className, children, onClick, ...p }) {
    const { navigate } = useShop();
    return (
        <a
            href={to}
            onClick={(e) => {
                e.preventDefault();
                onClick?.(e);
                navigate(to);
            }}
            className={className}
            {...p}
        >
            {children}
        </a>
    );
}

// ==================================================================== Header
function Header() {
    const { content, count, lastOrderUuid: lastUuid } = useShop();
    const [open, setOpen] = useState(false);
    return (
        <header className="sticky top-0 z-40 border-b border-line bg-surface/90 backdrop-blur-md">
            <div className="mx-auto flex max-w-6xl items-center justify-between gap-3 px-4 py-2.5">
                <Link to="/" className="flex items-center gap-2.5">
                    <LogoImg
                        src={content?.logo}
                        name={content?.name || 'P'}
                        imgClassName="h-10 w-10 rounded-xl object-contain"
                        badgeClassName="h-10 w-10 rounded-xl font-display text-lg ring-1 ring-white/20"
                    />
                    <span className="font-display text-lg font-bold leading-tight tracking-tight">
                        {content?.name || 'Our Kitchen'}
                    </span>
                </Link>
                <nav className="hidden items-center gap-1 sm:flex">
                    <Link
                        to="/menu"
                        className="rounded-lg px-3 py-1.5 text-sm font-semibold text-stone-600 hover:bg-stone-100"
                    >
                        Menu
                    </Link>
                    <Link
                        to="/about"
                        className="rounded-lg px-3 py-1.5 text-sm font-semibold text-stone-600 hover:bg-stone-100"
                    >
                        About
                    </Link>
                    <Link
                        to="/contact"
                        className="rounded-lg px-3 py-1.5 text-sm font-semibold text-stone-600 hover:bg-stone-100"
                    >
                        Contact
                    </Link>
                    {lastUuid && (
                        <Link
                            to={`/order/${lastUuid}`}
                            className="rounded-lg px-3 py-1.5 text-sm font-semibold text-brand-600 hover:bg-brand-50"
                        >
                            Track order
                        </Link>
                    )}
                    {/* Staff/owner entry point — real navigation to the server-rendered login page, outside the React island. */}
                    <a
                        href="/login"
                        className="ml-1 rounded-lg border border-line px-3 py-1.5 text-sm font-semibold text-stone-500 hover:bg-stone-100 hover:text-stone-700"
                    >
                        Login
                    </a>
                </nav>
                <div className="flex items-center gap-1.5">
                    <InstallButton />
                    <Link
                        to="/cart"
                        className="relative flex h-10 items-center gap-1.5 rounded-xl bg-brand-500 px-3.5 font-bold text-white shadow-brand active:scale-95"
                    >
                        <ShoppingBag className="h-5 w-5" aria-hidden="true" />
                        <span className="hidden sm:inline">Cart</span>
                        {count > 0 && (
                            <span className="tnum flex h-5 min-w-5 items-center justify-center rounded-full bg-white px-1 text-xs font-black text-brand-600">
                                {count}
                            </span>
                        )}
                    </Link>
                    <button
                        type="button"
                        onClick={() => setOpen((o) => !o)}
                        aria-label="Menu"
                        className="flex h-10 w-10 items-center justify-center rounded-xl bg-stone-100 text-stone-600 sm:hidden active:scale-90"
                    >
                        <MenuIcon className="h-5 w-5" />
                    </button>
                </div>
            </div>
            {open && (
                <div className="border-t border-line bg-surface px-4 py-2 sm:hidden">
                    {['/menu', '/about', '/contact'].map((to, i) => (
                        <Link
                            key={to}
                            to={to}
                            onClick={() => setOpen(false)}
                            className="block rounded-lg px-3 py-2.5 font-semibold text-stone-700 hover:bg-stone-100"
                        >
                            {['Menu', 'About', 'Contact'][i]}
                        </Link>
                    ))}
                    {lastUuid && (
                        <Link
                            to={`/order/${lastUuid}`}
                            onClick={() => setOpen(false)}
                            className="block rounded-lg px-3 py-2.5 font-semibold text-brand-600 hover:bg-brand-50"
                        >
                            Track order
                        </Link>
                    )}
                    <a
                        href="/login"
                        className="mt-1 block rounded-lg border border-line px-3 py-2.5 font-semibold text-stone-500 hover:bg-stone-100"
                    >
                        Login
                    </a>
                </div>
            )}
        </header>
    );
}

function Footer() {
    const { content } = useShop();
    return (
        <footer className="mt-20 border-t border-line bg-surface">
            <div className="mx-auto grid max-w-6xl gap-8 px-4 py-12 sm:grid-cols-3">
                <div>
                    <div className="flex items-center gap-2.5">
                        <LogoImg
                            src={content?.logo}
                            name={content?.name || 'P'}
                            imgClassName="h-10 w-10 rounded-xl object-contain"
                            badgeClassName="h-10 w-10 rounded-xl font-display text-lg"
                        />
                        <div className="font-display text-xl font-bold">{content?.name}</div>
                    </div>
                    {content?.tagline && (
                        <p className="mt-3 max-w-xs text-sm text-stone-500">{content.tagline}</p>
                    )}
                    <div className="mt-4 flex gap-2">
                        {safeHref(content?.instagram) && (
                            <a
                                href={safeHref(content.instagram)}
                                target="_blank"
                                rel="noreferrer"
                                aria-label="Instagram"
                                className="flex h-9 w-9 items-center justify-center rounded-lg bg-stone-100 text-stone-600 hover:bg-brand-50 hover:text-brand-600"
                            >
                                <Instagram className="h-5 w-5" />
                            </a>
                        )}
                        {safeHref(content?.facebook) && (
                            <a
                                href={safeHref(content.facebook)}
                                target="_blank"
                                rel="noreferrer"
                                aria-label="Facebook"
                                className="flex h-9 w-9 items-center justify-center rounded-lg bg-stone-100 text-stone-600 hover:bg-brand-50 hover:text-brand-600"
                            >
                                <Facebook className="h-5 w-5" />
                            </a>
                        )}
                    </div>
                </div>
                <div>
                    <div className="font-display font-bold">Visit / Order</div>
                    <ul className="mt-3 space-y-2 text-sm text-stone-500">
                        {content?.address && (
                            <li className="flex gap-2">
                                <MapPin className="mt-0.5 h-4 w-4 shrink-0 text-brand-500" />
                                {content.address}
                            </li>
                        )}
                        {content?.hours && (
                            <li className="flex gap-2">
                                <Clock className="mt-0.5 h-4 w-4 shrink-0 text-brand-500" />
                                <span className="whitespace-pre-line">{content.hours}</span>
                            </li>
                        )}
                        {content?.phone && (
                            <li className="flex gap-2">
                                <Phone className="mt-0.5 h-4 w-4 shrink-0 text-brand-500" />
                                <a href={`tel:${content.phone}`} className="hover:text-brand-600">
                                    {content.phone}
                                </a>
                            </li>
                        )}
                    </ul>
                </div>
                <div>
                    <div className="font-display font-bold">Links</div>
                    <ul className="mt-3 space-y-2 text-sm text-stone-500">
                        <li>
                            <Link to="/menu" className="hover:text-brand-600">
                                Menu
                            </Link>
                        </li>
                        <li>
                            <Link to="/about" className="hover:text-brand-600">
                                About us
                            </Link>
                        </li>
                        <li>
                            <Link to="/contact" className="hover:text-brand-600">
                                Contact
                            </Link>
                        </li>
                        <li>
                            <a href="/login" className="text-stone-400 hover:text-brand-600">
                                Staff / Admin login
                            </a>
                        </li>
                    </ul>
                </div>
            </div>
            <div className="border-t border-line py-4 text-center text-xs text-stone-400">
                © {new Date().getFullYear()} {content?.name}. All rights reserved.
            </div>
        </footer>
    );
}

// ==================================================================== Item card + qty control
// Hit-slop: expands the tappable area to ~44px without growing the visible button
// (an invisible absolutely-positioned pseudo-element, so it never affects layout).
const TAP44 = "relative before:absolute before:-inset-2.5 before:content-['']";

function QtyControl({ item, variation }) {
    const { cartQty, add, setQty } = useShop();
    const q = cartQty(item.id, variation?.id);
    if (q === 0) {
        return (
            <button
                type="button"
                onClick={() => add(item, variation)}
                className={cn(
                    'flex items-center gap-1 rounded-lg bg-brand-500 px-3 py-1.5 text-sm font-bold text-white shadow-brand active:scale-95',
                    TAP44,
                )}
            >
                <Plus className="h-4 w-4" />
                Add
            </button>
        );
    }
    return (
        <div className="flex items-center gap-1 rounded-lg bg-brand-500 p-0.5 text-white shadow-brand">
            <button
                type="button"
                onClick={() => setQty(item.id, variation?.id, q - 1)}
                aria-label="Decrease"
                className={cn(
                    'flex h-7 w-7 items-center justify-center rounded-md hover:bg-white/15 active:scale-90',
                    TAP44,
                )}
            >
                <Minus className="h-4 w-4" />
            </button>
            <span className="tnum w-5 text-center text-sm font-black">{q}</span>
            <button
                type="button"
                onClick={() => setQty(item.id, variation?.id, q + 1)}
                aria-label="Increase"
                className={cn(
                    'flex h-7 w-7 items-center justify-center rounded-md hover:bg-white/15 active:scale-90',
                    TAP44,
                )}
            >
                <Plus className="h-4 w-4" />
            </button>
        </div>
    );
}

function ItemCard({ item }) {
    const variations = item.variations?.length ? item.variations : [null];
    return (
        <div className="lift group flex flex-col overflow-hidden rounded-2xl border border-line bg-surface shadow-card">
            <div className="aspect-[4/3] w-full overflow-hidden">
                <Photo
                    src={item.image}
                    name={item.name}
                    className="transition duration-500 group-hover:scale-105"
                />
            </div>
            <div className="flex flex-1 flex-col p-3.5">
                <div className="flex items-start gap-2">
                    <span className="mt-1">
                        <VegDot veg={item.is_veg} />
                    </span>
                    <h3 className="font-display text-[15px] font-bold leading-tight text-ink">{item.name}</h3>
                </div>
                {item.description && (
                    <p className="mt-1 line-clamp-2 text-xs text-stone-500">{item.description}</p>
                )}
                <div className="mt-auto space-y-1.5 pt-3">
                    {variations.map((v) => (
                        <div key={v ? v.id : 'base'} className="flex items-center justify-between gap-2">
                            <span className="tnum text-sm font-bold text-ink">
                                {v ? <span className="text-stone-500">{v.name} · </span> : null}
                                {rupee(v ? v.price : item.price)}
                            </span>
                            <QtyControl item={item} variation={v} />
                        </div>
                    ))}
                </div>
            </div>
        </div>
    );
}

// A short label above a section title — the small editorial eyebrow.
function Eyebrow({ children }) {
    return <span className="text-xs font-bold uppercase tracking-[0.22em] text-brand-600">{children}</span>;
}

// "We're not taking online orders right now" — shown on Home/Menu whenever the owner
// has turned ordering off, with a tel: fallback so the customer isn't stuck.
function ClosedBanner() {
    const { content } = useShop();
    if (!content || content.online_ordering) return null;
    return (
        <div className="mx-auto mb-6 flex max-w-6xl items-start gap-2.5 rounded-xl bg-amber-50 px-4 py-3 text-sm font-semibold text-amber-800">
            <Clock className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
            <span>
                We're not taking online orders right now.
                {content?.phone && (
                    <>
                        {' '}
                        Call{' '}
                        <a href={`tel:${content.phone}`} className="underline">
                            {content.phone}
                        </a>{' '}
                        to order.
                    </>
                )}
            </span>
        </div>
    );
}

function MenuSkeleton() {
    return (
        <div className="mt-8 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4" aria-hidden="true">
            {Array.from({ length: 8 }).map((_, i) => (
                <div
                    key={i}
                    className="animate-pulse overflow-hidden rounded-2xl border border-line bg-surface"
                >
                    <div className="aspect-[4/3] w-full bg-stone-200" />
                    <div className="space-y-2 p-3.5">
                        <div className="h-4 w-3/4 rounded bg-stone-200" />
                        <div className="h-3 w-1/2 rounded bg-stone-200" />
                        <div className="h-7 w-2/3 rounded bg-stone-200" />
                    </div>
                </div>
            ))}
        </div>
    );
}

// ==================================================================== Home
function Hero() {
    const { content, menu, navigate } = useShop();
    const heroImg = useMemo(
        () => menu.flatMap((c) => c.items).find((i) => i.image)?.image || LIB_HERO,
        [menu],
    );
    return (
        <section className="relative isolate flex min-h-[78vh] items-end overflow-hidden">
            <img
                src={heroImg}
                alt=""
                aria-hidden="true"
                className="absolute inset-0 h-full w-full object-cover"
            />
            <div
                aria-hidden="true"
                className="absolute inset-0 bg-gradient-to-t from-ink/90 via-ink/50 to-ink/20"
            />
            <div
                aria-hidden="true"
                className="absolute inset-0 bg-gradient-to-r from-ink/55 to-transparent"
            />
            <div className="animate-fade relative mx-auto w-full max-w-6xl px-4 pb-16 pt-28 sm:pb-24">
                <div className="max-w-2xl">
                    {content?.address && (
                        <span className="mb-4 inline-flex items-center gap-1.5 rounded-full bg-white/15 px-3 py-1 text-xs font-semibold text-white backdrop-blur">
                            <MapPin className="h-3.5 w-3.5" />
                            {(
                                content.address.split(',')[content.address.split(',').length - 2] ||
                                content.address
                            ).trim()}
                        </span>
                    )}
                    <h1 className="font-display text-5xl font-black leading-[1.02] text-white drop-shadow-sm sm:text-7xl">
                        {content?.name || 'Our Kitchen'}
                    </h1>
                    {content?.tagline && (
                        <p className="mt-4 max-w-lg text-lg leading-relaxed text-white/85 sm:text-xl">
                            {content.tagline}
                        </p>
                    )}
                    <div className="mt-8 flex flex-wrap items-center gap-3">
                        <button
                            type="button"
                            onClick={() => navigate('/menu')}
                            className="flex items-center gap-2 rounded-xl bg-brand-500 px-6 py-3.5 text-base font-bold text-white shadow-brand transition hover:-translate-y-0.5 active:scale-95"
                        >
                            Order now
                            <ArrowRight className="h-5 w-5" />
                        </button>
                        <button
                            type="button"
                            onClick={() => navigate('/menu')}
                            className="rounded-xl border border-white/30 bg-white/10 px-6 py-3.5 text-base font-bold text-white backdrop-blur transition hover:bg-white/20 active:scale-95"
                        >
                            View menu
                        </button>
                    </div>
                </div>
            </div>
        </section>
    );
}

function Featured() {
    const { menu } = useShop();
    const items = useMemo(() => {
        const all = menu.flatMap((c) => c.items);
        const withImg = all.filter((i) => i.image);
        return (withImg.length ? withImg : all).slice(0, 6);
    }, [menu]);
    if (!items.length) return null;
    return (
        <section className="mx-auto max-w-6xl px-4 py-16 sm:py-20">
            <div className="mb-8 flex items-end justify-between gap-4">
                <div>
                    <Eyebrow>Straight from the tandoor</Eyebrow>
                    <h2 className="mt-2 font-display text-3xl font-bold sm:text-4xl">Fan favourites</h2>
                </div>
                <Link
                    to="/menu"
                    className="flex shrink-0 items-center gap-1 text-sm font-bold text-brand-600"
                >
                    Full menu
                    <ArrowRight className="h-4 w-4" />
                </Link>
            </div>
            <div className="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-3">
                {items.map((i) => (
                    <ItemCard key={i.id} item={i} />
                ))}
            </div>
        </section>
    );
}

function Story() {
    const { content, menu, navigate } = useShop();
    const img = useMemo(() => {
        const imgs = menu
            .flatMap((c) => c.items)
            .map((i) => i.image)
            .filter(Boolean);
        return imgs[1] || imgs[0] || '/lib/veg-biryani.jpg';
    }, [menu]);
    if (!content?.about_story) return null;
    const story = content.about_story;
    const excerpt = story.length > 340 ? `${story.slice(0, 340).replace(/\s+\S*$/, '')}…` : story;
    return (
        <section className="bg-warm">
            <div className="mx-auto max-w-6xl px-4 py-16 sm:py-20">
                <div className="grid items-center gap-10 md:grid-cols-2">
                    <div className="relative overflow-hidden rounded-3xl shadow-panel">
                        <img
                            src={img}
                            alt=""
                            aria-hidden="true"
                            className="aspect-[4/5] w-full object-cover"
                        />
                    </div>
                    <div>
                        <Eyebrow>Our story</Eyebrow>
                        <h2 className="mt-2 font-display text-3xl font-bold sm:text-4xl">More than a meal</h2>
                        <p className="mt-4 whitespace-pre-line text-lg leading-relaxed text-stone-600">
                            {excerpt}
                        </p>
                        {content?.founder_message && (
                            <blockquote className="mt-6 border-l-2 border-brand-400 pl-4 font-display text-xl italic text-ink">
                                “{content.founder_message}”
                            </blockquote>
                        )}
                        <button
                            type="button"
                            onClick={() => navigate('/about')}
                            className="mt-7 inline-flex items-center gap-1.5 text-sm font-bold text-brand-600"
                        >
                            Read our full story
                            <ArrowRight className="h-4 w-4" />
                        </button>
                    </div>
                </div>
            </div>
        </section>
    );
}

function Gallery() {
    const { menu } = useShop();
    const shots = useMemo(() => {
        const items = [
            ...new Set(
                menu
                    .flatMap((c) => c.items)
                    .map((i) => i.image)
                    .filter(Boolean),
            ),
        ];
        // Only fall back to the generic stock library when this restaurant has none of
        // its own photos — padding a menu that already has real photos with unrelated
        // stock food (biryani/dosa/idly) makes a different-cuisine restaurant look wrong.
        return items.length ? items.slice(0, 8) : LIB_GALLERY;
    }, [menu]);
    if (shots.length < 4) return null;
    return (
        <section className="py-16 sm:py-20">
            <div className="mx-auto mb-8 max-w-6xl px-4 text-center">
                <Eyebrow>The gallery</Eyebrow>
                <h2 className="mt-2 font-display text-3xl font-bold sm:text-4xl">Feast your eyes</h2>
            </div>
            <div className="no-scrollbar mx-auto flex max-w-6xl gap-3 overflow-x-auto px-4 pb-2 sm:grid sm:grid-cols-4 sm:overflow-visible">
                {shots.map((s, i) => (
                    <div
                        key={i}
                        className={cn(
                            'lift relative aspect-square w-52 shrink-0 overflow-hidden rounded-2xl shadow-card sm:w-auto',
                            i % 5 === 0 && 'sm:col-span-2 sm:row-span-2 sm:aspect-auto',
                        )}
                    >
                        <img
                            src={s}
                            alt=""
                            aria-hidden="true"
                            loading="lazy"
                            className="h-full w-full object-cover"
                        />
                    </div>
                ))}
            </div>
        </section>
    );
}

function Visit() {
    const { content } = useShop();
    if (!content?.hours && !content?.address && !content?.phone && !content?.map_embed) return null;
    return (
        <section className="bg-surface">
            <div className="mx-auto max-w-6xl px-4 py-16 sm:py-20">
                <div className="grid gap-8 md:grid-cols-2 md:items-stretch">
                    <div>
                        <Eyebrow>Visit us</Eyebrow>
                        <h2 className="mt-2 font-display text-3xl font-bold sm:text-4xl">Come say hello</h2>
                        <ul className="mt-6 space-y-4">
                            {content?.address && (
                                <li className="flex gap-3">
                                    <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-600">
                                        <MapPin className="h-5 w-5" />
                                    </span>
                                    <div>
                                        <div className="text-xs font-bold uppercase tracking-wide text-stone-400">
                                            Find us
                                        </div>
                                        <div className="font-semibold text-stone-700">{content.address}</div>
                                    </div>
                                </li>
                            )}
                            {content?.hours && (
                                <li className="flex gap-3">
                                    <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-600">
                                        <Clock className="h-5 w-5" />
                                    </span>
                                    <div>
                                        <div className="text-xs font-bold uppercase tracking-wide text-stone-400">
                                            Hours
                                        </div>
                                        <div className="whitespace-pre-line font-semibold text-stone-700">
                                            {content.hours}
                                        </div>
                                    </div>
                                </li>
                            )}
                            {content?.phone && (
                                <li className="flex gap-3">
                                    <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-600">
                                        <Phone className="h-5 w-5" />
                                    </span>
                                    <div>
                                        <div className="text-xs font-bold uppercase tracking-wide text-stone-400">
                                            Call to order
                                        </div>
                                        <a
                                            href={`tel:${content.phone}`}
                                            className="font-semibold text-stone-700 hover:text-brand-600"
                                        >
                                            {content.phone}
                                        </a>
                                    </div>
                                </li>
                            )}
                        </ul>
                        <div className="mt-6 flex gap-2">
                            {safeHref(content?.instagram) && (
                                <a
                                    href={safeHref(content.instagram)}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="flex items-center gap-2 rounded-xl bg-stone-100 px-4 py-2.5 font-bold text-stone-700 hover:bg-brand-50 hover:text-brand-600"
                                >
                                    <Instagram className="h-5 w-5" />
                                    Instagram
                                </a>
                            )}
                            {safeHref(content?.facebook) && (
                                <a
                                    href={safeHref(content.facebook)}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="flex items-center gap-2 rounded-xl bg-stone-100 px-4 py-2.5 font-bold text-stone-700 hover:bg-brand-50 hover:text-brand-600"
                                >
                                    <Facebook className="h-5 w-5" />
                                    Facebook
                                </a>
                            )}
                        </div>
                    </div>
                    <div className="overflow-hidden rounded-3xl border border-line shadow-card">
                        {safeHttpsSrc(content?.map_embed) ? (
                            <iframe
                                title="Find us on the map"
                                src={safeHttpsSrc(content.map_embed)}
                                className="h-full min-h-64 w-full"
                                loading="lazy"
                            ></iframe>
                        ) : (
                            <div className="flex h-full min-h-64 flex-col items-center justify-center gap-3 bg-warm p-8 text-center">
                                <MapPin className="h-10 w-10 text-brand-500" />
                                <div className="max-w-xs whitespace-pre-line font-semibold text-stone-600">
                                    {content?.address || 'Drop by — we would love to feed you.'}
                                </div>
                            </div>
                        )}
                    </div>
                </div>
            </div>
        </section>
    );
}

function Testimonials() {
    const { content } = useShop();
    if (!content?.testimonials?.length) return null;
    return (
        <section className="mx-auto max-w-6xl px-4 py-16 sm:py-20">
            <div className="mb-8 text-center">
                <Eyebrow>Kind words</Eyebrow>
                <h2 className="mt-2 font-display text-3xl font-bold sm:text-4xl">Loved by locals</h2>
            </div>
            <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                {content.testimonials.map((t, i) => (
                    <figure
                        key={i}
                        className="flex flex-col rounded-2xl border border-line bg-surface p-6 shadow-card"
                    >
                        <div className="flex gap-0.5 text-brand-500">
                            {Array.from({ length: 5 }).map((_, s) => (
                                <Star
                                    key={s}
                                    className={cn(
                                        'h-4 w-4',
                                        s < t.rating ? 'fill-current' : 'text-stone-200',
                                    )}
                                />
                            ))}
                        </div>
                        <blockquote className="mt-4 flex-1 text-[15px] leading-relaxed text-stone-600">
                            “{t.body}”
                        </blockquote>
                        <figcaption className="mt-4 font-display font-bold text-ink">{t.name}</figcaption>
                    </figure>
                ))}
            </div>
        </section>
    );
}

function CtaBanner() {
    const { navigate } = useShop();
    return (
        <section className="mx-auto max-w-6xl px-4 pb-20">
            <div className="brand-mark relative overflow-hidden rounded-3xl px-6 py-14 text-center text-white shadow-brand">
                <h2 className="font-display text-3xl font-extrabold sm:text-4xl">Hungry yet?</h2>
                <p className="mt-2 text-white/90">Order in under a minute — pickup or delivery.</p>
                <button
                    type="button"
                    onClick={() => navigate('/menu')}
                    className="mt-6 rounded-xl bg-white px-7 py-3.5 font-bold text-brand-600 shadow-md active:scale-95"
                >
                    Browse the menu
                </button>
            </div>
        </section>
    );
}

function Home() {
    return (
        <div>
            <Hero />
            <div className="pt-8">
                <ClosedBanner />
            </div>
            <Featured />
            <Story />
            <Gallery />
            <Visit />
            <Testimonials />
            <CtaBanner />
        </div>
    );
}

function MenuPage() {
    const { menu, menuLoading, menuError, reloadMenu, content, count, subtotal, navigate } = useShop();
    const [cat, setCat] = useState('all');
    const cats = ['all', ...menu.map((c) => c.name)];
    const shown = cat === 'all' ? menu : menu.filter((c) => c.name === cat);
    return (
        <div className="mx-auto max-w-6xl px-4 py-8 pb-28">
            <h1 className="font-display text-3xl font-bold sm:text-4xl">Menu</h1>
            <div className="mt-4">
                <ClosedBanner />
            </div>

            {menuLoading ? (
                <MenuSkeleton />
            ) : menuError ? (
                <div className="mt-8 flex flex-col items-center gap-3 rounded-2xl border border-line bg-surface py-16 text-center">
                    <p className="font-semibold text-stone-500">We couldn't load the menu.</p>
                    <button
                        type="button"
                        onClick={reloadMenu}
                        className="rounded-xl bg-brand-500 px-5 py-2.5 font-bold text-white shadow-brand active:scale-95"
                    >
                        Try again
                    </button>
                </div>
            ) : menu.length === 0 ? (
                <div className="mt-8 flex flex-col items-center gap-2 rounded-2xl border border-line bg-surface py-16 text-center">
                    <Utensils className="h-10 w-10 text-stone-300" aria-hidden="true" />
                    <p className="font-semibold text-stone-500">
                        Our menu is being updated — check back soon.
                    </p>
                    {content?.phone && (
                        <a
                            href={`tel:${content.phone}`}
                            className="text-sm font-bold text-brand-600 underline"
                        >
                            Call to order: {content.phone}
                        </a>
                    )}
                </div>
            ) : (
                <>
                    <div className="no-scrollbar sticky top-[57px] z-30 -mx-4 mt-4 flex gap-2 overflow-x-auto bg-cream/95 px-4 py-3 backdrop-blur">
                        {cats.map((c) => (
                            <button
                                type="button"
                                key={c}
                                onClick={() => setCat(c)}
                                className={cn(
                                    'shrink-0 rounded-full px-4 py-1.5 text-sm font-bold capitalize transition',
                                    cat === c
                                        ? 'bg-brand-500 text-white shadow-brand'
                                        : 'bg-surface text-stone-600 ring-1 ring-line hover:bg-stone-50',
                                )}
                            >
                                {c === 'all' ? 'All' : c}
                            </button>
                        ))}
                    </div>
                    {shown.map((c) => (
                        <section key={c.id} className="mt-8">
                            <h2 className="mb-3 font-display text-xl font-bold">{c.name}</h2>
                            <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
                                {c.items.map((i) => (
                                    <ItemCard key={i.id} item={i} />
                                ))}
                            </div>
                        </section>
                    ))}
                </>
            )}
            {count > 0 && (
                <button
                    type="button"
                    onClick={() => navigate('/cart')}
                    className="animate-pop fixed inset-x-4 bottom-4 z-40 mx-auto flex max-w-md items-center justify-between rounded-2xl bg-ink px-5 py-3.5 text-white shadow-float"
                >
                    <span className="flex items-center gap-2 font-bold">
                        <span className="tnum flex h-6 min-w-6 items-center justify-center rounded-full bg-brand-500 px-1.5 text-xs">
                            {count}
                        </span>
                        View cart
                    </span>
                    <span className="tnum font-extrabold">{rupee(subtotal)}</span>
                </button>
            )}
        </div>
    );
}

function CartPage() {
    const { cart, setQty, remove, subtotal, count, navigate } = useShop();
    if (!count) {
        return (
            <div className="mx-auto flex max-w-md flex-col items-center px-4 py-24 text-center">
                <ShoppingBag className="h-14 w-14 text-stone-300" />
                <h1 className="mt-4 font-display text-2xl font-bold">Your cart is empty</h1>
                <p className="mt-1 text-stone-500">Add some tasty things to get started.</p>
                <button
                    type="button"
                    onClick={() => navigate('/menu')}
                    className="mt-6 rounded-xl bg-brand-500 px-6 py-3 font-bold text-white shadow-brand active:scale-95"
                >
                    Browse menu
                </button>
            </div>
        );
    }
    return (
        <div className="mx-auto max-w-2xl px-4 py-8">
            <Eyebrow>Step 1 of 2</Eyebrow>
            <h1 className="mt-1 font-display text-3xl font-bold">Your cart</h1>
            <div className="mt-5 space-y-2">
                {cart.map((l) => (
                    <div
                        key={l.key}
                        className="flex items-center gap-3 rounded-2xl border border-line bg-surface p-2.5 shadow-soft"
                    >
                        <div className="h-16 w-16 shrink-0 overflow-hidden rounded-xl">
                            <Photo src={l.image} name={l.name} />
                        </div>
                        <div className="min-w-0 flex-1">
                            <div className="truncate font-bold text-ink">{l.name}</div>
                            <div className="tnum text-sm text-stone-500">{rupee(l.price)}</div>
                        </div>
                        <div className="flex items-center gap-1 rounded-lg bg-stone-100 p-0.5">
                            <button
                                type="button"
                                onClick={() => setQty(l.id, l.vid, l.qty - 1)}
                                aria-label="Decrease"
                                className={cn(
                                    'flex h-7 w-7 items-center justify-center rounded-md text-stone-600 hover:bg-white active:scale-90',
                                    TAP44,
                                )}
                            >
                                <Minus className="h-4 w-4" />
                            </button>
                            <span className="tnum w-5 text-center text-sm font-black">{l.qty}</span>
                            <button
                                type="button"
                                onClick={() => setQty(l.id, l.vid, l.qty + 1)}
                                aria-label="Increase"
                                className={cn(
                                    'flex h-7 w-7 items-center justify-center rounded-md text-stone-600 hover:bg-white active:scale-90',
                                    TAP44,
                                )}
                            >
                                <Plus className="h-4 w-4" />
                            </button>
                        </div>
                        <span className="tnum w-16 text-right font-bold">{rupee(l.price * l.qty)}</span>
                        <button
                            type="button"
                            onClick={() => remove(l.id, l.vid)}
                            aria-label="Remove"
                            className={cn(
                                'flex h-8 w-8 items-center justify-center rounded-lg text-stone-300 hover:bg-red-50 hover:text-red-500',
                                TAP44,
                            )}
                        >
                            <Trash2 className="h-4 w-4" />
                        </button>
                    </div>
                ))}
            </div>
            <div className="mt-5 rounded-2xl border border-line bg-surface p-4 shadow-card">
                <div className="flex items-center justify-between text-stone-500">
                    <span>Subtotal</span>
                    <span className="tnum">{rupee(subtotal)}</span>
                </div>
                <div className="mt-1 text-xs text-stone-400">GST is added at checkout.</div>
                <button
                    type="button"
                    onClick={() => navigate('/checkout')}
                    className="mt-4 flex w-full items-center justify-center gap-2 rounded-xl bg-brand-500 py-3.5 font-bold text-white shadow-brand active:scale-95"
                >
                    Checkout
                    <ArrowRight className="h-5 w-5" />
                </button>
            </div>
        </div>
    );
}

// datetime-local value for "now + 5 minutes" / "now + 7 days", in the visitor's local
// time — mirrors the server's after_or_equal:now / before:+7 days window.
const toLocalInput = (d) => {
    const tz = d.getTimezoneOffset();
    return new Date(d.getTime() - tz * 60000).toISOString().slice(0, 16);
};

function CheckoutPage() {
    const { cart, subtotal, tax, count, content, navigate, clear, rememberOrder: remember } = useShop();
    // One id per checkout attempt — retries reuse it so the server dedupes.
    const orderUuid = useMemo(
        () => (crypto.randomUUID ? crypto.randomUUID() : String(Date.now()) + Math.random()),
        [],
    );
    const pickupBounds = useMemo(
        () => ({
            min: toLocalInput(new Date(Date.now() + 5 * 60000)),
            max: toLocalInput(new Date(Date.now() + 7 * 86400000)),
        }),
        [],
    );
    const [f, setF] = useState({
        name: '',
        phone: '',
        service: 'pickup',
        address: '',
        pickup_at: '',
        notes: '',
        payment: 'upi',
    });
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState('');
    const [fieldErrs, setFieldErrs] = useState(null);
    const set = (k, v) => setF((s) => ({ ...s, [k]: v }));
    const canDeliver = content?.delivery_enabled;
    const closed = content && !content.online_ordering;
    const hasUpi = !!content?.upi_id;

    useEffect(() => {
        if (!count) navigate('/menu');
    }, [count]);
    // If the shop has no UPI configured, don't leave "Pay by UPI" selected — it would
    // dead-end on the confirmation page with no QR.
    // Guard on `content` (not just hasUpi) — content is null until the fetch resolves,
    // and hasUpi is falsy during that window too; don't flip to COD before we actually
    // know the shop has no UPI configured.
    useEffect(() => {
        if (content && !hasUpi && f.payment === 'upi') set('payment', 'cod');
    }, [content, hasUpi]);

    async function place() {
        setErr('');
        setFieldErrs(null);
        if (f.name.trim().length < 2) return setErr('Please enter your name.');
        if (!/^[6-9]\d{9}$/.test(f.phone.trim()))
            return setErr('Please enter a valid 10-digit mobile number.');
        if (f.service === 'delivery' && f.address.trim().length < 6)
            return setErr('Please enter a delivery address.');
        setBusy(true);
        try {
            const o = await api('/shop/api/orders', 'POST', {
                uuid: orderUuid,
                items: cart.map((l) => ({ menu_item_id: l.id, item_variation_id: l.vid, qty: l.qty })),
                customer: { name: f.name.trim(), phone: f.phone.trim() },
                service: f.service,
                address: f.service === 'delivery' ? f.address.trim() : null,
                pickup_at: f.service === 'pickup' && f.pickup_at ? f.pickup_at : null,
                notes: f.notes.trim() || null,
                payment: hasUpi ? f.payment : 'cod',
            });
            remember(o);
            clear();
            navigate(`/order/${o.uuid}`);
        } catch (e) {
            setBusy(false);
            setErr(e.message || 'Could not place the order. Please try again.');
            if (e.status === 422 && e.errors) setFieldErrs(e.errors);
        }
    }

    const input = (hasErr) =>
        cn(
            'w-full rounded-xl border bg-surface px-3 py-2.5 text-sm outline-none focus:border-brand-400 focus:ring-2 focus:ring-brand-200',
            hasErr ? 'border-red-300' : 'border-line',
        );

    return (
        <div className="mx-auto max-w-2xl px-4 py-8">
            <Eyebrow>Step 2 of 2</Eyebrow>
            <h1 className="mt-1 font-display text-3xl font-bold">Checkout</h1>
            {closed && (
                <div className="mt-4 rounded-xl bg-amber-50 p-3 text-sm font-semibold text-amber-700">
                    Online ordering is currently closed. Please call us.
                </div>
            )}

            <div className="mt-5 space-y-4">
                <div className="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label className="mb-1 block text-sm font-semibold">Name</label>
                        <input
                            value={f.name}
                            onChange={(e) => set('name', e.target.value)}
                            className={input(fieldMsg(fieldErrs, 'customer.name'))}
                            placeholder="Your name"
                        />
                        <FieldError errors={fieldErrs} field="customer.name" />
                    </div>
                    <div>
                        <label className="mb-1 block text-sm font-semibold">Phone</label>
                        <input
                            value={f.phone}
                            onChange={(e) => set('phone', e.target.value.replace(/\D/g, '').slice(0, 10))}
                            inputMode="tel"
                            maxLength={10}
                            className={input(fieldMsg(fieldErrs, 'customer.phone'))}
                            placeholder="10-digit mobile"
                        />
                        <FieldError errors={fieldErrs} field="customer.phone" />
                    </div>
                </div>

                <div>
                    <label className="mb-1.5 block text-sm font-semibold">How would you like it?</label>
                    <div className="grid grid-cols-2 gap-2">
                        <button
                            type="button"
                            onClick={() => set('service', 'pickup')}
                            className={cn(
                                'flex items-center justify-center gap-2 rounded-xl border py-3 font-bold transition',
                                f.service === 'pickup'
                                    ? 'border-brand-400 bg-brand-50 text-brand-700 ring-1 ring-brand-300'
                                    : 'border-line bg-surface text-stone-600',
                            )}
                        >
                            <Store className="h-5 w-5" />
                            Pickup
                        </button>
                        <button
                            type="button"
                            onClick={() => canDeliver && set('service', 'delivery')}
                            disabled={!canDeliver}
                            className={cn(
                                'flex items-center justify-center gap-2 rounded-xl border py-3 font-bold transition disabled:opacity-40',
                                f.service === 'delivery'
                                    ? 'border-brand-400 bg-brand-50 text-brand-700 ring-1 ring-brand-300'
                                    : 'border-line bg-surface text-stone-600',
                            )}
                        >
                            <Bike className="h-5 w-5" />
                            Delivery
                        </button>
                    </div>
                    {!canDeliver && (
                        <p className="mt-1 text-xs text-stone-400">
                            Delivery is currently unavailable — pickup only.
                        </p>
                    )}
                </div>

                {f.service === 'delivery' ? (
                    <div>
                        <label className="mb-1 block text-sm font-semibold">Delivery address</label>
                        <textarea
                            value={f.address}
                            onChange={(e) => set('address', e.target.value)}
                            rows={2}
                            className={input(fieldMsg(fieldErrs, 'address'))}
                            placeholder="Flat, street, landmark, area"
                        />
                        <FieldError errors={fieldErrs} field="address" />
                    </div>
                ) : (
                    <div>
                        <label className="mb-1 block text-sm font-semibold">
                            Pickup time <span className="font-normal text-stone-400">(optional)</span>
                        </label>
                        <input
                            type="datetime-local"
                            value={f.pickup_at}
                            onChange={(e) => set('pickup_at', e.target.value)}
                            min={pickupBounds.min}
                            max={pickupBounds.max}
                            className={input(fieldMsg(fieldErrs, 'pickup_at'))}
                        />
                        <FieldError errors={fieldErrs} field="pickup_at" />
                    </div>
                )}

                <div>
                    <label className="mb-1 block text-sm font-semibold">
                        Notes <span className="font-normal text-stone-400">(optional)</span>
                    </label>
                    <input
                        value={f.notes}
                        onChange={(e) => set('notes', e.target.value)}
                        className={input()}
                        placeholder="Less spicy, extra chutney…"
                    />
                </div>

                <div>
                    <label className="mb-1.5 block text-sm font-semibold">Payment</label>
                    {hasUpi ? (
                        <div className="grid grid-cols-2 gap-2">
                            <button
                                type="button"
                                onClick={() => set('payment', 'upi')}
                                className={cn(
                                    'rounded-xl border py-3 font-bold transition',
                                    f.payment === 'upi'
                                        ? 'border-brand-400 bg-brand-50 text-brand-700 ring-1 ring-brand-300'
                                        : 'border-line bg-surface text-stone-600',
                                )}
                            >
                                Pay by UPI
                            </button>
                            <button
                                type="button"
                                onClick={() => set('payment', 'cod')}
                                className={cn(
                                    'rounded-xl border py-3 font-bold transition',
                                    f.payment === 'cod'
                                        ? 'border-brand-400 bg-brand-50 text-brand-700 ring-1 ring-brand-300'
                                        : 'border-line bg-surface text-stone-600',
                                )}
                            >
                                Pay on {f.service === 'delivery' ? 'delivery' : 'pickup'}
                            </button>
                        </div>
                    ) : (
                        <div className="rounded-xl border border-line bg-surface px-3 py-3 text-sm font-semibold text-stone-600">
                            Pay on {f.service === 'delivery' ? 'delivery' : 'pickup'} — cash or card. Online
                            payment isn't set up yet.
                        </div>
                    )}
                </div>

                <div className="rounded-2xl border border-line bg-surface p-4 shadow-soft">
                    {cart.map((l) => (
                        <div key={l.key} className="flex justify-between py-0.5 text-sm">
                            <span className="text-stone-600">
                                {l.qty} × {l.name}
                            </span>
                            <span className="tnum">{rupee(l.price * l.qty)}</span>
                        </div>
                    ))}
                    <div className="mt-2 flex justify-between border-t border-line pt-2 text-sm text-stone-500">
                        <span>Subtotal</span>
                        <span className="tnum">{rupee(subtotal)}</span>
                    </div>
                    <div className="flex justify-between text-sm text-stone-500">
                        <span>GST</span>
                        <span className="tnum">{rupee(tax)}</span>
                    </div>
                    <div className="mt-1 flex justify-between border-t border-line pt-1 font-bold">
                        <span>Estimated total</span>
                        <span className="tnum">{rupee(subtotal + tax)}</span>
                    </div>
                </div>

                {err && (
                    <div className="rounded-xl bg-red-50 p-3 text-sm font-semibold text-red-700">{err}</div>
                )}

                <button
                    type="button"
                    onClick={place}
                    disabled={busy || closed}
                    className="flex w-full items-center justify-center gap-2 rounded-xl bg-brand-500 py-4 text-base font-bold text-white shadow-brand active:scale-95 disabled:opacity-50"
                >
                    {busy ? 'Placing order…' : 'Place order'}
                    <ArrowRight className="h-5 w-5" />
                </button>
                <p className="text-center text-xs text-stone-400">
                    You'll see live order status next — no account needed.
                </p>
            </div>
        </div>
    );
}

function OrderPage({ uuid }) {
    const [order, setOrder] = useState(null);
    const [qr, setQr] = useState('');
    const [err, setErr] = useState(false);
    const [reporting, setReporting] = useState(false);
    const { navigate, content } = useShop();

    useEffect(() => {
        let alive = true;
        const load = () =>
            api(`/shop/api/orders/${uuid}`)
                .then((o) => {
                    if (alive) setOrder(o);
                })
                .catch(() => alive && setErr(true));
        load();
        const t = setInterval(load, 8000);
        return () => {
            alive = false;
            clearInterval(t);
        };
    }, [uuid]);

    useEffect(() => {
        if (order?.upi_uri)
            QRCode.toDataURL(order.upi_uri, {
                width: 240,
                margin: 1,
                color: { dark: '#1c1714', light: '#ffffff' },
            })
                .then(setQr)
                .catch(() => {});
    }, [order?.upi_uri]);

    async function reportPaid() {
        setReporting(true);
        try {
            const o = await api(`/shop/api/orders/${uuid}/report-paid`, 'POST');
            setOrder(o);
        } catch {
            // Transient failure — the 8s poll or a retap will pick it up.
        } finally {
            setReporting(false);
        }
    }

    if (err)
        return (
            <div className="mx-auto max-w-md px-4 py-24 text-center">
                <h1 className="font-display text-2xl font-bold">Order not found</h1>
                <button
                    type="button"
                    onClick={() => navigate('/menu')}
                    className="mt-4 rounded-xl bg-brand-500 px-5 py-2.5 font-bold text-white"
                >
                    Back to menu
                </button>
            </div>
        );
    if (!order) return <div className="px-4 py-24 text-center text-stone-400">Loading your order…</div>;

    const steps = ['pending', 'preparing', 'ready', 'delivered'];
    const at = Math.max(0, steps.indexOf(order.fulfillment_status || 'pending'));
    const isVoid = order.status === 'void';
    const isPaid = order.status === 'paid';

    return (
        <div className="mx-auto max-w-lg px-4 py-10">
            <div className="text-center">
                <div
                    className={cn(
                        'mx-auto flex h-16 w-16 items-center justify-center rounded-full',
                        isVoid ? 'bg-red-100 text-red-600' : 'bg-emerald-100 text-emerald-600',
                    )}
                >
                    <CheckCircle2 className="h-9 w-9" />
                </div>
                <h1 className="font-display mt-4 text-3xl font-extrabold">
                    {isVoid ? 'Order cancelled' : 'Order placed!'}
                </h1>
                <p className="mt-1 text-stone-500">
                    Order <span className="tnum font-bold text-ink">#{order.id}</span> ·{' '}
                    {order.service === 'delivery' ? 'Delivery' : 'Pickup'}
                </p>
                {!isVoid && (
                    <p className="mt-3 text-sm text-stone-500">
                        {order.service === 'delivery'
                            ? "We'll prepare it and head your way — track live status below."
                            : "We'll start preparing right away — swing by once it's marked Ready below."}
                    </p>
                )}
            </div>

            {/* status tracker — cancelled orders skip it, it's not meaningful once voided */}
            {!isVoid && (
                <div className="mt-6 flex items-center justify-between rounded-2xl border border-line bg-surface p-4 shadow-card">
                    {[
                        'Placed',
                        'Preparing',
                        'Ready',
                        order.service === 'delivery' ? 'Delivered' : 'Picked up',
                    ].map((label, i) => (
                        <React.Fragment key={label}>
                            <div className="flex flex-col items-center gap-1">
                                <span
                                    className={cn(
                                        'flex h-8 w-8 items-center justify-center rounded-full text-xs font-black',
                                        i <= at ? 'bg-brand-500 text-white' : 'bg-stone-100 text-stone-400',
                                    )}
                                >
                                    {i + 1}
                                </span>
                                <span
                                    className={cn(
                                        'text-[10px] font-bold',
                                        i <= at ? 'text-brand-600' : 'text-stone-400',
                                    )}
                                >
                                    {label}
                                </span>
                            </div>
                            {i < 3 && (
                                <span
                                    className={cn(
                                        'mx-1 h-0.5 flex-1 rounded',
                                        i < at ? 'bg-brand-500' : 'bg-stone-200',
                                    )}
                                />
                            )}
                        </React.Fragment>
                    ))}
                </div>
            )}

            {/* payment status — never render a QR that isn't live: void/paid/no-UPI all get a plain message instead */}
            {isVoid ? (
                <div className="mt-5 rounded-2xl border border-red-200 bg-red-50 p-5 text-center shadow-card">
                    <div className="font-display text-lg font-bold text-red-700">
                        This order was cancelled
                    </div>
                    <p className="mt-1 text-sm text-red-600">
                        If you were expecting this order, please get in touch
                        {content?.phone ? (
                            <>
                                {' '}
                                — call{' '}
                                <a href={`tel:${content.phone}`} className="font-bold underline">
                                    {content.phone}
                                </a>
                            </>
                        ) : (
                            '.'
                        )}
                    </p>
                </div>
            ) : isPaid ? (
                <div className="mt-5 rounded-2xl border border-emerald-200 bg-emerald-50 p-5 text-center shadow-card">
                    <div className="font-bold text-emerald-700">Paid ✓ — confirmed</div>
                    <div className="tnum mt-1 text-2xl font-extrabold text-ink">{rupee(order.total)}</div>
                </div>
            ) : order.payment_reported_at ? (
                <div className="mt-5 rounded-2xl border border-amber-200 bg-amber-50 p-5 text-center shadow-card">
                    <div className="font-bold text-amber-700">Payment reported</div>
                    <div className="tnum mt-1 text-2xl font-extrabold text-ink">{rupee(order.total)}</div>
                    <p className="mt-1 text-xs text-stone-500">
                        {content?.name || 'The restaurant'} will confirm shortly.
                    </p>
                </div>
            ) : order.upi_uri ? (
                <div className="mt-5 rounded-2xl border border-line bg-surface p-5 text-center shadow-card">
                    <div className="text-sm font-bold uppercase tracking-wide text-stone-400">Pay by UPI</div>
                    <div className="tnum mt-1 text-3xl font-extrabold text-ink">{rupee(order.total)}</div>
                    {qr && (
                        <img
                            src={qr}
                            alt="UPI QR"
                            width={200}
                            height={200}
                            className="mx-auto my-4 rounded-xl border border-line"
                        />
                    )}
                    <a
                        href={order.upi_uri}
                        className="mb-2 inline-flex items-center gap-1.5 font-bold text-brand-600 underline sm:hidden"
                    >
                        Open UPI app
                    </a>
                    <div className="text-xs text-stone-400">Scan with any UPI app · {order.upi_id}</div>
                    <button
                        type="button"
                        onClick={reportPaid}
                        disabled={reporting}
                        className="mt-4 w-full rounded-xl bg-brand-500 py-3 font-bold text-white shadow-brand active:scale-95 disabled:opacity-50"
                    >
                        {reporting ? 'Reporting…' : "I've paid"}
                    </button>
                </div>
            ) : (
                <div className="mt-5 rounded-2xl border border-line bg-surface p-5 text-center shadow-soft">
                    <div className="font-bold text-ink">
                        Pay {order.service === 'delivery' ? 'on delivery' : 'on pickup'}
                    </div>
                    <div className="tnum mt-1 text-2xl font-extrabold text-ink">{rupee(order.total)}</div>
                    <p className="mt-1 text-xs text-stone-400">
                        Cash or card —{' '}
                        {order.payment_mode === 'upi'
                            ? "online payment isn't available right now"
                            : 'no online payment needed'}
                        .
                    </p>
                </div>
            )}

            {/* items */}
            <div className="mt-5 rounded-2xl border border-line bg-surface p-4 shadow-soft">
                {order.items.map((i, k) => (
                    <div key={k} className="flex justify-between py-0.5 text-sm">
                        <span className="text-stone-600">
                            {i.qty} × {i.name}
                        </span>
                        <span className="tnum">{rupee(i.line_total)}</span>
                    </div>
                ))}
                <div className="mt-2 flex justify-between border-t border-line pt-2 text-sm text-stone-500">
                    <span>GST</span>
                    <span className="tnum">{rupee(order.tax)}</span>
                </div>
                <div className="mt-1 flex justify-between text-lg font-extrabold">
                    <span>Total</span>
                    <span className="tnum">{rupee(order.total)}</span>
                </div>
                {order.address && (
                    <div className="mt-3 text-sm text-stone-500">
                        <b className="text-ink">Deliver to:</b> {order.address}
                    </div>
                )}
            </div>

            <button
                type="button"
                onClick={() => navigate('/menu')}
                className="mt-6 w-full rounded-xl border border-line bg-surface py-3 font-bold text-stone-700 shadow-soft hover:bg-stone-50"
            >
                Order more
            </button>
        </div>
    );
}

function AboutPage() {
    const { content } = useShop();
    return (
        <div className="mx-auto max-w-2xl px-4 py-12">
            <h1 className="font-display text-4xl font-extrabold">Our story</h1>
            {content?.about_story ? (
                <p className="mt-6 whitespace-pre-line text-lg leading-relaxed text-stone-600">
                    {content.about_story}
                </p>
            ) : (
                <p className="mt-6 text-stone-400">Story coming soon.</p>
            )}
            {content?.founder_message && (
                <figure className="mt-10 rounded-2xl border border-line bg-surface p-6 shadow-card">
                    <blockquote className="font-display text-xl italic text-ink">
                        “{content.founder_message}”
                    </blockquote>
                    <figcaption className="mt-3 text-sm font-bold text-brand-600">— Founder</figcaption>
                </figure>
            )}
            <div className="mt-8 flex gap-3">
                {safeHref(content?.instagram) && (
                    <a
                        href={safeHref(content.instagram)}
                        target="_blank"
                        rel="noreferrer"
                        className="flex items-center gap-2 rounded-xl bg-stone-100 px-4 py-2.5 font-bold text-stone-700 hover:bg-brand-50 hover:text-brand-600"
                    >
                        <Instagram className="h-5 w-5" />
                        Instagram
                    </a>
                )}
                {safeHref(content?.facebook) && (
                    <a
                        href={safeHref(content.facebook)}
                        target="_blank"
                        rel="noreferrer"
                        className="flex items-center gap-2 rounded-xl bg-stone-100 px-4 py-2.5 font-bold text-stone-700 hover:bg-brand-50 hover:text-brand-600"
                    >
                        <Facebook className="h-5 w-5" />
                        Facebook
                    </a>
                )}
            </div>
        </div>
    );
}

function ContactPage() {
    const { content } = useShop();
    const [f, setF] = useState({ name: '', email: '', phone: '', message: '' });
    const [sent, setSent] = useState(false);
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState('');
    const [fieldErrs, setFieldErrs] = useState(null);
    const set = (k, v) => setF((s) => ({ ...s, [k]: v }));
    const input = (hasErr) =>
        cn(
            'w-full rounded-xl border bg-surface px-3 py-2.5 text-sm outline-none focus:border-brand-400 focus:ring-2 focus:ring-brand-200',
            hasErr ? 'border-red-300' : 'border-line',
        );

    async function send() {
        setErr('');
        setFieldErrs(null);
        if (f.name.trim().length < 2) return setErr('Please enter your name.');
        if (f.message.trim().length < 3) return setErr('Please enter a message.');
        setBusy(true);
        try {
            await api('/shop/api/contact', 'POST', f);
            setSent(true);
        } catch (e) {
            setErr(e.message || 'Could not send. Please try again.');
            if (e.status === 422 && e.errors) setFieldErrs(e.errors);
        } finally {
            setBusy(false);
        }
    }

    const wa = content?.whatsapp ? content.whatsapp.replace(/[^0-9]/g, '') : null;

    return (
        <div className="mx-auto max-w-4xl px-4 py-12">
            <h1 className="font-display text-4xl font-extrabold">Get in touch</h1>
            <div className="mt-8 grid gap-8 md:grid-cols-2">
                <div>
                    {sent ? (
                        <div className="rounded-2xl border border-emerald-200 bg-emerald-50 p-6 text-center">
                            <CheckCircle2 className="mx-auto h-10 w-10 text-emerald-600" />
                            <h2 className="mt-3 font-display text-xl font-bold">Message sent!</h2>
                            <p className="mt-1 text-sm text-stone-500">We'll get back to you soon.</p>
                        </div>
                    ) : (
                        <div className="space-y-3">
                            <div>
                                <input
                                    value={f.name}
                                    onChange={(e) => set('name', e.target.value)}
                                    className={input(fieldMsg(fieldErrs, 'name'))}
                                    placeholder="Name"
                                />
                                <FieldError errors={fieldErrs} field="name" />
                            </div>
                            <div>
                                <input
                                    value={f.email}
                                    onChange={(e) => set('email', e.target.value)}
                                    type="email"
                                    className={input(fieldMsg(fieldErrs, 'email'))}
                                    placeholder="Email (optional)"
                                />
                                <FieldError errors={fieldErrs} field="email" />
                            </div>
                            <div>
                                <input
                                    value={f.phone}
                                    onChange={(e) => set('phone', e.target.value)}
                                    inputMode="tel"
                                    className={input(fieldMsg(fieldErrs, 'phone'))}
                                    placeholder="Phone (optional)"
                                />
                                <FieldError errors={fieldErrs} field="phone" />
                            </div>
                            <div>
                                <textarea
                                    value={f.message}
                                    onChange={(e) => set('message', e.target.value)}
                                    rows={4}
                                    className={input(fieldMsg(fieldErrs, 'message'))}
                                    placeholder="Your message"
                                />
                                <FieldError errors={fieldErrs} field="message" />
                            </div>
                            {err && (
                                <div className="rounded-lg bg-red-50 px-3 py-2 text-sm font-semibold text-red-700">
                                    {err}
                                </div>
                            )}
                            <button
                                type="button"
                                onClick={send}
                                disabled={busy}
                                className="w-full rounded-xl bg-brand-500 py-3 font-bold text-white shadow-brand active:scale-95 disabled:opacity-50"
                            >
                                {busy ? 'Sending…' : 'Send message'}
                            </button>
                        </div>
                    )}
                </div>
                <div className="space-y-4">
                    {content?.phone && (
                        <a
                            href={`tel:${content.phone}`}
                            className="flex items-center gap-3 rounded-2xl border border-line bg-surface p-4 shadow-soft"
                        >
                            <Phone className="h-6 w-6 text-brand-500" />
                            <div>
                                <div className="text-xs font-bold uppercase text-stone-400">Call us</div>
                                <div className="font-bold">{content.phone}</div>
                            </div>
                        </a>
                    )}
                    {wa && (
                        <a
                            href={`https://wa.me/${wa}`}
                            target="_blank"
                            rel="noreferrer"
                            className="flex items-center gap-3 rounded-2xl border border-line bg-surface p-4 shadow-soft"
                        >
                            <span className="text-2xl">💬</span>
                            <div>
                                <div className="text-xs font-bold uppercase text-stone-400">WhatsApp</div>
                                <div className="font-bold">{content.whatsapp}</div>
                            </div>
                        </a>
                    )}
                    {content?.hours && (
                        <div className="flex items-start gap-3 rounded-2xl border border-line bg-surface p-4 shadow-soft">
                            <Clock className="mt-0.5 h-6 w-6 text-brand-500" />
                            <div>
                                <div className="text-xs font-bold uppercase text-stone-400">Hours</div>
                                <div className="whitespace-pre-line font-semibold text-stone-700">
                                    {content.hours}
                                </div>
                            </div>
                        </div>
                    )}
                    {safeHttpsSrc(content?.map_embed) && (
                        <iframe
                            title="map"
                            src={safeHttpsSrc(content.map_embed)}
                            className="h-52 w-full rounded-2xl border border-line"
                            loading="lazy"
                        ></iframe>
                    )}
                </div>
            </div>
        </div>
    );
}

// ==================================================================== App root
function App() {
    const [path, setPath] = useState(window.location.pathname);
    const [menu, setMenu] = useState([]);
    const [menuLoading, setMenuLoading] = useState(true);
    const [menuError, setMenuError] = useState(false);
    const [content, setContent] = useState(null);
    const [cart, setCart] = useState(() => load(CART_KEY, []));
    const [lastOrder, setLastOrder] = useState(() => lastOrderUuid());

    const remember = (o) => {
        rememberOrder(o);
        setLastOrder(o.uuid);
    };
    const reloadMenu = () => {
        setMenuLoading(true);
        setMenuError(false);
        api('/shop/api/menu')
            .then((m) => {
                setMenu(m);
                setMenuLoading(false);
            })
            .catch(() => {
                setMenuError(true);
                setMenuLoading(false);
            });
    };

    useEffect(() => {
        save(CART_KEY, cart);
    }, [cart]);
    // Reconcile a persisted cart against the live menu: drop items/variations that
    // no longer exist or were de-listed, and refresh prices/photos to current values.
    useEffect(() => {
        if (!menu.length) return;
        const all = menu.flatMap((c) => c.items);
        setCart((c) =>
            c
                .map((l) => {
                    const item = all.find((i) => i.id === l.id);
                    if (!item) return null;
                    const variation = l.vid ? item.variations.find((v) => v.id === l.vid) : null;
                    if (l.vid && !variation) return null;
                    return {
                        ...l,
                        price: variation ? variation.price : item.price,
                        image: item.image,
                        name: item.name + (variation ? ` (${variation.name})` : ''),
                        gst_rate: item.gst_rate,
                    };
                })
                .filter(Boolean),
        );
    }, [menu]);
    useEffect(() => {
        reloadMenu();
        api('/shop/api/content')
            .then(setContent)
            .catch(() => {
                // Content is all optional/defensively-guarded downstream — one silent retry
                // covers a transient blip without a dedicated error UI for a non-critical fetch.
                setTimeout(
                    () =>
                        api('/shop/api/content')
                            .then(setContent)
                            .catch(() => {}),
                    3000,
                );
            });
        const on = () => setPath(window.location.pathname);
        window.addEventListener('popstate', on);
        return () => window.removeEventListener('popstate', on);
    }, []);

    const navigate = (to) => {
        window.history.pushState({}, '', to);
        setPath(to);
        window.scrollTo(0, 0);
    };

    const keyOf = (id, vid) => `${id}:${vid || '0'}`;
    const cartQty = (id, vid) => cart.find((l) => l.key === keyOf(id, vid))?.qty || 0;
    const add = (item, variation) =>
        setCart((c) => {
            const key = keyOf(item.id, variation?.id);
            const i = c.findIndex((l) => l.key === key);
            if (i >= 0) {
                const n = [...c];
                n[i] = { ...n[i], qty: n[i].qty + 1 };
                return n;
            }
            return [
                ...c,
                {
                    key,
                    id: item.id,
                    vid: variation?.id || null,
                    name: item.name + (variation ? ` (${variation.name})` : ''),
                    price: variation ? variation.price : item.price,
                    image: item.image,
                    gst_rate: item.gst_rate,
                    qty: 1,
                },
            ];
        });
    const setQty = (id, vid, q) =>
        setCart((c) =>
            c.map((l) => (l.key === keyOf(id, vid) ? { ...l, qty: q } : l)).filter((l) => l.qty > 0),
        );
    const remove = (id, vid) => setCart((c) => c.filter((l) => l.key !== keyOf(id, vid)));
    const clear = () => setCart([]);

    const count = cart.reduce((n, l) => n + l.qty, 0);
    const subtotal = cart.reduce((n, l) => n + l.price * l.qty, 0);
    // Per-line tax, mirroring ShopController::recompute() exactly (line total rounded
    // to cents, then taxed, then summed) — a single blended rate here would drift from
    // the server's per-item total on any mixed-rate menu.
    const tax = cart.reduce(
        (n, l) => n + round2(round2(l.price * l.qty) * ((Number(l.gst_rate) || 0) / 100)),
        0,
    );

    const ctx = {
        menu,
        menuLoading,
        menuError,
        reloadMenu,
        content,
        navigate,
        cart,
        cartQty,
        add,
        setQty,
        remove,
        clear,
        count,
        subtotal,
        tax,
        lastOrderUuid: lastOrder,
        rememberOrder: remember,
    };

    // Logo-derived accent themes the whole storefront; no accent → saffron defaults.
    const accent = useMemo(() => accentStyle(content?.accent), [content?.accent]);

    let page;
    if (path.startsWith('/menu')) page = <MenuPage />;
    else if (path.startsWith('/cart')) page = <CartPage />;
    else if (path.startsWith('/checkout')) page = <CheckoutPage />;
    else if (path.startsWith('/about')) page = <AboutPage />;
    else if (path.startsWith('/contact')) page = <ContactPage />;
    else if (path.startsWith('/order/'))
        page = <OrderPage uuid={decodeURIComponent(path.split('/order/')[1] || '')} />;
    else page = <Home />;

    return (
        <Ctx.Provider value={ctx}>
            <div style={accent} className="flex min-h-[100dvh] flex-col bg-cream text-ink">
                <Header />
                <main className="flex-1">{page}</main>
                <Footer />
            </div>
        </Ctx.Provider>
    );
}

initPwaInstall();
createRoot(document.getElementById('shop')).render(<App />);
