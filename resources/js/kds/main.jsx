import { AlertTriangle, Check, ChefHat, Loader2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { initPwaInstall } from '../pwa';
import { AppSwitcher, Button, cn, InstallButton, LogoutButton, Pill } from '../ui';

const csrf = document.querySelector('meta[name=csrf-token]')?.content || '';
const STATION_KEY = 'kds:station';

// Minutes since the order was placed. `now` is passed in so cards recolor on the 1s tick.
const minsSince = (iso, now) => Math.max(0, Math.floor((now - new Date(iso).getTime()) / 60000));
const elapsedLabel = (iso, now) => {
    const m = minsSince(iso, now);
    return m < 1 ? 'just now' : `${m} min`;
};
// Age escalates the badge colour: fresh -> getting old -> late.
const ageClasses = (iso, now) => {
    const m = minsSince(iso, now);
    if (m >= 10) return 'bg-red-500 text-white animate-pulse'; // late — demand attention
    if (m >= 5) return 'bg-amber-400 text-stone-900'; // getting old
    return 'bg-emerald-500 text-white'; // fresh
};

const clock = (now) =>
    new Date(now).toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit', hour12: true });

// "Table 4" for dine-in, "Takeaway" otherwise — plain-language, not the raw enum.
const ticketLabel = (o) =>
    o.table ? `Table ${o.table.name}` : o.type === 'takeaway' ? 'Takeaway' : o.type.replace('_', ' ');

// Online-order context chip: "Online · Pickup 7:30 pm" / "Online · ASAP".
const onlineTag = (o) => {
    if (o.channel !== 'online') return null;
    if (!o.pickup_at) return 'Online · ASAP';
    const t = new Date(o.pickup_at);
    return Number.isNaN(t.getTime())
        ? 'Online'
        : 'Online · Pickup ' +
              t.toLocaleTimeString('en-IN', { hour: 'numeric', minute: '2-digit', hour12: true });
};

// Group a card's items by station so a multi-station ticket reads clearly
// under "All" — single-station views stay a flat list.
function groupByStation(items) {
    const groups = new Map();
    for (const i of items) {
        const st = i.station || 'Kitchen';
        if (!groups.has(st)) groups.set(st, []);
        groups.get(st).push(i);
    }
    return Array.from(groups.entries()).sort((a, b) => a[0].localeCompare(b[0]));
}

const pendingKey = (orderId, station) => `${orderId}:${station || 'ALL'}`;

function App() {
    const [orders, setOrders] = useState([]);
    const [now, setNow] = useState(Date.now());
    const [station, setStation] = useState(() => {
        try {
            return localStorage.getItem(STATION_KEY) || 'All';
        } catch {
            return 'All';
        }
    });
    const [phase, setPhase] = useState('loading'); // loading | ready | error
    const [offline, setOffline] = useState(false); // a background poll failed after we already had data
    const [pendingReady, setPendingReady] = useState({}); // key -> { orderId, station, label } — optimistic "ready" awaiting undo/commit
    const [errors, setErrors] = useState([]); // surfaced ready-post failures

    // In-flight guard against a double-tap firing two POSTs for the same
    // order/station before the first resolves — plain object, not state, since it
    // never needs to trigger a render on its own.
    const inflight = useRef({});
    // Ready is posted immediately (no grace window — never mark uncooked food
    // ready by leaving a stale timer to fire after the screen's moved on). This
    // guard just stops state updates from an in-flight request that resolves
    // after the component has unmounted (screen navigated away, tab closed).
    const mounted = useRef(true);
    useEffect(
        () => () => {
            mounted.current = false;
        },
        [],
    );
    // KOT ids, not order ids — a re-fired round is a NEW kot on an order the
    // kitchen has already seen, so keying off order id alone
    // would never chime for it. Every kot id (first round or a later re-fire) is new
    // exactly once, so this one check covers both a brand-new ticket and a
    // re-fire on an existing one.
    const seenKotIds = useRef(null); // null until first successful load
    const audioCtx = useRef(null);
    const errId = useRef(0);

    const load = () =>
        fetch('/api/kds', { headers: { Accept: 'application/json' } })
            .then((r) => {
                // Expired session: don't parse the login/error page as ticket data —
                // send the kitchen screen back to log in instead.
                if (r.status === 401 || r.status === 419) {
                    window.location.href = '/login';
                    return null;
                }
                if (!r.ok) throw new Error('bad status');
                return r.json();
            })
            .then((data) => {
                if (data === null) return;
                const kotIds = new Set(data.flatMap((o) => o.items.map((i) => i.kot_id).filter(Boolean)));
                if (seenKotIds.current && [...kotIds].some((id) => !seenKotIds.current.has(id))) chime();
                seenKotIds.current = kotIds;
                setOrders(data);
                setPhase('ready');
                setOffline(false);
            })
            .catch(() => {
                setOffline(true);
                setPhase((p) => (p === 'loading' ? 'error' : p));
            });

    useEffect(() => {
        load();
        const poll = setInterval(load, 3000); // poll — good enough for a kitchen screen
        const tick = setInterval(() => setNow(Date.now()), 1000); // clock + elapsed recolour
        return () => {
            clearInterval(poll);
            clearInterval(tick);
        };
    }, []);

    useEffect(() => {
        try {
            localStorage.setItem(STATION_KEY, station);
        } catch {
            /* ignore */
        }
    }, [station]);

    // Unlock Web Audio on the first tap/keypress (autoplay policy) so the new-order
    // chime can actually play once one shows up.
    useEffect(() => {
        const unlock = () => {
            if (audioCtx.current) return;
            try {
                const Ctx = window.AudioContext || window.webkitAudioContext;
                if (Ctx) audioCtx.current = new Ctx();
            } catch {
                /* ignore */
            }
        };
        document.addEventListener('pointerdown', unlock, { once: true });
        document.addEventListener('keydown', unlock, { once: true });
        return () => {
            document.removeEventListener('pointerdown', unlock);
            document.removeEventListener('keydown', unlock);
        };
    }, []);

    function chime() {
        const ctx = audioCtx.current;
        if (!ctx) return;
        try {
            if (ctx.state === 'suspended') ctx.resume();
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.type = 'sine';
            osc.frequency.value = 880;
            gain.gain.setValueAtTime(0.0001, ctx.currentTime);
            gain.gain.exponentialRampToValueAtTime(0.25, ctx.currentTime + 0.02);
            gain.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + 0.4);
            osc.connect(gain).connect(ctx.destination);
            osc.start();
            osc.stop(ctx.currentTime + 0.45);
        } catch {
            /* ignore */
        }
    }

    function pushError(msg) {
        const id = ++errId.current;
        setErrors((e) => [...e, { id, msg }]);
        setTimeout(() => setErrors((e) => e.filter((x) => x.id !== id)), 6000);
    }

    const shownKotIds = (orderId) => [
        ...new Set(
            orders
                .find((o) => o.id === orderId)
                .items.map((i) => i.kot_id)
                .filter(Boolean),
        ),
    ];

    // Tap "Ready" -> posts immediately. No Undo grace window: a mis-tap here means
    // uncooked food gets marked ready and served, which is worse than an occasional
    // "oops, re-fire it" — so the ticket optimistically hides right away, and a
    // failed POST rolls the hide back rather than leaving it silently lost.
    async function markReady(order) {
        const st = station !== 'All' ? station : null;
        const key = pendingKey(order.id, st);
        if (inflight.current[key]) return; // already in flight — ignore double-tap
        inflight.current[key] = true;
        const label = (st ? `${st} · ` : '') + ticketLabel(order);
        setPendingReady((p) => ({ ...p, [key]: { orderId: order.id, station: st, label } }));
        try {
            const res = await fetch(`/api/orders/${order.id}/ready`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                    Accept: 'application/json',
                },
                // Every ticket this screen has shown for the order: the server refuses if a round
                // has arrived since.
                body: JSON.stringify({ station: st, kot_ids: shownKotIds(order.id) }),
            });
            // A 419/401 here means every retap fails the same way — that's a dead end,
            // not a "try again" error. Send the kitchen screen to log back in.
            if (res.status === 401 || res.status === 419) {
                window.location.href = '/login';
                return;
            }
            if (res.status === 409) {
                await load();
                throw new Error(`New items just arrived for ${label} — check the ticket`);
            }
            if (!res.ok) throw new Error(`Couldn't mark ${label} ready — try again`);
            if (mounted.current) {
                await load();
                setPendingReady((p) => {
                    const n = { ...p };
                    delete n[key];
                    return n;
                });
            }
        } catch (e) {
            // Roll the optimistic hide back — surface it instead of swallowing,
            // so nothing gets silently lost off the board.
            if (mounted.current) {
                setPendingReady((p) => {
                    const n = { ...p };
                    delete n[key];
                    return n;
                });
                pushError(e instanceof TypeError ? `Couldn't mark ${label} ready — try again` : e.message);
            }
        } finally {
            delete inflight.current[key];
        }
    }

    const stations = [
        'All',
        ...Array.from(new Set(orders.flatMap((o) => o.items.map((i) => i.station || 'Kitchen')))).sort(),
    ];
    const visible = orders
        .map((o) => {
            const done = o.ready_stations || [];
            const wholeOrderPending = !!pendingReady[pendingKey(o.id, null)];
            const items = wholeOrderPending
                ? []
                : (station === 'All' ? o.items : o.items.filter((i) => (i.station || 'Kitchen') === station))
                      .filter((i) => !done.includes(i.station || 'Kitchen'))
                      .filter((i) => !pendingReady[pendingKey(o.id, i.station || 'Kitchen')]);
            // A re-fire clears ready_stations, so an earlier round's still-cooking
            // items and a brand-new round both land in `items` with nothing to
            // tell them apart. Flag the latest kot seq as "NEW" — but only when
            // more than one round is actually mixed in here, so a ticket's normal
            // first (only) round doesn't get a redundant badge on every line.
            const seqs = items.map((i) => i.kot?.seq).filter((s) => s != null);
            const latestSeq = seqs.length ? Math.max(...seqs) : null;
            const multiRound = new Set(seqs).size > 1;
            return { ...o, items, latestSeq, multiRound };
        })
        .filter((o) => o.items.length);

    return (
        <div className="flex h-[100dvh] flex-col bg-stone-950 text-white">
            {/* Header */}
            <header className="flex shrink-0 items-center justify-between border-b border-white/10 bg-stone-900 px-4 py-3 sm:px-6">
                <div className="flex items-center gap-3">
                    <span className="brand-mark font-display flex h-9 w-9 items-center justify-center rounded-lg text-xl font-bold text-white shadow-brand ring-1 ring-white/20">
                        K
                    </span>
                    <h1 className="font-display text-2xl font-bold tracking-tight text-white sm:text-3xl">
                        Kitchen
                    </h1>
                    <Pill tone={visible.length ? 'brand' : 'neutral'}>{visible.length} active</Pill>
                </div>
                <div className="flex items-center gap-3">
                    {stations.length > 2 && (
                        <div className="no-scrollbar hidden max-w-[50vw] gap-1 overflow-x-auto sm:flex">
                            {stations.map((s) => (
                                <button
                                    type="button"
                                    key={s}
                                    onClick={() => setStation(s)}
                                    className={cn(
                                        'shrink-0 rounded-lg px-2.5 py-1 text-xs font-bold transition duration-200',
                                        station === s
                                            ? 'bg-brand-500 text-white shadow-brand'
                                            : 'bg-white/10 text-stone-300 hover:bg-white/20',
                                    )}
                                >
                                    {s}
                                </button>
                            ))}
                        </div>
                    )}
                    <div className="tnum text-lg font-bold tabular-nums text-stone-300 sm:text-xl">
                        {clock(now)}
                    </div>
                    <InstallButton dark />
                    <AppSwitcher dark />
                    <LogoutButton dark />
                </div>
            </header>

            {/* Station filter — phones (header row is sm+) */}
            {stations.length > 2 && (
                <div className="no-scrollbar flex shrink-0 gap-1.5 overflow-x-auto border-b border-white/10 bg-stone-900 px-3 py-2 sm:hidden">
                    {stations.map((s) => (
                        <button
                            type="button"
                            key={s}
                            onClick={() => setStation(s)}
                            className={cn(
                                'shrink-0 rounded-lg px-3 py-1.5 text-sm font-bold transition',
                                station === s
                                    ? 'bg-brand-500 text-white shadow-brand'
                                    : 'bg-white/10 text-stone-300',
                            )}
                        >
                            {s}
                        </button>
                    ))}
                </div>
            )}

            {/* Filtered indicator — so a station filter can't silently hide orders */}
            {station !== 'All' && (
                <div className="flex shrink-0 items-center justify-center gap-2 bg-brand-500/15 px-4 py-1.5 text-sm font-semibold text-brand-200">
                    Showing {station} only
                    <button
                        type="button"
                        onClick={() => setStation('All')}
                        className="rounded-md bg-brand-500 px-2 py-0.5 text-xs font-bold text-white"
                    >
                        Show all {orders.length}
                    </button>
                </div>
            )}

            {/* Connection lost — data already on screen stays put, this is advisory only */}
            {offline && phase === 'ready' && (
                <div className="flex shrink-0 items-center justify-center gap-2 bg-red-600/90 px-4 py-1.5 text-sm font-semibold text-white">
                    Connection lost — retrying…
                </div>
            )}

            {/* Board */}
            <main className="flex min-h-0 flex-1 flex-col">
                {phase === 'loading' ? (
                    <div className="flex flex-1 flex-col items-center justify-center gap-3 text-stone-400">
                        <Loader2 className="h-10 w-10 animate-spin text-brand-400" aria-hidden="true" />
                        <div className="text-lg font-semibold">Loading tickets…</div>
                    </div>
                ) : phase === 'error' ? (
                    <div className="flex flex-1 flex-col items-center justify-center gap-3 px-6 text-center">
                        <AlertTriangle className="h-14 w-14 text-red-500" aria-hidden="true" />
                        <div className="font-display text-xl font-bold text-stone-200">
                            Can't reach the kitchen feed
                        </div>
                        <div className="text-sm text-stone-500">Check the connection, then try again.</div>
                        <button
                            type="button"
                            onClick={load}
                            className="mt-2 rounded-lg bg-brand-500 px-5 py-2.5 text-sm font-bold text-white shadow-brand active:scale-95"
                        >
                            Retry
                        </button>
                    </div>
                ) : visible.length === 0 ? (
                    <div className="flex flex-1 flex-col items-center justify-center text-center text-stone-500">
                        <ChefHat className="h-16 w-16 text-stone-700" aria-hidden="true" />
                        {orders.length > 0 && station !== 'All' ? (
                            <>
                                <div className="font-display mt-4 text-xl font-bold text-stone-300">
                                    No {station} orders
                                </div>
                                <div className="mt-1 text-sm text-stone-400">
                                    {orders.length} order{orders.length === 1 ? '' : 's'} waiting in other
                                    stations
                                </div>
                                <button
                                    type="button"
                                    onClick={() => setStation('All')}
                                    className="mt-4 rounded-lg bg-brand-500 px-4 py-2 text-sm font-bold text-white shadow-brand active:scale-95"
                                >
                                    Show all orders
                                </button>
                            </>
                        ) : (
                            <>
                                <div className="font-display mt-4 text-xl font-bold text-stone-300">
                                    All caught up
                                </div>
                                <div className="mt-1 text-sm text-stone-500">No pending orders</div>
                            </>
                        )}
                    </div>
                ) : (
                    <div className="grid flex-1 auto-rows-min grid-cols-1 gap-3 overflow-auto p-3 sm:grid-cols-2 sm:gap-4 sm:p-4 lg:grid-cols-3 xl:grid-cols-4">
                        {visible.map((o) => {
                            const groups = groupByStation(o.items);
                            const showStationHeads = station === 'All' && groups.length > 1;
                            const tag = onlineTag(o);
                            return (
                                <div
                                    key={o.id}
                                    className="animate-pop flex flex-col overflow-hidden rounded-2xl bg-stone-800/95 shadow-[0_10px_30px_-10px_rgb(0_0_0/0.6)] ring-1 ring-white/10"
                                >
                                    {/* Card head: order # + destination + elapsed */}
                                    <div className="flex items-start justify-between gap-2 border-b border-white/10 px-4 pb-3 pt-3.5">
                                        <div className="min-w-0">
                                            <div className="text-3xl font-black leading-none tnum">
                                                #{o.id}
                                            </div>
                                            <div className="mt-1.5 flex flex-wrap items-center gap-1.5">
                                                <span className="truncate text-lg font-bold text-brand-300">
                                                    {ticketLabel(o)}
                                                </span>
                                                {tag && (
                                                    <span className="shrink-0 rounded-md bg-sky-500/20 px-2 py-0.5 text-xs font-extrabold uppercase tracking-wide text-sky-300 ring-1 ring-sky-400/30">
                                                        {tag}
                                                    </span>
                                                )}
                                            </div>
                                        </div>
                                        <span
                                            className={cn(
                                                'tnum shrink-0 rounded-lg px-2.5 py-1 text-sm font-extrabold',
                                                ageClasses(o.created_at, now),
                                            )}
                                        >
                                            {elapsedLabel(o.created_at, now)}
                                        </span>
                                    </div>

                                    {/* Kitchen note (allergy, spice level, etc.) — flagged, not buried */}
                                    {o.notes && (
                                        <div className="mx-4 mt-3 flex items-start gap-1.5 rounded-lg bg-amber-400/15 px-3 py-2 text-sm font-bold text-amber-200 ring-1 ring-amber-400/30">
                                            <AlertTriangle
                                                className="mt-0.5 h-4 w-4 shrink-0"
                                                aria-hidden="true"
                                            />
                                            <span>{o.notes}</span>
                                        </div>
                                    )}

                                    {/* Items — large & high-contrast for across-the-room reading, grouped by station under "All" */}
                                    <div className="flex-1 py-1">
                                        {groups.map(([st, its]) => (
                                            <div key={st}>
                                                {showStationHeads && (
                                                    <div className="px-4 pt-2 text-xs font-extrabold uppercase tracking-wider text-brand-400/80">
                                                        {st}
                                                    </div>
                                                )}
                                                <ul className="space-y-2 px-4 py-2">
                                                    {its.map((i) => (
                                                        <li
                                                            key={i.id}
                                                            className="flex items-baseline gap-2.5 leading-tight"
                                                        >
                                                            <span className="tnum shrink-0 text-xl font-black text-brand-400">
                                                                {i.qty}×
                                                            </span>
                                                            <span className="text-xl font-semibold text-white">
                                                                {i.name}
                                                            </span>
                                                            {/* Only shown when this order actually mixes rounds — a re-fire
                                                            clears ready_stations, so an earlier round's still-cooking
                                                            lines and a fresh round otherwise look identical. */}
                                                            {o.multiRound && i.kot?.seq === o.latestSeq && (
                                                                <span className="ml-auto shrink-0 animate-pulse self-center rounded bg-amber-400 px-1.5 py-0.5 text-[11px] font-black uppercase text-stone-900">
                                                                    New
                                                                </span>
                                                            )}
                                                            {i.kot?.course && (
                                                                <span
                                                                    className={cn(
                                                                        'shrink-0 self-center rounded bg-white/10 px-1.5 py-0.5 text-[11px] font-bold uppercase text-brand-300',
                                                                        !(
                                                                            o.multiRound &&
                                                                            i.kot?.seq === o.latestSeq
                                                                        ) && 'ml-auto',
                                                                    )}
                                                                >
                                                                    {i.kot.course}
                                                                </span>
                                                            )}
                                                        </li>
                                                    ))}
                                                </ul>
                                            </div>
                                        ))}
                                    </div>

                                    {/* Ready — under the "All" filter this taps every station on the
                                    ticket at once (markReady sends no station), so the label says
                                    so instead of reading like a single-station "Ready". */}
                                    <div className="p-3 pt-2">
                                        <Button
                                            variant="success"
                                            size="lg"
                                            className="w-full text-base"
                                            onClick={() => markReady(o)}
                                        >
                                            <Check className="h-5 w-5" aria-hidden="true" />
                                            {station === 'All' && groups.length > 1
                                                ? 'Ready — all stations'
                                                : 'Ready'}
                                        </Button>
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                )}
            </main>

            {/* Error toasts */}
            <div
                className="pointer-events-none fixed inset-x-0 bottom-4 z-[60] flex flex-col items-center gap-2 px-4"
                aria-live="polite"
            >
                {errors.map((e) => (
                    <div
                        key={e.id}
                        className="pointer-events-auto flex items-center gap-2 rounded-xl bg-red-600 px-4 py-3 text-sm font-semibold text-white shadow-float"
                    >
                        <AlertTriangle className="h-4 w-4 shrink-0" aria-hidden="true" />
                        {e.msg}
                    </div>
                ))}
            </div>
        </div>
    );
}

initPwaInstall();
createRoot(document.getElementById('kds')).render(<App />);
