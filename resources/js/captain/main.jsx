import {
    ArrowLeft,
    BookOpen,
    CheckCircle2,
    ChefHat,
    Inbox,
    Loader2,
    Minus,
    Plus,
    Receipt,
    UtensilsCrossed,
    Wifi,
    WifiOff,
} from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { initPwaInstall } from '../pwa';
import { AppSwitcher, Button, cn, InstallButton, LogoutButton, Pill, rupee, Sheet, VegDot } from '../ui';

const csrf = document.querySelector('meta[name=csrf-token]')?.content || '';
const MENU_KEY = 'captain.menu.v1';
const TABLES_KEY = 'captain.tables.v1';
const QUEUE_KEY = 'captain.queue.v2';
const REJECTED_STORE = 'captain.rejected.v1';
const RETRY_MS = 5000;
const uid = () => (crypto.randomUUID ? crypto.randomUUID() : String(Date.now()) + Math.random());

const loadJSON = (k, d) => {
    try {
        return JSON.parse(localStorage.getItem(k)) ?? d;
    } catch {
        return d;
    }
};
const saveJSON = (k, v) => localStorage.setItem(k, JSON.stringify(v));

// "12m" / "1h 05m" since a table's bill was opened.
const sinceLabel = (iso, now) => {
    if (!iso) return null;
    const m = Math.max(0, Math.floor((now - new Date(iso).getTime()) / 60000));
    return m < 60 ? `${m}m` : `${Math.floor(m / 60)}h ${String(m % 60).padStart(2, '0')}m`;
};

// Thrown for a real HTTP response (server said no) — distinct from a network
// failure (fetch itself rejected), so callers can tell "offline" from "rejected".
class HttpError extends Error {
    constructor(status) {
        super(`http ${status}`);
        this.status = status;
    }
}

// Expired/missing session — never render its response as real data; send the
// waiter back to log in instead of dead-ending on a retry that can't succeed.
const isSessionExpired = (e) => e instanceof HttpError && (e.status === 401 || e.status === 419);

async function postJSON(url, body) {
    const res = await fetch(url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, Accept: 'application/json' },
        body: JSON.stringify(body),
    });
    if (!res.ok) throw new HttpError(res.status);
    return res.json();
}

async function getJSON(url) {
    const res = await fetch(url, { headers: { Accept: 'application/json' } });
    if (!res.ok) throw new HttpError(res.status);
    return res.json();
}

