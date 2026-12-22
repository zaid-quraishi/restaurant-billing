import { Armchair, CheckCircle2, ChefHat, Table2, UtensilsCrossed, WifiOff } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { initPwaInstall } from '../pwa';
import { AppSwitcher, cn, InstallButton, LogoutButton, Pill, rupee } from '../ui';

const POLL_MS = 5000;
const ROLE = document.querySelector('meta[name=user-role]')?.content || '';

// Where a tap on a table should send this user. Waiters don't have POS
// access (role:cashier only) — sending them to /pos would just bounce them
// straight back via the role gate, which reads as a dead/broken tap. Route
// them to the captain screen instead, table pre-selected via ?table=.
function tableHref(table) {
    if (ROLE === 'waiter') return `/captain?table=${table.id}`;
    return table.occupied && table.order_id ? `/pos?bill=${table.order_id}` : `/pos?table=${table.id}`;
}

// "12m" / "1h 05m" since the table's bill was opened.
const sinceLabel = (iso, now) => {
    if (!iso) return null;
    const m = Math.max(0, Math.floor((now - new Date(iso).getTime()) / 60000));
    if (m < 60) return `${m}m`;
    return `${Math.floor(m / 60)}h ${String(m % 60).padStart(2, '0')}m`;
};

function TableCard({ table, flash, now, onTap }) {
    const occupied = !!table.occupied;
    const ready = occupied && !!table.ready;
    const multiBill = occupied && (table.open_bills || 1) > 1;
    const since = occupied ? sinceLabel(table.occupied_since, now) : null;
    return (
        <button
            type="button"
            onClick={onTap}
            className={cn(
                'animate-pop lift group relative flex min-h-[92px] aspect-[4/3] flex-col justify-between rounded-2xl border p-3 text-left transition active:scale-[.97]',
                ready
                    ? 'border-sky-300 bg-sky-50 shadow-card ring-1 ring-sky-300 hover:border-sky-400'
                    : occupied
                      ? 'border-brand-200 bg-brand-50 shadow-card hover:border-brand-300'
                      : 'border-line bg-surface shadow-card hover:border-stone-300',
                flash && 'ring-2 ring-brand-400 ring-offset-2 ring-offset-cream',
            )}
        >
            <div className="flex items-start justify-between gap-1">
                <span className="flex items-center gap-1.5 text-[15px] font-bold leading-tight text-ink">
                    {occupied ? (
                        <Armchair aria-hidden="true" className="h-4 w-4 shrink-0 text-brand-500" />
                    ) : (
                        <Table2 aria-hidden="true" className="h-4 w-4 shrink-0 text-stone-400" />
                    )}
                    {table.name}
                </span>
                <span
                    className={cn(
                        'mt-0.5 h-2.5 w-2.5 shrink-0 rounded-full',
                        // "Ready" gets its own colour, so a table that needs pickup
                        // never looks like an empty one.
                        ready ? 'bg-sky-500' : occupied ? 'bg-brand-500' : 'bg-emerald-500',
                    )}
                />
            </div>
            {ready ? (
                <div>
                    <span className="inline-flex items-center gap-1 rounded-full bg-sky-500 px-1.5 py-0.5 text-[10px] font-bold uppercase leading-none text-white">
                        <ChefHat aria-hidden="true" className="h-3 w-3" />
                        Ready
                    </span>
                    {multiBill && (
                        <span className="ml-1 inline-flex items-center rounded-full bg-ink px-1.5 py-0.5 text-[10px] font-bold uppercase leading-none text-white">
                            {table.open_bills} bills
                        </span>
                    )}
                    <div className="tnum mt-1 text-lg font-extrabold text-ink">
                        {rupee(table.order_total)}
                    </div>
                </div>
            ) : occupied ? (
                <div>
                    <div className="flex items-center justify-between gap-1">
                        <span className="text-[11px] font-semibold uppercase tracking-wide text-brand-600">
                            Running
                        </span>
                        <span className="flex shrink-0 items-center gap-1">
                            {multiBill && (
                                <span className="tnum rounded bg-ink px-1.5 py-0.5 text-[10px] font-bold text-white">
                                    {table.open_bills} bills
                                </span>
                            )}
                            {since && (
                                <span className="tnum rounded bg-brand-100 px-1.5 py-0.5 text-[10px] font-bold text-brand-700">
                                    {since}
                                </span>
                            )}
                        </span>
                    </div>
                    <div className="tnum text-lg font-extrabold text-ink">{rupee(table.order_total)}</div>
                </div>
            ) : (
                <div className="text-[13px] font-semibold text-emerald-600">Free</div>
            )}
        </button>
    );
}