function App() {
    const [menu, setMenu] = useState(() => loadJSON(MENU_KEY, []));
    const [tables, setTables] = useState(() => loadJSON(TABLES_KEY, []));
    const [table, setTable] = useState(null); // selected table object or null
    const [active, setActive] = useState(null); // the table's shared open order, or null (new bill)
    const [activeCat, setActiveCat] = useState(null);
    const [cart, setCart] = useState([]); // existing (fired, locked) lines + new (unfired) lines
    const [queue, setQueue] = useState(() => loadJSON(QUEUE_KEY, [])); // rounds waiting for a connection
    const [rejected, setRejected] = useState(() => loadJSON(REJECTED_STORE, [])); // queued rounds the server refused
    const [retry, setRetry] = useState(0);
    const flushing = useRef(false);
    const [online, setOnline] = useState(navigator.onLine);
    const [cartOpen, setCartOpen] = useState(false);
    const [hydrating, setHydrating] = useState(false); // checking this table for a running bill before showing the menu
    const [hydrateFailed, setHydrateFailed] = useState(false);
    const [toast, setToast] = useState(null); // { tone: 'success'|'brand'|'danger', text } | null
    const [status, setStatus] = useState({}); // tableId -> live order status from /api/floor
    const [statusLoaded, setStatusLoaded] = useState(false);
    const [now, setNow] = useState(Date.now());
    const toastTimer = useRef(null);
    const tableParamHandled = useRef(false);
    // Idempotency keys: stable per bill/round so a retried/queued send replays
    // the SAME uuid and the server dedupes it instead of creating a duplicate
    // order/KOT. Minted lazily on first use, cleared once the round they cover has
    // actually landed (or, for the offline queue, right after each op is queued so
    // the next queued op for the same table gets its own distinct key).
    const billUuidRef = useRef(null);
    const roundUuidRef = useRef(null);
    const takeBillUuid = () => (billUuidRef.current ??= uid());
    const takeRoundUuid = () => (roundUuidRef.current ??= uid());
    const resetIdemKeys = () => {
        billUuidRef.current = null;
        roundUuidRef.current = null;
    };

    useEffect(() => {
        if (!online) return;
        getJSON('/api/menu')
            .then((d) => {
                setMenu(d);
                saveJSON(MENU_KEY, d);
            })
            .catch((e) => {
                if (isSessionExpired(e)) window.location.href = '/login';
            });
        getJSON('/api/tables')
            .then((d) => {
                setTables(d);
                saveJSON(TABLES_KEY, d);
            })
            .catch((e) => {
                if (isSessionExpired(e)) window.location.href = '/login';
            });
    }, [online]);

    useEffect(() => {
        if (activeCat === null && menu.length) setActiveCat(menu[0].id);
    }, [menu, activeCat]);

    // Live per-table order status (occupied / preparing / ready) — polled for the waiter.
    useEffect(() => {
        if (!online) return;
        let cancelled = false;
        // getJSON rejects on a non-2xx instead of parsing it as table data — an
        // expired session must never read as "every table is Free".
        const load = () =>
            getJSON('/api/floor')
                .then((d) => {
                    if (cancelled) return;
                    const m = {};
                    (Array.isArray(d) ? d : []).forEach((x) => {
                        m[x.id] = x;
                    });
                    setStatus(m);
                    setStatusLoaded(true);
                })
                .catch((e) => {
                    if (isSessionExpired(e)) window.location.href = '/login';
                });
        load();
        const id = setInterval(load, 5000);
        return () => {
            cancelled = true;
            clearInterval(id);
        };
    }, [online]);

    useEffect(() => {
        const t = setInterval(() => setNow(Date.now()), 30000);
        return () => clearInterval(t);
    }, []);

    useEffect(() => {
        const on = () => setOnline(true),
            off = () => setOnline(false);
        window.addEventListener('online', on);
        window.addEventListener('offline', off);
        return () => {
            window.removeEventListener('online', on);
            window.removeEventListener('offline', off);
        };
    }, []);

    useEffect(() => saveJSON(QUEUE_KEY, queue), [queue]);
    useEffect(() => saveJSON(REJECTED_STORE, rejected), [rejected]);

    // Send the queue when back online, oldest first and one at a time. Each result removes
    // its own round and re-runs this effect for the next one, so a round added meanwhile is
    // neither lost nor sent twice.
    useEffect(() => {
        if (!online || !queue.length || flushing.current) return;
        const [round] = queue;
        flushing.current = true;
        postJSON(round.url, round.body)
            .then(() => 'done')
            .catch((e) => {
                if (isSessionExpired(e)) return 'login';
                // A 4xx will be the same on every retry (the bill was settled, a dish is
                // gone). Keeping it would block every round behind it.
                const final = e instanceof HttpError && e.status >= 400 && e.status < 500 && e.status !== 429;
                return final ? 'rejected' : 'retry';
            })
            .then((result) => {
                flushing.current = false;
                if (result === 'login') {
                    window.location.href = '/login';
                } else if (result === 'retry') {
                    setTimeout(() => setRetry((n) => n + 1), RETRY_MS);
                } else {
                    if (result === 'rejected') setRejected((r) => [...r, round]);
                    setQueue((q) => q.filter((x) => x.id !== round.id));
                }
            });
    }, [online, queue, retry]);

    useEffect(() => () => clearTimeout(toastTimer.current), []);

    // Floor's "?table=" deep link (waiter taps a table on the floor map) — open
    // it here once both the table list AND live status have loaded. Waiting for
    // status matters: opening before it's known whether the table already has a
    // running bill would read it as free and risk firing a duplicate order.
    useEffect(() => {
        if (tableParamHandled.current || !tables.length || !statusLoaded) return;
        const id = Number(new URLSearchParams(location.search).get('table'));
        tableParamHandled.current = true;
        const t = id && tables.find((x) => x.id === id);
        if (t) openTable(t);
    }, [tables, statusLoaded]);

    const totals = useMemo(() => {
        let sub = 0;
        for (const l of cart) sub += l.price * l.qty;
        return { sub };
    }, [cart]);
    const count = cart.reduce((n, l) => n + l.qty, 0); // whole bill (existing + new)
    const newLines = cart.filter((l) => !l.existing); // this round only — what "Send" fires
    const newCount = newLines.reduce((n, l) => n + l.qty, 0);
    const newSub = newLines.reduce((n, l) => n + l.price * l.qty, 0);

    function addItem(item, variation) {
        const price = variation ? Number(variation.price) : Number(item.price);
        const key = `n:${item.id}:${variation ? variation.id : '0'}`;
        setCart((c) => {
            const i = c.findIndex((x) => x.key === key);
            if (i >= 0) {
                const n = [...c];
                n[i] = { ...n[i], qty: n[i].qty + 1 };
                return n;
            }
            return [
                ...c,
                {
                    key,
                    menu_item_id: item.id,
                    item_variation_id: variation ? variation.id : null,
                    name: item.name + (variation ? ` (${variation.name})` : ''),
                    is_veg: item.is_veg,
                    price,
                    qty: 1,
                    existing: false,
                },
            ];
        });
    }
    // Only ever touches new (unfired) lines — existing ones render read-only (append-only waiter).
    const setQty = (key, d) =>
        setCart((c) =>
            c
                .map((x) => (x.key === key ? { ...x, qty: Math.max(0, x.qty + d) } : x))
                .filter((x) => x.qty > 0),
        );
    const qtyOf = (item, variation) => {
        const key = `n:${item.id}:${variation ? variation.id : '0'}`;
        return cart.find((x) => x.key === key)?.qty || 0;
    };

    // Hydrate a table's shared bill: existing (already-fired) lines render locked;
    // the waiter can only append a new round on top, never edit/delete a fired line.
    function loadBill(o) {
        resetIdemKeys();
        setActive(o);
        setCart(
            o.items.map((it) => ({
                key: `e:${it.id}`,
                menu_item_id: it.menu_item_id,
                item_variation_id: it.item_variation_id,
                name: it.name,
                is_veg: it.is_veg,
                price: Number(it.unit_price),
                qty: it.qty,
                existing: true,
            })),
        );
    }

    // Tap a table: load its running bill if one exists, else start a fresh one.
    // While that check is in flight (or if it fails) we must NOT show an empty
    // editable cart — the waiter could fire a brand-new bill on top of a table
    // that already has one running, duplicating the round.
    function openTable(t) {
        resetIdemKeys();
        setTable(t);
        setActive(null);
        setCart([]);
        setHydrateFailed(false);
        const s = status[t.id];
        if (!s?.order_id) return;
        setHydrating(true);
        getJSON(`/api/orders/${s.order_id}`)
            .then(loadBill)
            .catch((e) => {
                if (isSessionExpired(e)) window.location.href = '/login';
                else setHydrateFailed(true);
            })
            .then(() => setHydrating(false));
    }

    function flash(tone, text, ms = 3000) {
        setToast({ tone, text });
        clearTimeout(toastTimer.current);
        toastTimer.current = setTimeout(() => setToast(null), ms);
    }

    function send() {
        if (!table || !newLines.length) return;
        const items = newLines.map((l) => ({
            menu_item_id: l.menu_item_id,
            item_variation_id: l.item_variation_id,
            qty: l.qty,
        }));
        const url = active ? `/api/orders/${active.id}/items` : '/api/orders';
        const body = active
            ? { items, kot_uuid: takeRoundUuid() }
            : { uuid: takeBillUuid(), type: 'dine_in', payment_mode: null, table_id: table.id, items };
        const sentCount = newCount;
        postJSON(url, body)
            .then((order) => {
                // Stay on this table — the waiter usually keeps adding rounds
                // (starters, then mains, then dessert) rather than bouncing
                // back to the picker after every send.
                loadBill(order);
                setCartOpen(false);
                flash(
                    'success',
                    `Sent ${sentCount} ${sentCount === 1 ? 'item' : 'items'} to kitchen ✓`,
                    2500,
                );
            })
            .catch((e) => {
                // A 419/401 here is not a "try again" error — retrying just fails the
                // same way forever. Send the waiter to log back in instead of dead-ending.
                if (isSessionExpired(e)) {
                    window.location.href = '/login';
                    return;
                }
                // Only a genuine offline/network failure gets queued — a server
                // rejection while online (419/422/500...) must surface as an
                // error, not a false "Queued for kitchen" the kitchen never sees.
                const networkFailure = !navigator.onLine || !(e instanceof HttpError);
                if (networkFailure) {
                    const round = {
                        id: body.kot_uuid || body.uuid,
                        url,
                        body,
                        table: table.name,
                        items: newLines.map((l) => `${l.qty}× ${l.name}`).join(', '),
                    };
                    setQueue((q) => [...q, round]);
                    // Distinct keys for whatever the waiter sends next on this table —
                    // otherwise two queued creates for the same table would both carry
                    // the same uuid and the second would collide/dedupe against the
                    // first instead of flushing as create + shared-append.
                    resetIdemKeys();
                    setCart((c) => c.filter((l) => l.existing));
                    setCartOpen(false);
                    flash(
                        'brand',
                        `${sentCount} ${sentCount === 1 ? 'item' : 'items'} queued — will sync when back online`,
                        4500,
                    );
                } else {
                    flash('danger', 'Could not send — the kitchen has not received this. Try again.', 4500);
                }
            });
    }

    const cat = menu.find((c) => c.id === activeCat);

    // ---------------------------------------------------------------- Table picker
    if (!table) {
        const areas = tables.reduce((m, t) => {
            const a = t.area || 'Tables';
            m[a] = m[a] || [];
            m[a].push(t);
            return m;
        }, {});
        const readyCount = Object.values(status).filter((s) => s.ready).length;
        return (
            <div className="flex h-[100dvh] flex-col bg-warm text-ink">
                <Header
                    online={online}
                    queue={queue}
                    subtitle={readyCount ? `${readyCount} ready to serve` : 'Pick a table'}
                />
                <RejectedRounds
                    rounds={rejected}
                    onDismiss={(id) => setRejected((r) => r.filter((x) => x.id !== id))}
                />
                {readyCount > 0 && (
                    <div
                        role="status"
                        className="flex items-center justify-center gap-2 bg-emerald-500 px-4 py-2 text-sm font-bold text-white"
                    >
                        <CheckCircle2 className="h-4 w-4" aria-hidden="true" />
                        {readyCount} {readyCount === 1 ? 'order' : 'orders'} ready to serve
                    </div>
                )}
                <main className="flex-1 overflow-auto p-4 pb-[max(1rem,env(safe-area-inset-bottom))]">
                    {tables.length === 0 && (
                        <div className="flex h-full flex-col items-center justify-center px-8 text-center text-stone-400">
                            <UtensilsCrossed
                                className="h-12 w-12 text-stone-300"
                                aria-hidden="true"
                                strokeWidth={1.5}
                            />
                            <div className="mt-3 text-sm font-medium">
                                {online ? 'Loading tables…' : 'No tables cached — go online'}
                            </div>
                        </div>
                    )}
                    {Object.entries(areas).map(([area, list]) => (
                        <div key={area} className="mb-6">
                            <div className="font-display mb-2.5 px-1 text-xs font-bold uppercase tracking-widest text-stone-400">
                                {area}
                            </div>
                            <div className="grid grid-cols-3 gap-3 sm:grid-cols-4 md:grid-cols-6">
                                {list.map((t) => {
                                    const s = status[t.id] || {};
                                    return (
                                        <button
                                            type="button"
                                            key={t.id}
                                            onClick={() => openTable(t)}
                                            className={cn(
                                                'animate-pop relative flex aspect-square flex-col items-center justify-center gap-1 rounded-2xl border p-1 text-center shadow-sm transition active:scale-95 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2',
                                                // Ready gets its own colour (matches the floor screen), so a table
                                                // with food waiting never looks like an empty one.
                                                s.ready
                                                    ? 'border-sky-300 bg-sky-50 ring-1 ring-sky-300'
                                                    : s.occupied
                                                      ? 'border-brand-300 bg-brand-50'
                                                      : 'border-line bg-surface hover:border-brand-300 hover:shadow-md hover:shadow-brand-500/10',
                                            )}
                                        >
                                            <span className="tnum text-lg font-extrabold leading-none text-ink">
                                                {t.name}
                                            </span>
                                            {s.ready ? (
                                                <span className="inline-flex items-center gap-0.5 rounded-full bg-sky-500 px-1.5 py-0.5 text-[9px] font-bold uppercase leading-none text-white">
                                                    <ChefHat className="h-2.5 w-2.5" aria-hidden="true" />
                                                    Ready
                                                </span>
                                            ) : s.occupied ? (
                                                <span className="text-[9px] font-bold uppercase leading-none text-brand-600">
                                                    Preparing
                                                    {s.occupied_since
                                                        ? ` · ${sinceLabel(s.occupied_since, now)}`
                                                        : ''}
                                                </span>
                                            ) : (
                                                <span className="text-[10px] font-semibold leading-none text-emerald-600">
                                                    Free
                                                </span>
                                            )}
                                        </button>
                                    );
                                })}
                            </div>
                        </div>
                    ))}
                </main>
            </div>
        );
    }

    // ------------------------------------------------ Checking for a running bill
    // Never show a blank, editable cart while this is unresolved — the waiter
    // could fire a brand-new bill on top of one that's already running.
    if (hydrating || hydrateFailed) {
        return (
            <div className="flex h-[100dvh] flex-col bg-warm text-ink">
                <Header online={online} queue={queue} subtitle={table.name} />
                <main className="flex flex-1 flex-col items-center justify-center gap-3 px-8 text-center">
                    {hydrating ? (
                        <>
                            <Loader2 className="h-9 w-9 animate-spin text-brand-400" aria-hidden="true" />
                            <div className="text-sm font-semibold text-stone-500">
                                Checking {table.name} for a running bill…
                            </div>
                        </>
                    ) : (
                        <>
                            <WifiOff className="h-10 w-10 text-stone-300" aria-hidden="true" />
                            <div className="text-sm font-semibold text-stone-500">
                                Couldn't check {table.name} for a running bill.
                            </div>
                            <div className="mt-2 flex gap-2">
                                <Button
                                    variant="outline"
                                    size="md"
                                    onClick={() => {
                                        setTable(null);
                                        setActive(null);
                                        setCart([]);
                                    }}
                                >
                                    Change table
                                </Button>
                                <Button variant="primary" size="md" onClick={() => openTable(table)}>
                                    Retry
                                </Button>
                            </div>
                        </>
                    )}
                </main>
            </div>
        );
    }

    // ---------------------------------------------------------------- Menu / order builder
    const itemRow = (item, variation) => {
        const price = variation ? variation.price : item.price;
        const q = qtyOf(item, variation);
        return (
            <div
                key={`${item.id}:${variation ? variation.id : '0'}`}
                className={cn(
                    'flex items-center gap-3 rounded-2xl border bg-surface p-3 shadow-sm transition',
                    q > 0 ? 'border-brand-300 ring-1 ring-brand-200' : 'border-line',
                )}
            >
                <VegDot veg={item.is_veg} />
                <div className="min-w-0 flex-1">
                    <div className="text-[15px] font-semibold leading-tight text-ink">
                        {item.name}
                        {variation ? <span className="text-stone-400"> · {variation.name}</span> : null}
                    </div>
                    <div className="tnum mt-0.5 text-sm font-bold text-stone-500">{rupee(price)}</div>
                </div>
                {q === 0 ? (
                    <Button
                        variant="ghost"
                        size="md"
                        className="h-11 w-11 !px-0"
                        onClick={() => addItem(item, variation)}
                        aria-label={`Add ${item.name}`}
                    >
                        <Plus className="h-5 w-5" aria-hidden="true" />
                    </Button>
                ) : (
                    <div className="flex items-center gap-1.5">
                        <button
                            type="button"
                            onClick={() => setQty(`n:${item.id}:${variation ? variation.id : '0'}`, -1)}
                            aria-label={`Remove one ${item.name}`}
                            className="flex h-11 w-11 items-center justify-center rounded-xl bg-stone-100 text-stone-600 transition-transform hover:bg-stone-200 active:scale-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2"
                        >
                            <Minus className="h-5 w-5" aria-hidden="true" />
                        </button>
                        <span className="tnum w-6 text-center text-lg font-extrabold">{q}</span>
                        <button
                            type="button"
                            onClick={() => addItem(item, variation)}
                            aria-label={`Add one ${item.name}`}
                            className="flex h-11 w-11 items-center justify-center rounded-xl bg-brand-500 text-white shadow-sm shadow-brand-500/25 transition-transform hover:bg-brand-600 active:scale-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2"
                        >
                            <Plus className="h-5 w-5" aria-hidden="true" />
                        </button>
                    </div>
                )}
            </div>
        );
    };

    const cartBody = (
        <div className="flex max-h-[70vh] flex-col">
            <div className="no-scrollbar flex-1 space-y-2 overflow-auto">
                {cart.length === 0 && (
                    <div className="flex min-h-32 flex-col items-center justify-center text-center text-stone-400">
                        <Receipt className="h-10 w-10 text-stone-300" aria-hidden="true" strokeWidth={1.5} />
                        <div className="mt-2 text-sm font-medium">No items yet</div>
                    </div>
                )}
                {cart.map((l) => (
                    <div
                        key={l.key}
                        className={cn(
                            'flex items-center gap-3 rounded-xl p-2.5',
                            l.existing ? 'bg-stone-100/70' : 'bg-stone-50',
                        )}
                    >
                        <VegDot veg={l.is_veg} />
                        <div className="min-w-0 flex-1">
                            <div className="truncate text-sm font-semibold">
                                {l.name}
                                {l.existing && (
                                    <span className="ml-1.5 text-[9px] font-bold uppercase text-stone-400">
                                        ✓ sent
                                    </span>
                                )}
                            </div>
                            <div className="tnum text-xs text-stone-500">
                                {rupee(l.price)} × {l.qty}
                            </div>
                        </div>
                        {l.existing ? (
                            <span className="tnum text-sm font-bold text-stone-500">
                                {rupee(l.price * l.qty)}
                            </span>
                        ) : (
                            <div className="flex items-center gap-1.5">
                                <button
                                    type="button"
                                    onClick={() => setQty(l.key, -1)}
                                    aria-label={`Remove one ${l.name}`}
                                    className="flex h-9 w-9 items-center justify-center rounded-lg bg-surface text-stone-600 shadow-sm transition-transform hover:bg-stone-100 active:scale-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-1"
                                >
                                    <Minus className="h-4 w-4" aria-hidden="true" />
                                </button>
                                <span className="tnum w-5 text-center font-bold">{l.qty}</span>
                                <button
                                    type="button"
                                    onClick={() => setQty(l.key, 1)}
                                    aria-label={`Add one ${l.name}`}
                                    className="flex h-9 w-9 items-center justify-center rounded-lg bg-brand-500 text-white shadow-sm transition-transform hover:bg-brand-600 active:scale-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-1"
                                >
                                    <Plus className="h-4 w-4" aria-hidden="true" />
                                </button>
                            </div>
                        )}
                    </div>
                ))}
            </div>
            <div className="mt-3 flex items-center justify-between border-t border-line pt-3 text-sm text-stone-500">
                <span>
                    {count} {count === 1 ? 'item' : 'items'}
                </span>
                <span className="tnum">Approx. {rupee(totals.sub)}</span>
            </div>
        </div>
    );

    return (
        <div className="flex h-[100dvh] flex-col bg-warm text-ink">
            {/* Header — table context + change */}
            <header className="flex items-center justify-between border-b border-line bg-surface px-3 py-2.5 shadow-sm">
                <div className="flex min-w-0 items-center gap-2">
                    <button
                        type="button"
                        onClick={() => {
                            setTable(null);
                            setActive(null);
                            setCart([]);
                        }}
                        aria-label="Change table"
                        className="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-stone-100 text-stone-600 transition-transform hover:bg-stone-200 active:scale-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2"
                    >
                        <ArrowLeft className="h-5 w-5" aria-hidden="true" />
                    </button>
                    <div className="min-w-0">
                        <div className="font-display text-[11px] font-semibold uppercase tracking-widest text-stone-400">
                            Table
                        </div>
                        <h1 className="truncate text-lg font-extrabold leading-none">
                            {table.name}
                            {table.area ? (
                                <span className="text-sm font-semibold text-stone-400"> · {table.area}</span>
                            ) : null}
                        </h1>
                        {/* Always-visible current-bill summary — no need to open the review
                            sheet just to know what's already on this table. */}
                        <div className="mt-1 flex items-center gap-1.5">
                            {count > 0 ? (
                                <span className="tnum text-[11px] font-bold text-stone-500">
                                    {count} {count === 1 ? 'item' : 'items'} · {rupee(totals.sub)}
                                </span>
                            ) : (
                                <span className="text-[11px] font-medium text-stone-400">
                                    New bill — no items yet
                                </span>
                            )}
                            {(() => {
                                const s = status[table.id];
                                if (!s?.occupied) return null;
                                return (
                                    <span
                                        className={cn(
                                            'text-[10px] font-bold uppercase leading-none',
                                            s.ready ? 'text-sky-600' : 'text-brand-600',
                                        )}
                                    >
                                        ·{' '}
                                        {s.ready
                                            ? '✓ Ready in kitchen'
                                            : 'Preparing' +
                                              (s.occupied_since
                                                  ? ` · ${sinceLabel(s.occupied_since, now)}`
                                                  : '')}
                                    </span>
                                );
                            })()}
                        </div>
                    </div>
                </div>
                <div className="flex shrink-0 items-center gap-2">
                    {queue.length > 0 && <Pill tone="brand">{queue.length} to sync</Pill>}
                    <StatusPill online={online} />
                    <InstallButton />
                    <AppSwitcher />
                    <LogoutButton />
                </div>
            </header>
            <RejectedRounds
                rounds={rejected}
                onDismiss={(id) => setRejected((r) => r.filter((x) => x.id !== id))}
            />

            {/* Category rail */}
            <div className="no-scrollbar flex gap-2 overflow-x-auto border-b border-line bg-surface px-3 py-2.5">
                {menu.map((c) => (
                    <button
                        type="button"
                        key={c.id}
                        onClick={() => setActiveCat(c.id)}
                        aria-pressed={activeCat === c.id}
                        className={cn(
                            'shrink-0 rounded-full px-4 py-2 text-sm font-semibold transition active:scale-95 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2',
                            activeCat === c.id
                                ? 'bg-brand-500 text-white shadow-sm shadow-brand-500/25'
                                : 'bg-stone-100 text-stone-600 hover:bg-stone-200',
                        )}
                    >
                        {c.name}
                    </button>
                ))}
            </div>

            {/* Menu list — single column, thumb-friendly */}
            <main className="flex-1 overflow-auto p-3 pb-28">
                <div className="mx-auto grid max-w-2xl grid-cols-1 gap-2.5 sm:grid-cols-2">
                    {(cat?.menu_items || []).flatMap((item) =>
                        item.variations?.length
                            ? item.variations.map((v) => itemRow(item, v))
                            : [itemRow(item, null)],
                    )}
                    {menu.length === 0 && (
                        <div className="col-span-full flex min-h-40 flex-col items-center justify-center px-8 text-center text-stone-400">
                            <BookOpen
                                className="h-11 w-11 text-stone-300"
                                aria-hidden="true"
                                strokeWidth={1.5}
                            />
                            <div className="mt-2 text-sm font-medium">
                                {online ? 'Loading menu…' : 'No menu cached — go online'}
                            </div>
                        </div>
                    )}
                </div>
            </main>

            {/* Transient toast — success/queued/error feedback on the send action.
                z-[60]: sits above the Sheet (z-50) so it's still visible while the review-cart sheet is open. */}
            <Toast toast={toast} />

            {/* Sticky bottom action bar */}
            <div className="fixed inset-x-0 bottom-0 z-40 border-t border-line bg-surface p-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] shadow-[0_-4px_16px_-8px_rgba(0,0,0,0.12)]">
                <div className="mx-auto flex max-w-2xl gap-2">
                    {count > 0 && (
                        <button
                            type="button"
                            onClick={() => setCartOpen(true)}
                            aria-label={`Review order, ${count} ${count === 1 ? 'item' : 'items'}`}
                            className="flex h-14 shrink-0 items-center justify-center gap-2 rounded-xl bg-stone-100 px-4 font-semibold text-stone-700 transition-transform hover:bg-stone-200 active:scale-[.97] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2"
                        >
                            <Receipt className="h-5 w-5" aria-hidden="true" />
                            <span className="tnum flex h-6 min-w-6 items-center justify-center rounded-full bg-ink px-1.5 text-xs font-bold text-white">
                                {count}
                            </span>
                        </button>
                    )}
                    <Button
                        variant="primary"
                        size="lg"
                        className="flex-1"
                        onClick={send}
                        disabled={!newCount}
                    >
                        <ChefHat className="h-5 w-5" aria-hidden="true" />
                        {newCount ? `Send ${newCount} · ${rupee(newSub)}` : 'Add items to send'}
                    </Button>
                </div>
            </div>

            {/* Review cart sheet */}
            <Sheet open={cartOpen} onClose={() => setCartOpen(false)} title={`Order · ${table.name}`}>
                {cartBody}
                <div className="mt-4">
                    <Button
                        variant="primary"
                        size="lg"
                        className="w-full"
                        onClick={send}
                        disabled={!newCount}
                    >
                        <ChefHat className="h-5 w-5" aria-hidden="true" />
                        Send {newCount} to kitchen
                    </Button>
                </div>
            </Sheet>
        </div>
    );
}

// Stays until the waiter dismisses it: the guest is waiting for food the kitchen never got.
function RejectedRounds({ rounds, onDismiss }) {
    return rounds.map((r) => (
        <div
            key={r.id}
            role="alert"
            className="flex items-center gap-3 border-b border-red-200 bg-red-50 px-4 py-2.5 text-sm text-red-800"
        >
            <span className="min-w-0 flex-1">
                <b>{r.table}: not sent to the kitchen.</b> {r.items}. The bill may have been settled. Open the
                table and send it again if it is still wanted.
            </span>
            <button
                type="button"
                onClick={() => onDismiss(r.id)}
                className="shrink-0 p-2 font-bold underline"
            >
                Dismiss
            </button>
        </div>
    ));
}

function Header({ online, queue, subtitle }) {
    return (
        <header className="flex items-center justify-between border-b border-line bg-surface px-4 py-3 shadow-sm">
            <div className="flex items-center gap-2.5">
                <span className="brand-mark flex h-9 w-9 items-center justify-center rounded-xl text-white shadow-brand ring-1 ring-white/20">
                    <UtensilsCrossed className="h-5 w-5" aria-hidden="true" />
                </span>
                <div>
                    <h1 className="font-display text-lg font-bold leading-none tracking-tight">Captain</h1>
                    {subtitle && <div className="mt-1 text-xs font-medium text-stone-400">{subtitle}</div>}
                </div>
            </div>
            <div className="flex items-center gap-2">
                {queue.length > 0 && <Pill tone="brand">{queue.length} to sync</Pill>}
                <StatusPill online={online} />
                <InstallButton />
                <AppSwitcher />
                <LogoutButton />
            </div>
        </header>
    );
}