function App() {
    const [tables, setTables] = useState([]);
    const [online, setOnline] = useState(navigator.onLine);
    const [loaded, setLoaded] = useState(false);
    const [flashId, setFlashId] = useState(null);
    const [now, setNow] = useState(Date.now());
    const flashTimer = useRef(null);

    useEffect(() => {
        const t = setInterval(() => setNow(Date.now()), 30000); // recolour table timers
        return () => clearInterval(t);
    }, []);

    useEffect(() => {
        let cancelled = false;
        const load = () =>
            fetch('/api/floor', { headers: { Accept: 'application/json' } })
                .then((r) => {
                    // Expired session (419/401): don't parse the redirect/error body as
                    // table data — that's how a stale bill becomes a false "no tables".
                    if (r.status === 401 || r.status === 419) {
                        window.location.href = '/login';
                        return null;
                    }
                    if (!r.ok) throw new Error('bad status');
                    return r.json();
                })
                .then((d) => {
                    if (cancelled || d === null) return;
                    setTables(Array.isArray(d) ? d : []);
                    setOnline(true);
                    setLoaded(true);
                })
                .catch(() => {
                    if (!cancelled) setOnline(false);
                });
        load();
        const id = setInterval(load, POLL_MS);
        return () => {
            cancelled = true;
            clearInterval(id);
        };
    }, []);

    useEffect(() => () => clearTimeout(flashTimer.current), []);

    const tap = (id) => {
        setFlashId(id);
        clearTimeout(flashTimer.current);
        flashTimer.current = setTimeout(() => setFlashId(null), 900);
    };

    const groups = useMemo(() => {
        const m = new Map();
        for (const t of tables) {
            const area = t.area || 'Other';
            if (!m.has(area)) m.set(area, []);
            m.get(area).push(t);
        }
        return [...m.entries()];
    }, [tables]);

    const free = tables.filter((t) => !t.occupied).length;
    const occupied = tables.length - free;
    const ready = tables.filter((t) => t.ready).length;

    // Tap a table: waiters go to the captain screen (they have no POS access
    // and would otherwise just bounce off the role gate); cashiers/owner go
    // straight into the bill on POS, or a fresh table there.
    const openTable = (t) => {
        tap(t.id);
        window.location.href = tableHref(t);
    };

    return (
        <div className="flex h-[100dvh] flex-col bg-warm text-ink">
            {/* Header */}
            <header className="z-20 flex items-center justify-between border-b border-line bg-surface px-4 py-3 shadow-soft">
                <div className="flex items-center gap-2.5">
                    <span className="brand-mark flex h-9 w-9 items-center justify-center rounded-xl text-white shadow-brand ring-1 ring-white/20">
                        <UtensilsCrossed aria-hidden="true" className="h-5 w-5" />
                    </span>
                    <h1 className="font-display text-xl font-bold tracking-tight">Floor</h1>
                </div>
                <div className="flex items-center gap-2">
                    <Pill tone="success">{free} free</Pill>
                    <Pill tone="brand">{occupied} busy</Pill>
                    <InstallButton />
                    <AppSwitcher />
                    <LogoutButton />
                    {!online && (
                        <Pill tone="danger">
                            <span className="flex items-center gap-1">
                                <WifiOff aria-hidden="true" className="h-3.5 w-3.5" />
                                Offline
                            </span>
                        </Pill>
                    )}
                </div>
            </header>

            {ready > 0 && (
                <div className="flex items-center justify-center gap-2 bg-sky-500 px-4 py-2 text-sm font-bold text-white">
                    <CheckCircle2 className="h-4 w-4" aria-hidden="true" />
                    {ready} {ready === 1 ? 'order' : 'orders'} ready to serve
                </div>
            )}

            {/* Body */}
            <main className="flex-1 overflow-auto p-4">
                {!loaded ? (
                    <div className="flex h-full items-center justify-center text-sm font-medium text-stone-400">
                        Loading floor…
                    </div>
                ) : tables.length === 0 ? (
                    <div className="flex h-full flex-col items-center justify-center text-center text-stone-400">
                        <Table2 aria-hidden="true" className="h-12 w-12 text-stone-300" />
                        <div className="mt-3 font-display text-lg font-bold text-stone-500">
                            No tables set up
                        </div>
                        <div className="mt-1 text-sm text-stone-400">
                            Add tables in settings to see them on the floor.
                        </div>
                    </div>
                ) : (
                    <div className="mx-auto max-w-6xl space-y-6">
                        {groups.map(([area, list]) => (
                            <section key={area}>
                                <div className="mb-2.5 flex items-center gap-2">
                                    <h2 className="font-display text-sm font-bold uppercase tracking-wide text-stone-500">
                                        {area}
                                    </h2>
                                    <span className="tnum text-xs font-medium text-stone-400">
                                        {list.length}
                                    </span>
                                </div>
                                <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 md:grid-cols-4 xl:grid-cols-6">
                                    {list.map((t) => (
                                        <TableCard
                                            key={t.id}
                                            table={t}
                                            flash={flashId === t.id}
                                            now={now}
                                            onTap={() => openTable(t)}
                                        />
                                    ))}
                                </div>
                            </section>
                        ))}
                    </div>
                )}
            </main>

            {/* Legend */}
            <footer className="border-t border-line bg-surface px-4 py-3">
                <div className="mx-auto flex max-w-6xl items-center gap-5 text-xs font-semibold text-stone-500">
                    <span className="flex items-center gap-1.5">
                        <Table2 aria-hidden="true" className="h-4 w-4 text-emerald-500" /> Free
                    </span>
                    <span className="flex items-center gap-1.5">
                        <Armchair aria-hidden="true" className="h-4 w-4 text-brand-500" /> Occupied
                    </span>
                    <span className="flex items-center gap-1.5">
                        <ChefHat aria-hidden="true" className="h-4 w-4 text-sky-500" /> Ready to serve
                    </span>
                    <span className="ml-auto hidden sm:inline text-stone-400">Live · refreshes every 5s</span>
                </div>
            </footer>
        </div>
    );
}

initPwaInstall();
createRoot(document.getElementById('floor')).render(<App />);