// Online/offline status with a matching lucide glyph — color alone shouldn't carry meaning.
function StatusPill({ online }) {
    const Icon = online ? Wifi : WifiOff;
    return (
        <Pill tone={online ? 'success' : 'danger'}>
            <span className="inline-flex items-center gap-1">
                <Icon className="h-3.5 w-3.5" aria-hidden="true" />
                {online ? 'Online' : 'Offline'}
            </span>
        </Pill>
    );
}

// Lightweight, auto-dismissing feedback for the send action — does not block
// or navigate the waiter away from the table they're on (unlike a modal),
// so a second round can be added immediately after a send.
function Toast({ toast }) {
    if (!toast) return null;
    const tones = {
        success: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
        brand: 'bg-brand-50 text-brand-700 ring-brand-200',
        danger: 'bg-red-50 text-red-600 ring-red-200',
    };
    const Icon = toast.tone === 'success' ? CheckCircle2 : toast.tone === 'brand' ? Inbox : null;
    return (
        <div
            role="status"
            className={cn(
                'animate-pop fixed inset-x-3 bottom-20 z-[60] mx-auto flex max-w-2xl items-center justify-center gap-1.5 rounded-xl px-3 py-2.5 text-center text-sm font-semibold shadow-md ring-1',
                tones[toast.tone],
            )}
        >
            {Icon && <Icon className="h-4 w-4 shrink-0" aria-hidden="true" />}
            {toast.text}
        </div>
    );
}

initPwaInstall();
createRoot(document.getElementById('captain')).render(<App />);
