import {
    ArrowRight,
    ArrowRightLeft,
    Ban,
    Banknote,
    Bike,
    CheckCircle2,
    ChefHat,
    Clock,
    Combine,
    CreditCard,
    ExternalLink,
    History,
    LayoutGrid,
    LogOut,
    Menu as MenuIcon,
    Minus,
    Percent,
    Plus,
    Printer,
    Receipt,
    RefreshCw,
    ScanLine,
    Search,
    ShoppingBag,
    Smartphone,
    Split,
    Table2,
    User,
    Utensils,
    X,
} from 'lucide-react';
import QRCode from 'qrcode';
import { useEffect, useMemo, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { initPwaInstall } from '../pwa';
import { AppSwitcher, Button, cn, InstallButton, LogoImg, rupee, Sheet } from '../ui';

const csrf = document.querySelector('meta[name=csrf-token]')?.content || '';
const UPI_ID = document.querySelector('meta[name=upi-id]')?.content || '';
const UPI_NAME = document.querySelector('meta[name=upi-name]')?.content || 'Merchant';
const RESTAURANT_NAME = document.querySelector('meta[name=restaurant-name]')?.content || 'Our Kitchen';
const RESTAURANT_LOGO = document.querySelector('meta[name=restaurant-logo]')?.content || '';
const uid = () => (crypto.randomUUID ? crypto.randomUUID() : String(Date.now()) + Math.random());
const upiUri = (a, n) =>
    'upi://pay?' +
    [
        `pa=${encodeURIComponent(UPI_ID)}`,
        `pn=${encodeURIComponent(UPI_NAME)}`,
        `am=${Number(a).toFixed(2)}`,
        'cu=INR',
        `tn=${encodeURIComponent(n)}`,
    ].join('&');
const loadJSON = (k, d) => {
    try {
        return JSON.parse(localStorage.getItem(k)) ?? d;
    } catch {
        return d;
    }
};
const saveJSON = (k, v) => localStorage.setItem(k, JSON.stringify(v));

// Carries the HTTP status + parsed server body so callers can show a real message
// instead of a generic failure (422 validation, 403 role, 429 throttle, 401/419 session).
class ApiError extends Error {
    constructor(status, data) {
        super(data?.message || `Request failed (${status})`);
        this.status = status;
        this.data = data;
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
        throw new ApiError(0, { message: 'No connection — check your network and try again' });
    }
    const ct = res.headers.get('content-type') || '';
    let data = null;
    if (ct.includes('application/json')) {
        try {
            data = await res.json();
        } catch {
            /* empty/invalid body */
        }
    }
    if (!res.ok) throw new ApiError(res.status, data);
    return data;
}

// One clear line for the cashier — no silent failures, no false "success".
function apiMessage(e) {
    if (!(e instanceof ApiError)) return 'Something went wrong — try again';
    if (e.status === 0) return e.data.message;
    if (e.status === 429) return 'Too many requests, wait a moment';
    if (e.status === 403) return "That's not allowed for your role";
    if (e.status === 422 && e.data?.errors) {
        const first = Object.values(e.data.errors)[0];
        if (Array.isArray(first) && first[0]) return first[0];
    }
    if (e.data?.message) return e.data.message;
    return `Something went wrong (${e.status})`;
}
const lineItems = (c) =>
    c.map((l) => ({ menu_item_id: l.menu_item_id, item_variation_id: l.item_variation_id, qty: l.qty }));
// Mirrors PHP's round(,2) (and shop/main.jsx's round2) — banker's-rounding-free,
// half-up-at-cent precision so the client's arithmetic can match the server's.
const round2 = (n) => Math.round((n + Number.EPSILON) * 100) / 100;
// Mirrors OrderController::recompute(). GST is rounded per line and then summed, and a
// discount reduces the taxable value (CGST Act Sec 15(3)(a)). Any other order of rounding
// drifts a few paise from the stored total, the receipt and the UPI QR amount.
const billTotals = (cartArr, rawDiscount = 0) => {
    // A missing rate or price must never poison the total to NaN: rupee() would print it
    // as a wrong ₹0.00.
    const lines = cartArr.map((l) => ({
        amount: round2((Number(l.price) || 0) * l.qty),
        rate: Number(l.gst_rate) || 0,
    }));
    const sub = round2(lines.reduce((sum, l) => sum + l.amount, 0));
    // The stored discount can exceed the bill after a line is removed; it counts for the
    // goods value at most.
    const discount = Math.min(Number(rawDiscount) || 0, sub);
    const ratio = sub > 0 ? (sub - discount) / sub : 0;
    const tax = round2(lines.reduce((sum, l) => sum + round2((l.amount * ratio * l.rate) / 100), 0));
    return { sub, discount, tax, total: round2(sub - discount + tax) };
};
// Map an order's server items into the cart-line shape used everywhere else.
const mapExistingItems = (o) =>
    o.items.map((it) => ({
        key: `e:${it.id}`,
        menu_item_id: it.menu_item_id,
        item_variation_id: it.item_variation_id,
        name: it.name,
        is_veg: true,
        price: Number(it.unit_price) || 0,
        gst_rate: Number(it.gst_rate) || 0,
        qty: it.qty,
        existing: true,
    }));

const TYPES = [
    { k: 'dine_in', label: 'Dine In', Icon: Utensils },
    { k: 'pickup', label: 'Pick Up', Icon: ShoppingBag },
    { k: 'delivery', label: 'Delivery', Icon: Bike },
];

function App() {
    const [menu, setMenu] = useState(() => loadJSON('pos.menu.v1', []));
    const [tables, setTables] = useState(() => loadJSON('pos.tables.v1', []));
    const [openOrders, setOpenOrders] = useState([]);
    const [orderType, setOrderType] = useState('dine_in');
    const [selectedTableId, setSelectedTableId] = useState(null);
    const [active, setActive] = useState(null); // loaded open order or null
    const [cart, setCart] = useState([]); // {..., existing:bool}
    const [activeCat, setActiveCat] = useState('all'); // 'all' = whole menu, else a category id
    const [search, setSearch] = useState('');
    const [cust, setCust] = useState({ name: '', phone: '', loyalty: null });
    const [pay, setPay] = useState(null);
    const [qr, setQr] = useState('');
    const [cashTender, setCashTender] = useState(null); // { amount, tendered, onConfirm } | null — cash settle's tendered/change step
    const [msg, setMsg] = useState('');
    const [msgKind, setMsgKind] = useState('ok'); // 'ok' | 'err' — styles the toast
    const [busy, setBusy] = useState(null); // tag of the in-flight mutation, or null — blocks double-taps
    const [sessionExpired, setSessionExpired] = useState(false);
    const [online, setOnline] = useState(navigator.onLine);
    const [manageOpen, setManageOpen] = useState(false);
    const [floorOpen, setFloorOpen] = useState(false); // mobile floor sheet
    const [billOpen, setBillOpen] = useState(false); // mobile bill sheet
    const [heldOpen, setHeldOpen] = useState(false); // held/takeaway recall
    const [menuOpen, setMenuOpen] = useState(false); // account / navigation menu
    const [historyOpen, setHistoryOpen] = useState(false); // today's paid/void orders
    const [history, setHistory] = useState([]);
    const [historyBill, setHistoryBill] = useState(null); // fetched order shown for reprint
    const [discountInput, setDiscountInput] = useState('');
    const [discountMode, setDiscountMode] = useState('flat'); // 'flat' (₹) | 'percent' — % is computed client-side into ₹; server only ever sees the flat discount
    const [discountPercent, setDiscountPercent] = useState('');
    const [voidReason, setVoidReason] = useState('');
    const [transferTo, setTransferTo] = useState('');
    const [mergeTarget, setMergeTarget] = useState('');
    const [splitSel, setSplitSel] = useState(new Set());
    const [receiptId, setReceiptId] = useState(null);
    const [course, setCourse] = useState(''); // course tag for the next KOT
    const [kots, setKots] = useState([]); // fired KOTs on the active bill
    const menuRef = useRef(null); // menu scroll region (reset on category/search change)
    // Idempotency keys: stable per bill/round so a retried request (network
    // timeout, double-tap past the busy guard, etc.) replays the SAME uuid and the
    // server dedupes it instead of creating a duplicate order/KOT. Minted lazily on
    // first use, cleared once the round they cover has actually landed.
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
        api('/api/tables')
            .then((d) => {
                setTables(d);
                saveJSON('pos.tables.v1', d);
            })
            .catch(() => {});
    }, [online]);

    // Menu catalog (prices) for new adds — refetched on mount, periodically, and on
    // tab focus/visibility so a till left open all day doesn't keep selling at a price
    // that was changed since it loaded. Only replaces `menu`; never touches `cart`, so
    // an order in progress can't be disrupted by a mid-edit refresh.
    useEffect(() => {
        if (!online) return;
        const loadMenu = () =>
            api('/api/menu')
                .then((d) => {
                    setMenu(d);
                    saveJSON('pos.menu.v1', d);
                })
                .catch(flashErr);
        loadMenu();
        const id = setInterval(loadMenu, 5 * 60 * 1000); // every 5 min
        const onVisible = () => {
            if (document.visibilityState === 'visible') loadMenu();
        };
        document.addEventListener('visibilitychange', onVisible);
        window.addEventListener('focus', loadMenu);
        return () => {
            clearInterval(id);
            document.removeEventListener('visibilitychange', onVisible);
            window.removeEventListener('focus', loadMenu);
        };
    }, [online]);

    const refreshBills = () =>
        api('/api/open-orders')
            .then(setOpenOrders)
            .catch(() => {});
    useEffect(() => {
        refreshBills();
        const t = setInterval(refreshBills, 5000);
        return () => clearInterval(t);
    }, []);
    useEffect(() => {
        if (manageOpen && active) loadKots(active.id);
    }, [manageOpen, active?.id]);
    useEffect(() => {
        if (menuRef.current) menuRef.current.scrollTop = 0;
    }, [activeCat, search]);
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
    useEffect(() => {
        if (!pay) {
            setQr('');
            return;
        }
        QRCode.toDataURL(pay.uri, { width: 240, margin: 1, color: { dark: '#1c1714', light: '#ffffff' } })
            .then(setQr)
            .catch(() => setQr(''));
    }, [pay]);
    useEffect(() => {
        const id = new URLSearchParams(location.search).get('bill');
        if (!id) return;
        api(`/api/orders/${id}`)
            .then((o) => {
                if (o.status === 'open') {
                    setOrderType('dine_in');
                    loadBill(o);
                }
            })
            .catch(() => {});
    }, []);

    const count = cart.reduce((n, l) => n + l.qty, 0);
    const newLines = cart.filter((l) => !l.existing);
    const billDiscount = active ? Number(active.discount || 0) : 0;
    const totals = useMemo(() => billTotals(cart, billDiscount), [cart, billDiscount]);
    const grandTotal = totals.total;
    const busyAny = !!busy;
    const isBusy = (tag) => busy === tag;
    const custPayload = () =>
        cust.phone.trim().length >= 5
            ? { name: cust.name.trim() || null, phone: cust.phone.trim() }
            : undefined;
    const backendType = orderType === 'dine_in' ? 'dine_in' : 'takeaway';
    const orderByTable = useMemo(() => {
        const m = {};
        openOrders.forEach((o) => {
            if (o.table_id) m[o.table_id] = o;
        });
        return m;
    }, [openOrders]);
    const selectedTable = tables.find((t) => t.id === selectedTableId);
    const heldOrders = openOrders.filter((o) => !o.table_id);
    const readyHeld = heldOrders.filter((o) => o.kitchen_status === 'ready').length;

    function flash(t, kind = 'ok') {
        setMsg(t);
        setMsgKind(kind);
        setTimeout(() => setMsg(''), 3200);
    }
    // Route a failed api() call to a real message — a sticky "log back in" banner for
    // an expired session, a 3s red toast for everything else. Never fails silently.
    function flashErr(e) {
        if (e instanceof ApiError && (e.status === 401 || e.status === 419)) {
            setSessionExpired(true);
            return;
        }
        flash(apiMessage(e), 'err');
    }
    function closeSheets() {
        setFloorOpen(false);
        setBillOpen(false);
        setHeldOpen(false);
        setMenuOpen(false);
        setHistoryOpen(false);
        setHistoryBill(null);
    }
    function clearBill() {
        resetIdemKeys();
        setCart([]);
        setActive(null);
        setSelectedTableId(null);
        setCust({ name: '', phone: '', loyalty: null });
        setManageOpen(false);
        setDiscountInput('');
        setDiscountMode('flat');
        setDiscountPercent('');
        setVoidReason('');
        setTransferTo('');
        setMergeTarget('');
        setSplitSel(new Set());
        setPay(null);
        setCashTender(null);
        setCourse('');
        setKots([]);
        setBillOpen(false);
        setHeldOpen(false);
    }

    function loadBill(o) {
        resetIdemKeys();
        setActive(o);
        setSelectedTableId(o.table_id || null);
        setOrderType(o.table_id ? 'dine_in' : 'pickup');
        setCust(
            o.customer
                ? {
                      name: o.customer.name || '',
                      phone: o.customer.phone || '',
                      loyalty: o.customer.loyalty_points,
                  }
                : { name: '', phone: '', loyalty: null },
        );
        setCart(mapExistingItems(o));
        setFloorOpen(false);
    }

    // Dine-in: tap a table -> load its running bill, or start a fresh bill on it.
    function pickTable(t) {
        const o = orderByTable[t.id];
        if (o) {
            loadBill(o);
            return;
        }
        clearBill();
        setSelectedTableId(t.id);
        setFloorOpen(false);
    }

    function addItem(item, variation) {
        const price = (variation ? Number(variation.price) : Number(item.price)) || 0;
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
                    gst_rate: Number(item.gst_rate) || 0,
                    qty: 1,
                    existing: false,
                },
            ];
        });
    }
    const setQty = (key, d) =>
        setCart((c) =>
            c
                .map((x) => (x.key === key ? { ...x, qty: Math.max(0, x.qty + d) } : x))
                .filter((x) => x.qty > 0),
        );
    // How many of this (new, un-fired) item+variation are on the current bill — drives the menu-card badge.
    const cartQty = (itemId, vid) => cart.find((l) => l.key === `n:${itemId}:${vid}`)?.qty || 0;

    // KOT: fire the (new) items to the kitchen. Dine-in => open order; keeps the bill on screen.
    async function fireKOT(print = false) {
        if (!newLines.length) {
            flash('Nothing new to send');
            return;
        }
        if (busyAny) return;
        setBusy(print ? 'kotPrint' : 'kot');
        // Mobile browsers only allow window.open() while still inside the click's call
        // stack — by the time the KOT POST below resolves, the user-gesture is spent
        // and a post-await window.open() gets silently blocked. Open the tab now, blank,
        // and point it at the real URL once we know it. `w` is null if the browser
        // blocked even this synchronous open — just skip navigating it, no crash.
        const w = print ? window.open('', '_blank') : null;
        try {
            const c = course || null;
            let order;
            if (active)
                order = await api(`/api/orders/${active.id}/items`, 'POST', {
                    items: lineItems(newLines),
                    course: c,
                    kot_uuid: takeRoundUuid(),
                });
            else
                order = await api('/api/orders', 'POST', {
                    uuid: takeBillUuid(),
                    type: backendType,
                    payment_mode: null,
                    table_id: orderType === 'dine_in' && selectedTableId ? selectedTableId : null,
                    customer: custPayload(),
                    items: lineItems(newLines),
                    course: c,
                });
            loadBill(order);
            setCourse('');
            refreshBills();
            flash('KOT sent');
            if (w) w.location = order.last_kot_id ? `/kots/${order.last_kot_id}` : `/orders/${order.id}/kot`;
        } catch (e) {
            if (w) w.close();
            flashErr(e);
        } finally {
            setBusy(null);
        }
    }

    // Settle step 1: refresh the order from the server FIRST (closes the gap
    // on a shared table bill, where a waiter/other cashier may have added a
    // round since this screen loaded it) and only then show the UPI QR or go straight
    // to payment — the QR/flash amount always comes from this refreshed total, never
    // from the possibly-stale local `grandTotal`.
    async function pressSettle(mode) {
        if (!cart.length || busyAny) return;
        setBusy(`settle:${mode}`);
        try {
            let orderSnapshot = active;
            let workingCart = cart;
            if (active) {
                const fresh = await api(`/api/orders/${active.id}`);
                if (fresh.status !== 'open') {
                    flash(`This bill was already ${fresh.status} — start a new one`, 'err');
                    clearBill();
                    refreshBills();
                    return;
                }
                workingCart = [...mapExistingItems(fresh), ...cart.filter((l) => !l.existing)];
                orderSnapshot = fresh;
                setActive(fresh);
                setCart(workingCart);
            }
            const amount = billTotals(workingCart, orderSnapshot?.discount).total;
            if (active && Math.abs(amount - grandTotal) > 0.005) flash(`Bill updated — now ${rupee(amount)}`);
            const pendingNewLines = workingCart.filter((l) => !l.existing);
            if (mode === 'upi' && !UPI_ID) {
                // No UPI ID configured — falling through to commitSettle would silently
                // book the bill as paid with no payment actually taken. Block it instead.
                flash('Set your UPI ID in Settings before taking UPI payments', 'err');
            } else if (mode === 'upi' && UPI_ID) {
                setPay({
                    amount,
                    uri: upiUri(amount, `Bill ${orderSnapshot ? orderSnapshot.id : uid().slice(0, 8)}`),
                    onConfirm: () => commitSettle(mode, orderSnapshot, pendingNewLines),
                });
            } else if (mode === 'cash') {
                // Tendered/change is a display step only — pre-filled to the exact amount
                // so Enter confirms immediately; the settle call below still always sends
                // the full total as cash.
                setCashTender({
                    amount,
                    tendered: String(amount),
                    onConfirm: () => commitSettle(mode, orderSnapshot, pendingNewLines),
                });
            } else {
                await commitSettle(mode, orderSnapshot, pendingNewLines);
            }
        } catch (e) {
            flashErr(e);
        } finally {
            setBusy(null);
        }
    }
    // Settle step 2: fire any pending new lines, then take payment. The flash shows
    // the amount the *server* actually settled (its response), not a client guess.
    // If the addItems call lands but settle then fails (dropped connection, etc.),
    // the cart is updated right away so a retry only re-settles — it never re-sends
    // the same lines and double-fires them.
    async function commitSettle(mode, orderSnapshot, pendingNewLines) {
        setBusy(`settle:${mode}`);
        try {
            const c = course || null;
            let orderId, amount;
            if (orderSnapshot) {
                let target = orderSnapshot;
                if (pendingNewLines.length) {
                    target = await api(`/api/orders/${orderSnapshot.id}/items`, 'POST', {
                        items: lineItems(pendingNewLines),
                        course: c,
                        kot_uuid: takeRoundUuid(),
                    });
                    setActive(target);
                    setCart(mapExistingItems(target));
                    roundUuidRef.current = null;
                }
                const settled = await api(`/api/orders/${target.id}/settle`, 'POST', {
                    payment_mode: mode,
                    customer: custPayload(),
                });
                orderId = target.id;
                amount = Number(settled.total);
            } else {
                const o = await api('/api/orders', 'POST', {
                    uuid: takeBillUuid(),
                    type: backendType,
                    payment_mode: mode,
                    table_id: orderType === 'dine_in' && selectedTableId ? selectedTableId : null,
                    customer: custPayload(),
                    items: lineItems(pendingNewLines),
                    course: c,
                });
                orderId = o.id;
                amount = Number(o.total);
            }
            setReceiptId(orderId);
            flash(`Settled · ${rupee(amount)}`);
            clearBill();
            refreshBills();
        } catch (e) {
            flashErr(e);
        } finally {
            setBusy(null);
        }
    }
    // Hold: park the bill as open (KOT it), clear the screen for the next order.
    async function holdBill() {
        if (!cart.length) {
            flash('Nothing to hold');
            return;
        }
        if (busyAny) return;
        setBusy('hold');
        try {
            const c = course || null;
            if (active) {
                if (newLines.length)
                    await api(`/api/orders/${active.id}/items`, 'POST', {
                        items: lineItems(newLines),
                        course: c,
                        kot_uuid: takeRoundUuid(),
                    });
            } else
                await api('/api/orders', 'POST', {
                    uuid: takeBillUuid(),
                    type: backendType,
                    payment_mode: null,
                    table_id: orderType === 'dine_in' && selectedTableId ? selectedTableId : null,
                    customer: custPayload(),
                    items: lineItems(cart),
                    course: c,
                });
            flash('Held');
            clearBill();
            refreshBills();
        } catch (e) {
            flashErr(e);
        } finally {
            setBusy(null);
        }
    }

    async function applyDiscount() {
        if (busyAny) return;
        // % mode takes the percentage of the goods value, which is what the discount reduces;
        // the server only ever receives the resulting flat ₹ discount.
        const amt =
            discountMode === 'percent'
                ? round2((totals.sub * Number(discountPercent || 0)) / 100)
                : Number(discountInput || 0);
        const confirmMsg =
            discountMode === 'percent'
                ? `Apply a discount of ${discountPercent || 0}% (${rupee(amt)}) to this bill?`
                : `Apply a discount of ${rupee(amt)} to this bill?`;
        if (!window.confirm(confirmMsg)) return;
        setBusy('discount');
        try {
            const o = await api(`/api/orders/${active.id}/discount`, 'POST', { discount: amt });
            setActive(o);
            setManageOpen(false);
            flash('Discount applied');
            refreshBills();
        } catch (e) {
            flashErr(e);
        } finally {
            setBusy(null);
        }
    }
    async function voidOrder() {
        if (busyAny) return;
        if (!window.confirm('Void this whole bill? This cannot be undone.')) return;
        setBusy('void');
        try {
            await api(`/api/orders/${active.id}/void`, 'POST', { reason: voidReason.trim() || null });
            flash('Bill voided');
            clearBill();
            refreshBills();
        } catch (e) {
            flashErr(e);
        } finally {
            setBusy(null);
        }
    }
    async function transferTable() {
        if (!transferTo || busyAny) return;
        setBusy('transfer');
        try {
            const o = await api(`/api/orders/${active.id}/transfer`, 'POST', {
                table_id: Number(transferTo),
            });
            loadBill(o);
            setManageOpen(false);
            flash('Transferred');
            refreshBills();
        } catch (e) {
            flashErr(e);
        } finally {
            setBusy(null);
        }
    }
    async function mergeBill() {
        if (!mergeTarget || busyAny) return;
        setBusy('merge');
        try {
            const t = await api(`/api/orders/${active.id}/merge`, 'POST', { into: Number(mergeTarget) });
            loadBill(t);
            setManageOpen(false);
            flash('Merged');
            refreshBills();
        } catch (e) {
            flashErr(e);
        } finally {
            setBusy(null);
        }
    }
    async function splitBill() {
        const ids = [...splitSel];
        if (!ids.length || busyAny) return;
        setBusy('split');
        try {
            const r = await api(`/api/orders/${active.id}/split`, 'POST', { item_ids: ids });
            loadBill(r.source);
            setSplitSel(new Set());
            setManageOpen(false);
            flash(`Split → bill #${r.split.id}`);
            refreshBills();
        } catch (e) {
            flashErr(e);
        } finally {
            setBusy(null);
        }
    }
    async function voidLine(itemId, name) {
        if (busyAny) return;
        if (!window.confirm(`Remove ${name || 'this item'} from the bill?`)) return;
        setBusy(`voidLine:${itemId}`);
        try {
            const o = await api(`/api/orders/${active.id}/items/${itemId}`, 'DELETE');
            loadBill(o);
            flash('Removed');
            refreshBills();
        } catch (e) {
            flashErr(e);
        } finally {
            setBusy(null);
        }
    }
    // Take one unit off an already-fired line — the confirming "X" (voidLine) stays
    // the only way to drop the last unit, so this never silently deletes the line.
    async function reduceLine(itemId) {
        if (busyAny) return;
        setBusy(`reduceLine:${itemId}`);
        try {
            const o = await api(`/api/orders/${active.id}/items/${itemId}/reduce`, 'POST', { qty: 1 });
            loadBill(o);
            flash('Removed 1');
            refreshBills();
        } catch (e) {
            flashErr(e);
        } finally {
            setBusy(null);
        }
    }
    async function loadKots(id) {
        try {
            setKots(await api(`/api/orders/${id}/kots`));
        } catch (e) {
            setKots([]);
            flashErr(e);
        }
    }
    async function cancelKot(id) {
        if (busyAny) return;
        if (!window.confirm('Cancel this KOT? Its items go back to stock and drop off the bill.')) return;
        setBusy(`cancelKot:${id}`);
        try {
            const r = await api(`/api/kots/${id}/cancel`, 'POST');
            loadBill(r.order);
            loadKots(r.order.id);
            refreshBills();
            flash('KOT cancelled');
        } catch (e) {
            flashErr(e);
        } finally {
            setBusy(null);
        }
    }
    async function lookupCustomer(phone) {
        if (phone.trim().length < 5) {
            setCust((c) => ({ ...c, loyalty: null }));
            return;
        }
        try {
            const c = await api(`/api/customers/${encodeURIComponent(phone.trim())}`);
            if (c) setCust({ name: c.name || '', phone: phone.trim(), loyalty: c.loyalty_points });
        } catch (e) {
            flashErr(e);
        }
    }

    // Previous orders: today's paid/void bills, newest first. Tap one to view + reprint.
    function openHistory() {
        setHistoryOpen(true);
        api('/api/orders/history').then(setHistory).catch(flashErr);
    }
    async function openHistoryBill(o) {
        try {
            setHistoryBill(await api(`/api/orders/${o.id}`));
            setHistoryOpen(false);
        } catch (e) {
            flashErr(e);
        }
    }

    // Shortcode search: exact shortcode + Enter adds the item.
    const cat = menu.find((c) => c.id === activeCat);
    const q = search.trim().toLowerCase();
    const filteredItems = (
        activeCat === 'all' ? menu.flatMap((c) => c.menu_items) : cat?.menu_items || []
    ).filter(
        (it) => !q || it.name.toLowerCase().includes(q) || (it.shortcode || '').toLowerCase().includes(q),
    );
    const allMatches = q
        ? menu
              .flatMap((c) => c.menu_items)
              .filter((it) => it.name.toLowerCase().includes(q) || (it.shortcode || '').toLowerCase() === q)
        : [];
    const shown = q ? allMatches : filteredItems;
    function onSearchKey(e) {
        if (e.key !== 'Enter') return;
        const byCode = menu
            .flatMap((c) => c.menu_items)
            .find((it) => (it.shortcode || '').toLowerCase() === q);
        const pick = byCode || (allMatches.length === 1 ? allMatches[0] : null);
        if (pick && !pick.variations?.length) {
            addItem(pick, null);
            setSearch('');
        }
    }

    const gridCls = 'grid grid-cols-3 gap-1.5 sm:grid-cols-4 xl:grid-cols-5 2xl:grid-cols-6';
    const cardFor = (it, v) => {
        const vid = v ? String(v.id) : '0';
        const inCart = cartQty(it.id, vid);
        return (
            <div
                key={`${it.id}:${vid}`}
                className={cn(
                    'group relative flex aspect-[4/3] flex-col justify-between overflow-hidden rounded-xl border p-2 text-left shadow-card transition duration-200',
                    inCart > 0
                        ? 'border-brand-400 bg-brand-50 ring-1 ring-brand-300'
                        : 'lift border-line bg-surface hover:border-brand-300',
                )}
            >
                <button
                    type="button"
                    onClick={() => addItem(it, v)}
                    aria-label={`Add ${it.name}${v ? ` ${v.name}` : ''}${inCart ? ` — ${inCart} on bill` : ''}`}
                    className="absolute inset-0 z-0 rounded-xl active:scale-[.97] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-1"
                />
                <div className="pointer-events-none relative z-[1] flex items-start gap-1 pr-6">
                    <span
                        className={cn(
                            'mt-0.5 inline-flex h-3 w-3 shrink-0 items-center justify-center rounded-[3px] border',
                            it.is_veg ? 'border-emerald-600' : 'border-red-600',
                        )}
                    >
                        <span
                            className={cn(
                                'h-1.5 w-1.5 rounded-full',
                                it.is_veg ? 'bg-emerald-600' : 'bg-red-600',
                            )}
                        />
                    </span>
                    <span className="line-clamp-2 text-[12px] font-semibold leading-tight text-ink">
                        {it.name}
                        {v ? <span className="text-stone-400"> · {v.name}</span> : null}
                    </span>
                </div>
                <div className="pointer-events-none relative z-[1] flex items-end justify-between">
                    <span className="tnum text-sm font-bold text-ink">{rupee(v ? v.price : it.price)}</span>
                    {it.shortcode && inCart === 0 && (
                        <span className="rounded bg-stone-100 px-1 text-[9px] font-bold uppercase text-stone-400">
                            {it.shortcode}
                        </span>
                    )}
                </div>
                {inCart > 0 && (
                    <>
                        <span
                            key={inCart}
                            className="tnum animate-pop pointer-events-none absolute right-1.5 top-1.5 z-10 flex h-6 min-w-6 items-center justify-center rounded-full bg-brand-500 px-1.5 text-xs font-extrabold text-white shadow-brand"
                        >
                            {inCart}
                        </span>
                        <button
                            type="button"
                            onClick={() => setQty(`n:${it.id}:${vid}`, -1)}
                            aria-label={`Remove one ${it.name}`}
                            className="absolute bottom-1.5 right-1.5 z-10 flex h-7 w-7 items-center justify-center rounded-full bg-white text-stone-600 shadow-card ring-1 ring-line transition hover:bg-stone-50 active:scale-90"
                        >
                            <Minus className="h-4 w-4" aria-hidden="true" />
                        </button>
                    </>
                )}
            </div>
        );
    };
    const cardsFor = (items) =>
        items.flatMap((item) =>
            item.variations?.length ? item.variations.map((v) => cardFor(item, v)) : [cardFor(item, null)],
        );

    const readyRunning = active && active.kitchen_status === 'ready';

    // ---- Bill panel (shared desktop aside + mobile sheet) ----
    const billPanel = (
        <div className="flex h-full flex-col">
            <div className="flex items-center justify-between border-b border-line pb-2">
                <div className="min-w-0">
                    <div className="font-display text-base font-bold leading-tight text-ink">
                        {orderType === 'dine_in'
                            ? selectedTable
                                ? `Table ${selectedTable.name}`
                                : 'Select a table'
                            : TYPES.find((t) => t.k === orderType).label}
                    </div>
                    <div className="text-[11px] font-medium text-stone-400">
                        {active
                            ? `Bill #${active.id}${readyRunning ? ' · Ready' : active ? ' · Running' : ''}`
                            : 'New bill'}
                    </div>
                </div>
                <div className="flex shrink-0 items-center gap-1.5">
                    {cart.length > 0 && (
                        <button
                            type="button"
                            onClick={holdBill}
                            disabled={busyAny}
                            className="flex items-center gap-1 rounded-lg bg-amber-100 px-2.5 py-1.5 text-xs font-semibold text-amber-700 hover:bg-amber-200 disabled:opacity-40"
                        >
                            {isBusy('hold') && (
                                <RefreshCw className="h-3 w-3 animate-spin" aria-hidden="true" />
                            )}
                            Hold
                        </button>
                    )}
                    {active && (
                        <button
                            type="button"
                            onClick={() => setManageOpen(true)}
                            className="rounded-lg bg-stone-100 px-2.5 py-1.5 text-xs font-semibold text-stone-600 hover:bg-stone-200"
                        >
                            Manage
                        </button>
                    )}
                </div>
            </div>

            <div className="mt-2 flex items-center gap-2 rounded-lg border border-line bg-white px-2 py-1">
                <User className="h-4 w-4 shrink-0 text-stone-400" aria-hidden="true" />
                <input
                    value={cust.phone}
                    onChange={(e) => setCust((c) => ({ ...c, phone: e.target.value }))}
                    onBlur={(e) => lookupCustomer(e.target.value)}
                    inputMode="tel"
                    placeholder="Customer phone"
                    aria-label="Customer phone"
                    className="h-6 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-stone-400"
                />
                {cust.loyalty != null && (
                    <span className="tnum shrink-0 rounded-full bg-brand-50 px-2 py-0.5 text-[11px] font-bold text-brand-600">
                        {cust.loyalty} pts
                    </span>
                )}
            </div>

            <div className="no-scrollbar mt-2 flex-1 space-y-1 overflow-auto">
                {cart.length === 0 && (
                    <div className="flex h-full min-h-24 flex-col items-center justify-center text-stone-300">
                        <ChefHat className="h-8 w-8" strokeWidth={1.5} aria-hidden="true" />
                        <div className="mt-1.5 text-xs font-medium">No items — tap the menu</div>
                    </div>
                )}
                {cart.map((l) => (
                    <div
                        key={l.key}
                        className={cn(
                            'flex items-center gap-2 rounded-lg px-2 py-1.5',
                            l.existing ? 'bg-stone-100/70' : 'bg-brand-50/60',
                        )}
                    >
                        <span
                            className={cn(
                                'mt-0.5 inline-flex h-3 w-3 shrink-0 items-center justify-center rounded-[3px] border',
                                l.is_veg ? 'border-emerald-600' : 'border-red-600',
                            )}
                        >
                            <span
                                className={cn(
                                    'h-1.5 w-1.5 rounded-full',
                                    l.is_veg ? 'bg-emerald-600' : 'bg-red-600',
                                )}
                            />
                        </span>
                        <div className="min-w-0 flex-1">
                            <div className="truncate text-[13px] font-semibold leading-tight text-ink">
                                {l.name}
                                {l.existing && (
                                    <span className="ml-1 text-[9px] font-bold uppercase text-stone-400">
                                        ✓
                                    </span>
                                )}
                            </div>
                            <div className="tnum text-[11px] text-stone-500">{rupee(l.price)}</div>
                        </div>
                        {l.existing ? (
                            <div className="flex items-center gap-1.5">
                                {l.qty > 1 && (
                                    <button
                                        type="button"
                                        aria-label="Remove one"
                                        disabled={busyAny}
                                        onClick={() => reduceLine(l.key.slice(2))}
                                        className="flex h-7 w-7 items-center justify-center rounded text-stone-300 hover:bg-red-50 hover:text-red-500 disabled:opacity-40"
                                    >
                                        {isBusy(`reduceLine:${l.key.slice(2)}`) ? (
                                            <RefreshCw className="h-3.5 w-3.5 animate-spin" />
                                        ) : (
                                            <Minus className="h-3.5 w-3.5" />
                                        )}
                                    </button>
                                )}
                                <span className="tnum w-4 text-center text-sm font-bold text-stone-600">
                                    {l.qty}
                                </span>
                                <span className="tnum min-w-14 shrink-0 whitespace-nowrap text-right text-sm font-bold text-stone-600">
                                    {rupee(l.price * l.qty)}
                                </span>
                                <button
                                    type="button"
                                    aria-label="Remove"
                                    disabled={busyAny}
                                    onClick={() => voidLine(l.key.slice(2), l.name)}
                                    className="flex h-7 w-7 items-center justify-center rounded text-stone-300 hover:bg-red-50 hover:text-red-500 disabled:opacity-40"
                                >
                                    {isBusy(`voidLine:${l.key.slice(2)}`) ? (
                                        <RefreshCw className="h-3.5 w-3.5 animate-spin" />
                                    ) : (
                                        <X className="h-3.5 w-3.5" />
                                    )}
                                </button>
                            </div>
                        ) : (
                            <div className="flex items-center gap-1">
                                <button
                                    type="button"
                                    aria-label="Decrease"
                                    onClick={() => setQty(l.key, -1)}
                                    className="flex h-7 w-7 items-center justify-center rounded border border-stone-200 bg-white text-stone-600 active:scale-90"
                                >
                                    <Minus className="h-3.5 w-3.5" />
                                </button>
                                <span className="tnum w-4 text-center text-sm font-bold">{l.qty}</span>
                                <button
                                    type="button"
                                    aria-label="Increase"
                                    onClick={() => setQty(l.key, 1)}
                                    className="flex h-7 w-7 items-center justify-center rounded bg-brand-500 text-white active:scale-90"
                                >
                                    <Plus className="h-3.5 w-3.5" />
                                </button>
                                <span className="tnum min-w-14 shrink-0 whitespace-nowrap text-right text-sm font-bold text-ink">
                                    {rupee(l.price * l.qty)}
                                </span>
                            </div>
                        )}
                    </div>
                ))}
            </div>

            <div className="mt-2 border-t border-line pt-2">
                <div className="tnum space-y-0.5 text-[13px]">
                    <div className="flex justify-between text-stone-500">
                        <span>Sub Total</span>
                        <span>{rupee(totals.sub)}</span>
                    </div>
                    <div className="flex justify-between text-stone-500">
                        <span>GST</span>
                        <span>{rupee(totals.tax)}</span>
                    </div>
                    {totals.discount > 0 && (
                        <div className="flex justify-between font-semibold text-emerald-600">
                            <span>Discount</span>
                            <span>−{rupee(totals.discount)}</span>
                        </div>
                    )}
                    <div className="mt-1.5 flex items-baseline justify-between rounded-xl bg-brand-50 px-3 py-2 ring-1 ring-inset ring-brand-100">
                        <span className="font-display text-sm font-bold text-brand-900">Grand Total</span>
                        <span className="tnum text-2xl font-extrabold text-brand-700">
                            {rupee(grandTotal)}
                        </span>
                    </div>
                </div>

                {newLines.length > 0 && (
                    <div className="mt-2 flex items-center gap-1">
                        <span className="text-[10px] font-bold uppercase tracking-wide text-stone-400">
                            Course
                        </span>
                        {['', 'Starter', 'Main', 'Dessert'].map((c) => (
                            <button
                                type="button"
                                key={c || 'none'}
                                onClick={() => setCourse(c)}
                                className={cn(
                                    'rounded px-1.5 py-0.5 text-[11px] font-semibold transition',
                                    course === c
                                        ? 'bg-ink text-white'
                                        : 'bg-stone-100 text-stone-500 hover:bg-stone-200',
                                )}
                            >
                                {c || '—'}
                            </button>
                        ))}
                    </div>
                )}

                {/* Action grid */}
                <div className="mt-2 grid grid-cols-2 gap-1.5">
                    <button
                        type="button"
                        onClick={() => fireKOT(false)}
                        disabled={!newLines.length || busyAny}
                        className="flex items-center justify-center gap-1.5 rounded-xl bg-ink py-2.5 text-sm font-bold text-white shadow-card transition duration-200 hover:bg-stone-800 disabled:opacity-30 disabled:shadow-none active:scale-95"
                    >
                        {isBusy('kot') && <RefreshCw className="h-4 w-4 animate-spin" aria-hidden="true" />}
                        KOT
                    </button>
                    <button
                        type="button"
                        onClick={() => fireKOT(true)}
                        disabled={!newLines.length || busyAny}
                        className="flex items-center justify-center gap-1.5 rounded-xl bg-stone-700 py-2.5 text-sm font-bold text-white shadow-soft transition duration-200 hover:bg-stone-800 disabled:opacity-30 disabled:shadow-none active:scale-95"
                    >
                        {isBusy('kotPrint') && (
                            <RefreshCw className="h-4 w-4 animate-spin" aria-hidden="true" />
                        )}
                        KOT &amp; Print
                    </button>
                    <button
                        type="button"
                        onClick={() => setManageOpen(true)}
                        disabled={!active}
                        className="rounded-xl border border-line bg-surface py-2.5 text-sm font-bold text-stone-600 shadow-soft transition duration-200 hover:bg-stone-50 disabled:opacity-30 disabled:shadow-none active:scale-95"
                    >
                        Discount
                    </button>
                    <a
                        href={active ? `/orders/${active.id}/receipt` : undefined}
                        target="_blank"
                        rel="noreferrer"
                        className={cn(
                            'flex items-center justify-center rounded-xl border border-line py-2.5 text-sm font-bold transition duration-200',
                            active
                                ? 'bg-surface text-stone-600 shadow-soft hover:bg-stone-50'
                                : 'pointer-events-none bg-stone-50 text-stone-300',
                        )}
                    >
                        Print Bill
                    </a>
                </div>
                <div className="mt-1.5 grid grid-cols-3 gap-1.5">
                    <button
                        type="button"
                        onClick={() => pressSettle('cash')}
                        disabled={!cart.length || busyAny}
                        className="flex items-center justify-center gap-1 rounded-xl bg-emerald-600 py-3 text-sm font-bold text-white shadow-[0_4px_14px_-3px_rgb(5_150_105/0.45)] transition duration-200 hover:-translate-y-px hover:bg-emerald-700 disabled:translate-y-0 disabled:opacity-30 disabled:shadow-none active:scale-95"
                    >
                        {isBusy('settle:cash') ? (
                            <RefreshCw className="h-4 w-4 animate-spin" />
                        ) : (
                            <Banknote className="h-4 w-4" />
                        )}
                        Cash
                    </button>
                    <button
                        type="button"
                        onClick={() => pressSettle('upi')}
                        disabled={!cart.length || busyAny}
                        className="flex items-center justify-center gap-1 rounded-xl bg-brand-500 py-3 text-sm font-bold text-white shadow-brand transition duration-200 hover:-translate-y-px hover:bg-brand-600 disabled:translate-y-0 disabled:opacity-30 disabled:shadow-none active:scale-95"
                    >
                        {isBusy('settle:upi') ? (
                            <RefreshCw className="h-4 w-4 animate-spin" />
                        ) : (
                            <Smartphone className="h-4 w-4" />
                        )}
                        UPI
                    </button>
                    <button
                        type="button"
                        onClick={() => pressSettle('card')}
                        disabled={!cart.length || busyAny}
                        className="flex items-center justify-center gap-1 rounded-xl bg-stone-700 py-3 text-sm font-bold text-white shadow-card transition duration-200 hover:-translate-y-px hover:bg-stone-800 disabled:translate-y-0 disabled:opacity-30 disabled:shadow-none active:scale-95"
                    >
                        {isBusy('settle:card') ? (
                            <RefreshCw className="h-4 w-4 animate-spin" />
                        ) : (
                            <CreditCard className="h-4 w-4" />
                        )}
                        Card
                    </button>
                </div>
                {msg && (
                    <div
                        className={cn(
                            'animate-pop mt-2 flex items-center justify-center gap-1.5 rounded-lg py-1.5 text-center text-[13px] font-semibold',
                            msgKind === 'err' ? 'bg-red-50 text-red-700' : 'bg-emerald-50 text-emerald-700',
                        )}
                    >
                        {msgKind === 'err' ? (
                            <Ban className="h-4 w-4" aria-hidden="true" />
                        ) : (
                            <CheckCircle2 className="h-4 w-4" aria-hidden="true" />
                        )}
                        {msg}
                        {receiptId && msgKind === 'ok' && /Settled/.test(msg) && (
                            <a
                                href={`/orders/${receiptId}/receipt`}
                                target="_blank"
                                rel="noreferrer"
                                className="inline-flex items-center gap-1 underline"
                            >
                                <Printer className="h-3.5 w-3.5" />
                                Bill
                            </a>
                        )}
                    </div>
                )}
            </div>
        </div>
    );

    const floorPanel = (
        <div className="grid grid-cols-3 gap-2 sm:grid-cols-2">
            {tables.map((t) => {
                const o = orderByTable[t.id];
                const sel = selectedTableId === t.id;
                return (
                    <button
                        type="button"
                        key={t.id}
                        onClick={() => pickTable(t)}
                        className={cn(
                            'flex aspect-square flex-col items-center justify-center rounded-xl border p-1 text-center transition duration-200 active:scale-95',
                            sel
                                ? 'border-brand-500 bg-brand-50 shadow-card ring-2 ring-brand-500/25'
                                : o
                                  ? 'border-brand-200 bg-brand-50 shadow-soft'
                                  : 'border-line bg-surface shadow-soft hover:-translate-y-px hover:border-stone-300',
                        )}
                    >
                        <span className="text-sm font-extrabold leading-none text-ink">{t.name}</span>
                        {o ? (
                            <>
                                <span className="tnum mt-1 text-[11px] font-bold text-brand-600">
                                    {rupee(o.total)}
                                </span>
                                {o.kitchen_status === 'ready' && (
                                    <span className="mt-0.5 rounded-full bg-emerald-500 px-1.5 py-0.5 text-[8px] font-bold uppercase leading-none text-white">
                                        ✓ Ready
                                    </span>
                                )}
                            </>
                        ) : (
                            <span className="mt-1 text-[10px] font-semibold text-emerald-600">Free</span>
                        )}
                    </button>
                );
            })}
        </div>
    );

    return (
        <div className="flex h-[100dvh] flex-col bg-warm text-ink">
            {/* Sticky session-expired banner — doesn't auto-dismiss, stays until they log back in */}
            {sessionExpired && (
                <a
                    href="/login"
                    className="z-30 flex shrink-0 items-center justify-center gap-1.5 bg-red-600 px-3 py-2 text-center text-sm font-bold text-white hover:bg-red-700"
                >
                    Session expired — tap to log in <ArrowRight className="h-4 w-4" aria-hidden="true" />
                </a>
            )}
            {/* Top bar with order-type tabs */}
            <header className="z-20 flex items-center justify-between gap-3 border-b border-line bg-surface px-3 py-2 shadow-soft">
                <div className="flex items-center gap-2">
                    <h1 className="sr-only">Till</h1>
                    <LogoImg
                        src={RESTAURANT_LOGO}
                        name={RESTAURANT_NAME}
                        imgClassName="h-8 w-8 shrink-0 rounded-lg object-contain"
                        badgeClassName="h-8 w-8 shrink-0 rounded-lg ring-1 ring-white/20"
                    />
                    <div className="inline-flex gap-1 rounded-lg bg-stone-100 p-0.5">
                        {TYPES.map(({ k, label, Icon }) => (
                            <button
                                type="button"
                                key={k}
                                onClick={() => {
                                    setOrderType(k);
                                    setCourse('');
                                    if (k !== 'dine_in') {
                                        setSelectedTableId(null);
                                        setActive(null);
                                        setCart([]);
                                        setKots([]);
                                    }
                                }}
                                className={cn(
                                    'inline-flex items-center gap-1.5 rounded-md px-2.5 py-1.5 text-sm font-semibold transition active:scale-95 sm:px-3',
                                    orderType === k
                                        ? 'bg-white text-ink shadow-soft'
                                        : 'text-stone-500 hover:text-stone-700',
                                )}
                            >
                                <Icon className="h-4 w-4" aria-hidden="true" />
                                <span className="hidden sm:inline">{label}</span>
                            </button>
                        ))}
                    </div>
                </div>
                <div className="flex shrink-0 items-center gap-1.5">
                    {heldOrders.length > 0 && (
                        <button
                            type="button"
                            onClick={() => setHeldOpen(true)}
                            className={cn(
                                'hidden items-center gap-1 rounded-lg px-2.5 py-1.5 text-xs font-semibold md:inline-flex',
                                readyHeld
                                    ? 'bg-emerald-100 text-emerald-700 hover:bg-emerald-200'
                                    : 'bg-amber-100 text-amber-700 hover:bg-amber-200',
                            )}
                        >
                            Held · {heldOrders.length}
                            {readyHeld ? ` · ${readyHeld} ready` : ''}
                        </button>
                    )}
                    <button
                        type="button"
                        onClick={openHistory}
                        className="hidden items-center gap-1 rounded-lg bg-stone-100 px-2.5 py-1.5 text-xs font-semibold text-stone-600 hover:bg-stone-200 md:inline-flex"
                    >
                        <History className="h-3.5 w-3.5" aria-hidden="true" />
                        Previous
                    </button>
                    <span
                        title={online ? 'Online' : 'Offline'}
                        className={cn('h-2.5 w-2.5 rounded-full', online ? 'bg-emerald-500' : 'bg-red-500')}
                    />
                    <button
                        type="button"
                        onClick={() => setMenuOpen(true)}
                        aria-label="Menu"
                        className="flex h-9 w-9 items-center justify-center rounded-lg bg-stone-100 text-stone-600 hover:bg-stone-200 active:scale-90"
                    >
                        <MenuIcon className="h-5 w-5" aria-hidden="true" />
                    </button>
                </div>
            </header>

            {/* Context bar — what am I working on right now */}
            <section
                aria-label="Current bill"
                className="z-10 flex items-center gap-2 border-b border-line bg-white px-3 py-1.5 text-sm shadow-soft"
            >
                {(() => {
                    const T = TYPES.find((t) => t.k === orderType);
                    const I = T.Icon;
                    return (
                        <span className="flex shrink-0 items-center gap-1.5 font-bold text-ink">
                            <I className="h-4 w-4 text-brand-500" aria-hidden="true" />
                            {T.label}
                            {orderType === 'dine_in' && (
                                <span
                                    className={cn(
                                        'font-semibold',
                                        selectedTable ? 'text-ink' : 'text-stone-400',
                                    )}
                                >
                                    · {selectedTable ? `Table ${selectedTable.name}` : 'No table'}
                                </span>
                            )}
                        </span>
                    );
                })()}
                {active ? (
                    <span
                        className={cn(
                            'tnum shrink-0 rounded-full px-2 py-0.5 text-[11px] font-bold',
                            readyRunning ? 'bg-emerald-100 text-emerald-700' : 'bg-brand-50 text-brand-700',
                        )}
                    >
                        Bill #{active.id} · {readyRunning ? 'Ready' : 'Running'}
                    </span>
                ) : cart.length ? (
                    <span className="tnum shrink-0 text-[11px] font-semibold text-stone-500">
                        New bill · {count} item{count === 1 ? '' : 's'}
                    </span>
                ) : (
                    <span className="shrink-0 text-[11px] font-semibold text-stone-400">New bill</span>
                )}
                {(active || cart.length > 0) && (
                    <button
                        type="button"
                        onClick={clearBill}
                        className="ml-auto flex shrink-0 items-center gap-1 rounded-lg bg-stone-100 px-2.5 py-1 text-xs font-bold text-stone-600 hover:bg-stone-200 active:scale-95"
                    >
                        <Plus className="h-3.5 w-3.5" />
                        New
                    </button>
                )}
            </section>

            <div className="flex min-h-0 flex-1">
                {/* Floor (dine-in, desktop) */}
                {orderType === 'dine_in' && (
                    <aside
                        aria-label="Tables"
                        className="hidden w-52 shrink-0 overflow-auto border-r border-line bg-surface p-2 lg:block"
                    >
                        <div className="mb-2 flex items-center gap-1.5 px-1 text-xs font-bold uppercase tracking-wide text-stone-400">
                            <Table2 className="h-3.5 w-3.5" />
                            Tables
                        </div>
                        {floorPanel}
                    </aside>
                )}

                {/* Menu */}
                <main className="flex min-w-0 flex-1 flex-col">
                    <div className="flex items-center gap-2 border-b border-line bg-surface px-3 py-2">
                        <div className="flex flex-1 items-center gap-2 rounded-lg border border-line bg-stone-50 px-2.5 py-1.5 focus-within:border-brand-300 focus-within:ring-2 focus-within:ring-brand-500/15">
                            <Search className="h-4 w-4 shrink-0 text-stone-400" aria-hidden="true" />
                            <input
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                onKeyDown={onSearchKey}
                                placeholder="Search item or type code + Enter"
                                aria-label="Search menu"
                                className="h-6 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-stone-400"
                            />
                            {search && (
                                <button
                                    type="button"
                                    onClick={() => setSearch('')}
                                    aria-label="Clear"
                                    className="p-1"
                                >
                                    <X className="h-4 w-4 text-stone-400" />
                                </button>
                            )}
                        </div>
                    </div>
                    <div className="no-scrollbar flex gap-1.5 overflow-x-auto border-b border-line bg-surface px-3 py-2">
                        <button
                            type="button"
                            key="all"
                            onClick={() => {
                                setActiveCat('all');
                                setSearch('');
                            }}
                            className={cn(
                                'shrink-0 rounded-lg px-3 py-1.5 text-sm font-semibold transition duration-200',
                                activeCat === 'all' && !q
                                    ? 'bg-brand-500 text-white shadow-brand'
                                    : 'bg-stone-100 text-stone-600 hover:bg-stone-200',
                            )}
                        >
                            All
                        </button>
                        {menu.map((c) => (
                            <button
                                type="button"
                                key={c.id}
                                onClick={() => {
                                    setActiveCat(c.id);
                                    setSearch('');
                                }}
                                className={cn(
                                    'shrink-0 rounded-lg px-3 py-1.5 text-sm font-semibold transition duration-200',
                                    activeCat === c.id && !q
                                        ? 'bg-brand-500 text-white shadow-brand'
                                        : 'bg-stone-100 text-stone-600 hover:bg-stone-200',
                                )}
                            >
                                {c.name}
                            </button>
                        ))}
                    </div>
                    <div ref={menuRef} className="flex-1 overflow-auto p-2.5 pb-24 lg:pb-2.5">
                        {q && (
                            <div className="mb-1.5 px-0.5 text-[11px] font-medium text-stone-400">
                                {shown.length} result{shown.length === 1 ? '' : 's'} for “{search.trim()}”
                            </div>
                        )}
                        {shown.length === 0 ? (
                            <div className="flex min-h-40 flex-col items-center justify-center text-center text-stone-300">
                                <Search className="h-8 w-8" strokeWidth={1.5} aria-hidden="true" />
                                <div className="mt-2 text-sm font-medium text-stone-400">
                                    {q ? 'No items match your search' : 'No items in this category'}
                                </div>
                                {q && (
                                    <button
                                        type="button"
                                        onClick={() => setSearch('')}
                                        className="mt-2 text-xs font-semibold text-brand-600 underline"
                                    >
                                        Clear search
                                    </button>
                                )}
                            </div>
                        ) : activeCat === 'all' && !q ? (
                            // Full menu, split into category sections
                            menu.map((c) =>
                                c.menu_items?.length ? (
                                    <section key={c.id} className="mb-4">
                                        <div className="mb-1.5 flex items-center gap-2 px-0.5">
                                            <span className="text-[11px] font-bold uppercase tracking-wide text-stone-400">
                                                {c.name}
                                            </span>
                                            <span className="tnum text-[11px] text-stone-300">
                                                {c.menu_items.length}
                                            </span>
                                        </div>
                                        <div className={gridCls}>{cardsFor(c.menu_items)}</div>
                                    </section>
                                ) : null,
                            )
                        ) : (
                            <div className={gridCls}>{cardsFor(shown)}</div>
                        )}
                    </div>
                </main>

                {/* Bill (desktop) */}
                <aside
                    aria-label="Bill"
                    className="hidden w-80 shrink-0 border-l border-line bg-surface p-3 shadow-[-8px_0_24px_-16px_rgb(28_23_20/0.15)] md:block"
                >
                    {billPanel}
                </aside>
            </div>

            {/* Mobile bottom navigation */}
            <nav
                aria-label="Till sections"
                className="fixed inset-x-0 bottom-0 z-40 grid grid-cols-4 border-t border-line bg-surface/95 pb-[env(safe-area-inset-bottom)] shadow-[0_-6px_20px_-10px_rgb(28_23_20/0.18)] backdrop-blur-sm md:hidden"
            >
                {[
                    {
                        key: 'tables',
                        Icon: LayoutGrid,
                        label: 'Tables',
                        on: () => {
                            closeSheets();
                            setFloorOpen(true);
                        },
                        active: floorOpen,
                        disabled: orderType !== 'dine_in',
                    },
                    {
                        key: 'menu',
                        Icon: Utensils,
                        label: 'Menu',
                        on: closeSheets,
                        active: !floorOpen && !billOpen && !heldOpen,
                    },
                    {
                        key: 'held',
                        Icon: Clock,
                        label: readyHeld ? `${readyHeld} ready` : 'Held',
                        badge: heldOrders.length,
                        hot: readyHeld > 0,
                        on: () => {
                            closeSheets();
                            setHeldOpen(true);
                        },
                        active: heldOpen,
                    },
                    {
                        key: 'bill',
                        Icon: Receipt,
                        label: count > 0 ? rupee(grandTotal) : 'Bill',
                        badge: count,
                        on: () => {
                            closeSheets();
                            setBillOpen(true);
                        },
                        active: billOpen,
                        tnum: count > 0,
                    },
                ].map(({ key, Icon, label, badge, on, active, disabled, tnum, hot }) => (
                    <button
                        type="button"
                        key={key}
                        onClick={on}
                        disabled={disabled}
                        className={cn(
                            'relative flex min-h-[3.75rem] flex-col items-center justify-center gap-0.5 px-1 py-1.5 text-[11px] font-semibold transition disabled:opacity-30',
                            hot ? 'text-emerald-600' : active ? 'text-brand-600' : 'text-stone-500',
                        )}
                    >
                        {active && (
                            <span className="absolute inset-x-5 top-0 h-0.5 rounded-full bg-brand-500" />
                        )}
                        <span className="relative">
                            <Icon className="h-[22px] w-[22px]" aria-hidden="true" />
                            {badge > 0 && (
                                <span
                                    className={cn(
                                        'tnum absolute -right-2.5 -top-1.5 flex h-4 min-w-4 items-center justify-center rounded-full px-1 text-[9px] font-bold text-white',
                                        hot ? 'bg-emerald-500' : 'bg-brand-500',
                                    )}
                                >
                                    {badge}
                                </span>
                            )}
                        </span>
                        <span className={cn('max-w-full truncate', tnum && 'tnum font-bold text-ink')}>
                            {label}
                        </span>
                    </button>
                ))}
            </nav>
            <Sheet open={billOpen} onClose={() => setBillOpen(false)} title="Bill">
                <div className="h-[75dvh]">{billPanel}</div>
            </Sheet>
            <Sheet open={floorOpen} onClose={() => setFloorOpen(false)} title="Tables">
                <div className="max-h-[70vh] overflow-auto">{floorPanel}</div>
            </Sheet>
            <Sheet open={heldOpen} onClose={() => setHeldOpen(false)} title="Held bills">
                <div className="max-h-[70vh] space-y-2 overflow-auto">
                    {heldOrders.length === 0 && (
                        <div className="py-6 text-center text-sm text-stone-400">No held bills</div>
                    )}
                    {heldOrders.map((o) => (
                        <button
                            type="button"
                            key={o.id}
                            onClick={() => {
                                loadBill(o);
                                setHeldOpen(false);
                                if (window.matchMedia('(max-width: 767px)').matches) setBillOpen(true);
                            }}
                            className="flex w-full items-center justify-between gap-2 rounded-xl border border-stone-200 bg-white px-3 py-2.5 text-left hover:border-brand-300"
                        >
                            <span className="min-w-0">
                                <span className="flex flex-wrap items-center gap-1.5">
                                    <span className="font-semibold">
                                        #{o.id} · {o.items.reduce((n, i) => n + i.qty, 0)} items
                                    </span>
                                    {(() => {
                                        const ready = o.kitchen_status === 'ready';
                                        const prep = o.fulfillment_status === 'preparing';
                                        return (
                                            <span
                                                className={cn(
                                                    'rounded px-1.5 py-0.5 text-[10px] font-bold uppercase',
                                                    ready
                                                        ? 'bg-emerald-100 text-emerald-700'
                                                        : prep
                                                          ? 'bg-amber-100 text-amber-700'
                                                          : 'bg-stone-100 text-stone-500',
                                                )}
                                            >
                                                {ready ? '✓ Ready' : prep ? 'Preparing' : 'In kitchen'}
                                            </span>
                                        );
                                    })()}
                                </span>
                                {o.channel === 'online' ? (
                                    <span className="mt-0.5 inline-block rounded bg-brand-100 px-1.5 py-0.5 text-[10px] font-bold uppercase text-brand-700">
                                        Online · {o.service || 'pickup'}
                                        {o.payment_mode === 'upi' ? ' · UPI' : ' · pay now'}
                                    </span>
                                ) : (
                                    <span className="ml-0.5 text-xs capitalize text-stone-400">
                                        {o.type.replace('_', ' ')}
                                    </span>
                                )}
                            </span>
                            <span className="tnum shrink-0 font-bold">{rupee(o.total)}</span>
                        </button>
                    ))}
                </div>
            </Sheet>

            {/* Previous orders — today's paid/void bills, newest first */}
            <Sheet open={historyOpen} onClose={() => setHistoryOpen(false)} title="Previous orders">
                <div className="max-h-[70vh] space-y-2 overflow-auto">
                    {history.length === 0 && (
                        <div className="py-6 text-center text-sm text-stone-400">
                            No completed orders today yet
                        </div>
                    )}
                    {history.map((o) => (
                        <button
                            type="button"
                            key={o.id}
                            onClick={() => openHistoryBill(o)}
                            className="flex w-full items-center justify-between gap-2 rounded-xl border border-stone-200 bg-white px-3 py-2.5 text-left transition hover:border-brand-300 active:scale-[.99]"
                        >
                            <span className="min-w-0">
                                <span className="flex flex-wrap items-center gap-1.5">
                                    <span className="font-semibold">
                                        {o.table ? `Table ${o.table.name}` : `#${o.id}`}
                                    </span>
                                    <span
                                        className={cn(
                                            'rounded px-1.5 py-0.5 text-[10px] font-bold uppercase',
                                            o.status === 'void'
                                                ? 'bg-red-100 text-red-600'
                                                : 'bg-emerald-100 text-emerald-700',
                                        )}
                                    >
                                        {o.status === 'void' ? 'Void' : 'Paid'}
                                    </span>
                                </span>
                                <span className="mt-0.5 block text-xs capitalize text-stone-400">
                                    {new Date(o.created_at).toLocaleTimeString('en-IN', {
                                        hour: '2-digit',
                                        minute: '2-digit',
                                    })}{' '}
                                    · {o.type.replace('_', ' ')}
                                    {o.payment_mode ? ` · ${o.payment_mode.toUpperCase()}` : ''}
                                </span>
                            </span>
                            <span className="tnum shrink-0 font-bold">{rupee(o.total)}</span>
                        </button>
                    ))}
                </div>
            </Sheet>

            {/* Previous order bill — reprint via the same /orders/{id}/receipt path the live bill uses */}
            <Sheet
                open={!!historyBill}
                onClose={() => setHistoryBill(null)}
                title={historyBill ? `Bill #${historyBill.id}` : 'Bill'}
            >
                {historyBill && (
                    <div>
                        <div className="mb-2 flex items-center justify-between text-sm">
                            <span className="font-semibold text-stone-500">
                                {historyBill.table
                                    ? `Table ${historyBill.table.name}`
                                    : historyBill.type.replace('_', ' ')}
                            </span>
                            <span
                                className={cn(
                                    'rounded px-1.5 py-0.5 text-[10px] font-bold uppercase',
                                    historyBill.status === 'void'
                                        ? 'bg-red-100 text-red-600'
                                        : 'bg-emerald-100 text-emerald-700',
                                )}
                            >
                                {historyBill.status === 'void' ? 'Void' : 'Paid'}
                            </span>
                        </div>
                        <div className="max-h-[35vh] space-y-1 overflow-auto rounded-lg border border-stone-100 p-2">
                            {historyBill.items.map((it) => (
                                <div key={it.id} className="flex items-center justify-between gap-2 text-sm">
                                    <span className="min-w-0 truncate text-ink">
                                        {it.qty} × {it.name}
                                    </span>
                                    <span className="tnum shrink-0 font-semibold">
                                        {rupee(it.line_total)}
                                    </span>
                                </div>
                            ))}
                        </div>
                        <div className="tnum mt-2 space-y-0.5 text-[13px]">
                            <div className="flex justify-between text-stone-500">
                                <span>Sub Total</span>
                                <span>{rupee(historyBill.subtotal)}</span>
                            </div>
                            <div className="flex justify-between text-stone-500">
                                <span>GST</span>
                                <span>{rupee(historyBill.tax)}</span>
                            </div>
                            {/* Display-layer cap, same as receipt.blade.php — never shrinks the stored value. */}
                            {Math.min(Number(historyBill.discount), Number(historyBill.subtotal)) > 0 && (
                                <div className="flex justify-between font-semibold text-emerald-600">
                                    <span>Discount</span>
                                    <span>
                                        −
                                        {rupee(
                                            Math.min(
                                                Number(historyBill.discount),
                                                Number(historyBill.subtotal),
                                            ),
                                        )}
                                    </span>
                                </div>
                            )}
                            <div className="mt-1.5 flex items-baseline justify-between rounded-xl bg-brand-50 px-3 py-2 ring-1 ring-inset ring-brand-100">
                                <span className="font-display text-sm font-bold text-brand-900">Total</span>
                                <span className="tnum text-xl font-extrabold text-brand-700">
                                    {rupee(historyBill.total)}
                                </span>
                            </div>
                        </div>
                        <a
                            href={`/orders/${historyBill.id}/receipt`}
                            target="_blank"
                            rel="noreferrer"
                            className="mt-3 flex items-center justify-center gap-2 rounded-xl bg-ink py-3 text-sm font-bold text-white shadow-card transition duration-200 hover:bg-stone-800 active:scale-95"
                        >
                            <Printer className="h-4 w-4" aria-hidden="true" />
                            Print bill
                        </a>
                    </div>
                )}
            </Sheet>

            {/* Account / navigation menu */}
            <Sheet open={menuOpen} onClose={() => setMenuOpen(false)} title="Menu">
                <div className="space-y-1.5">
                    <button
                        type="button"
                        onClick={() => {
                            clearBill();
                            setMenuOpen(false);
                        }}
                        className="flex w-full items-center gap-3 rounded-xl border border-line bg-surface px-3 py-3 text-left font-semibold text-ink shadow-soft hover:border-brand-300 active:scale-[.98]"
                    >
                        <Plus className="h-5 w-5 text-brand-500" />
                        New order
                    </button>
                    <a
                        href="/floor"
                        className="flex w-full items-center gap-3 rounded-xl border border-line bg-surface px-3 py-3 text-left font-semibold text-ink shadow-soft hover:border-brand-300 active:scale-[.98]"
                    >
                        <LayoutGrid className="h-5 w-5 text-brand-500" />
                        Floor screen
                    </a>
                    <button
                        type="button"
                        onClick={() => {
                            setMenuOpen(false);
                            setHeldOpen(true);
                        }}
                        className="flex w-full items-center gap-3 rounded-xl border border-line bg-surface px-3 py-3 text-left font-semibold text-ink shadow-soft hover:border-brand-300 active:scale-[.98]"
                    >
                        <Clock className="h-5 w-5 text-brand-500" />
                        Held bills
                        {heldOrders.length > 0 && (
                            <span className="tnum ml-auto rounded-full bg-amber-100 px-2 py-0.5 text-xs font-bold text-amber-700">
                                {heldOrders.length}
                            </span>
                        )}
                    </button>
                    <button
                        type="button"
                        onClick={() => {
                            setMenuOpen(false);
                            openHistory();
                        }}
                        className="flex w-full items-center gap-3 rounded-xl border border-line bg-surface px-3 py-3 text-left font-semibold text-ink shadow-soft hover:border-brand-300 active:scale-[.98]"
                    >
                        <History className="h-5 w-5 text-brand-500" />
                        Previous orders
                    </button>
                    <a
                        href="/"
                        className="flex w-full items-center gap-3 rounded-xl border border-line bg-surface px-3 py-3 text-left font-semibold text-ink shadow-soft hover:border-brand-300 active:scale-[.98]"
                    >
                        <ArrowRight className="h-5 w-5 text-brand-500" />
                        Switch role
                    </a>
                    <AppSwitcher variant="row" />
                    <InstallButton variant="row" />
                    <form method="POST" action="/logout" className="pt-1">
                        <input type="hidden" name="_token" value={csrf} />
                        <button
                            type="submit"
                            className="flex w-full items-center gap-3 rounded-xl border border-red-200 bg-red-50 px-3 py-3 text-left font-semibold text-red-600 hover:bg-red-100 active:scale-[.98]"
                        >
                            <LogOut className="h-5 w-5" />
                            Log out
                        </button>
                    </form>
                </div>
            </Sheet>

            {/* UPI */}
            <Sheet open={!!pay} onClose={() => setPay(null)} title="Scan to pay · UPI">
                {pay && (
                    <div className="text-center">
                        <div className="text-[11px] font-bold uppercase tracking-widest text-stone-400">
                            Amount due
                        </div>
                        <div className="tnum text-3xl font-extrabold text-ink">{rupee(pay.amount)}</div>
                        <div className="mx-auto my-4 flex h-[240px] w-[240px] items-center justify-center rounded-2xl border border-stone-200 bg-white p-2 shadow-md">
                            {qr ? (
                                <img src={qr} alt="UPI QR" width={224} height={224} />
                            ) : (
                                <ScanLine className="h-10 w-10 animate-pulse text-stone-300" />
                            )}
                        </div>
                        <div className="mb-4 inline-flex items-center gap-1.5 rounded-full bg-stone-100 px-3 py-1 text-xs font-semibold text-stone-500">
                            <Smartphone className="h-3.5 w-3.5" />
                            {UPI_ID}
                        </div>
                        <a
                            href={pay.uri}
                            className="mb-3 flex items-center justify-center gap-1.5 font-semibold text-brand-600 underline sm:hidden"
                        >
                            <ExternalLink className="h-4 w-4" />
                            Open in UPI app
                        </a>
                        <div className="grid grid-cols-3 gap-2">
                            <Button variant="ghost" size="lg" disabled={busyAny} onClick={() => setPay(null)}>
                                Cancel
                            </Button>
                            <Button
                                variant="success"
                                size="lg"
                                className="col-span-2"
                                disabled={busyAny}
                                onClick={() => {
                                    const f = pay.onConfirm;
                                    setPay(null);
                                    f();
                                }}
                            >
                                {busyAny ? (
                                    <RefreshCw className="h-5 w-5 animate-spin" />
                                ) : (
                                    <CheckCircle2 className="h-5 w-5" />
                                )}
                                Received
                            </Button>
                        </div>
                    </div>
                )}
            </Sheet>

            {/* Cash tendered/change — display step only; the settle call always sends
                the full total as cash, unchanged by what's entered here. */}
            <Sheet open={!!cashTender} onClose={() => setCashTender(null)} title="Cash payment">
                {cashTender &&
                    (() => {
                        const tendered = Number(cashTender.tendered || 0);
                        const change = Math.max(0, tendered - cashTender.amount);
                        const valid = cashTender.tendered !== '' && tendered >= cashTender.amount;
                        const doConfirm = () => {
                            if (!valid) return;
                            const f = cashTender.onConfirm;
                            setCashTender(null);
                            f();
                        };
                        return (
                            <div className="text-center">
                                <div className="text-[11px] font-bold uppercase tracking-widest text-stone-400">
                                    Amount due
                                </div>
                                <div className="tnum text-3xl font-extrabold text-ink">
                                    {rupee(cashTender.amount)}
                                </div>
                                <label className="mt-4 block text-xs font-bold uppercase tracking-wider text-stone-400">
                                    Tendered
                                </label>
                                <input
                                    value={cashTender.tendered}
                                    onChange={(e) =>
                                        setCashTender((c) => ({ ...c, tendered: e.target.value }))
                                    }
                                    onFocus={(e) => e.target.select()}
                                    onKeyDown={(e) => {
                                        if (e.key === 'Enter') doConfirm();
                                    }}
                                    inputMode="decimal"
                                    placeholder="0"
                                    className="tnum mt-1.5 w-full rounded-xl border border-stone-200 px-3 py-3 text-center text-2xl font-bold outline-none focus:border-brand-400"
                                />
                                <div className="tnum mt-3 flex items-baseline justify-between rounded-xl bg-emerald-50 px-3 py-2 ring-1 ring-inset ring-emerald-100">
                                    <span className="font-display text-sm font-bold text-emerald-900">
                                        Change due
                                    </span>
                                    <span className="text-2xl font-extrabold text-emerald-700">
                                        {rupee(change)}
                                    </span>
                                </div>
                                <div className="mt-4 grid grid-cols-3 gap-2">
                                    <Button
                                        variant="ghost"
                                        size="lg"
                                        disabled={busyAny}
                                        onClick={() => setCashTender(null)}
                                    >
                                        Cancel
                                    </Button>
                                    <Button
                                        variant="success"
                                        size="lg"
                                        className="col-span-2"
                                        disabled={busyAny || !valid}
                                        onClick={doConfirm}
                                    >
                                        {busyAny ? (
                                            <RefreshCw className="h-5 w-5 animate-spin" />
                                        ) : (
                                            <CheckCircle2 className="h-5 w-5" />
                                        )}
                                        Confirm
                                    </Button>
                                </div>
                            </div>
                        );
                    })()}
            </Sheet>

            {/* Manage */}
            <Sheet
                open={manageOpen}
                onClose={() => setManageOpen(false)}
                title={
                    active
                        ? `Manage · ${active.table ? `Table ${active.table.name}` : `#${active.id}`}`
                        : 'Manage'
                }
            >
                <div className="space-y-4">
                    <div>
                        <div className="mb-1 flex items-center justify-between">
                            <label className="block text-xs font-bold uppercase tracking-wider text-stone-400">
                                Discount
                            </label>
                            <div className="inline-flex rounded-lg bg-stone-100 p-0.5">
                                <button
                                    type="button"
                                    onClick={() => setDiscountMode('flat')}
                                    className={cn(
                                        'rounded px-2 py-0.5 text-[11px] font-bold transition',
                                        discountMode === 'flat'
                                            ? 'bg-white text-ink shadow-sm'
                                            : 'text-stone-500',
                                    )}
                                >
                                    ₹
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setDiscountMode('percent')}
                                    className={cn(
                                        'rounded px-2 py-0.5 text-[11px] font-bold transition',
                                        discountMode === 'percent'
                                            ? 'bg-white text-ink shadow-sm'
                                            : 'text-stone-500',
                                    )}
                                >
                                    %
                                </button>
                            </div>
                        </div>
                        <div className="flex gap-2">
                            {discountMode === 'flat' ? (
                                <input
                                    value={discountInput}
                                    onChange={(e) => setDiscountInput(e.target.value)}
                                    inputMode="decimal"
                                    placeholder="0"
                                    className="min-w-0 flex-1 rounded-xl border border-stone-200 px-3 py-2.5 text-sm outline-none focus:border-brand-400"
                                />
                            ) : (
                                <input
                                    value={discountPercent}
                                    onChange={(e) => setDiscountPercent(e.target.value)}
                                    inputMode="decimal"
                                    placeholder="0"
                                    className="min-w-0 flex-1 rounded-xl border border-stone-200 px-3 py-2.5 text-sm outline-none focus:border-brand-400"
                                />
                            )}
                            <Button variant="dark" size="md" onClick={applyDiscount} disabled={busyAny}>
                                {isBusy('discount') ? (
                                    <RefreshCw className="h-4 w-4 animate-spin" />
                                ) : (
                                    <Percent className="h-4 w-4" />
                                )}
                                Apply
                            </Button>
                        </div>
                        {discountMode === 'percent' && Number(discountPercent) > 0 && (
                            <div className="tnum mt-1 text-xs font-semibold text-stone-500">
                                {discountPercent}% of {rupee(totals.sub)} = −
                                {rupee(round2((totals.sub * Number(discountPercent)) / 100))}
                            </div>
                        )}
                    </div>
                    <div>
                        <label className="mb-1 block text-xs font-bold uppercase tracking-wider text-stone-400">
                            Transfer to table
                        </label>
                        <div className="flex gap-2">
                            <select
                                value={transferTo}
                                onChange={(e) => setTransferTo(e.target.value)}
                                className="min-w-0 flex-1 rounded-xl border border-stone-200 bg-white px-3 py-2.5 text-sm"
                            >
                                <option value="">Select…</option>
                                {tables.map((t) => (
                                    <option key={t.id} value={t.id}>
                                        {t.name}
                                    </option>
                                ))}
                            </select>
                            <Button
                                variant="dark"
                                size="md"
                                onClick={transferTable}
                                disabled={!transferTo || busyAny}
                            >
                                {isBusy('transfer') ? (
                                    <RefreshCw className="h-4 w-4 animate-spin" />
                                ) : (
                                    <ArrowRightLeft className="h-4 w-4" />
                                )}
                                Move
                            </Button>
                        </div>
                    </div>
                    <div>
                        <label className="mb-1 block text-xs font-bold uppercase tracking-wider text-stone-400">
                            Merge into bill
                        </label>
                        <div className="flex gap-2">
                            <select
                                value={mergeTarget}
                                onChange={(e) => setMergeTarget(e.target.value)}
                                className="min-w-0 flex-1 rounded-xl border border-stone-200 bg-white px-3 py-2.5 text-sm"
                            >
                                <option value="">Select…</option>
                                {openOrders
                                    .filter((o) => o.id !== active?.id)
                                    .map((o) => (
                                        <option key={o.id} value={o.id}>
                                            {o.table ? `Table ${o.table.name}` : `#${o.id}`} ·{' '}
                                            {rupee(o.total)}
                                        </option>
                                    ))}
                            </select>
                            <Button
                                variant="dark"
                                size="md"
                                onClick={mergeBill}
                                disabled={!mergeTarget || busyAny}
                            >
                                {isBusy('merge') ? (
                                    <RefreshCw className="h-4 w-4 animate-spin" />
                                ) : (
                                    <Combine className="h-4 w-4" />
                                )}
                                Merge
                            </Button>
                        </div>
                    </div>
                    {cart.filter((l) => l.existing).length > 1 && (
                        <div>
                            <label className="mb-1 block text-xs font-bold uppercase tracking-wider text-stone-400">
                                Split — move items to a new bill
                            </label>
                            <div className="max-h-40 space-y-1 overflow-auto">
                                {cart
                                    .filter((l) => l.existing)
                                    .map((l) => {
                                        const id = Number(l.key.slice(2));
                                        const on = splitSel.has(id);
                                        return (
                                            <button
                                                type="button"
                                                key={l.key}
                                                onClick={() =>
                                                    setSplitSel((s) => {
                                                        const n = new Set(s);
                                                        on ? n.delete(id) : n.add(id);
                                                        return n;
                                                    })
                                                }
                                                className={cn(
                                                    'flex w-full items-center justify-between rounded-lg border px-3 py-2 text-sm transition',
                                                    on
                                                        ? 'border-brand-400 bg-brand-50 text-brand-700'
                                                        : 'border-stone-200 text-stone-600',
                                                )}
                                            >
                                                <span className="truncate">
                                                    {on ? '✓ ' : ''}
                                                    {l.name} × {l.qty}
                                                </span>
                                                <span className="tnum shrink-0">
                                                    {rupee(l.price * l.qty)}
                                                </span>
                                            </button>
                                        );
                                    })}
                            </div>
                            <Button
                                variant="dark"
                                size="md"
                                className="mt-2 w-full"
                                onClick={splitBill}
                                disabled={!splitSel.size || busyAny}
                            >
                                {isBusy('split') ? (
                                    <RefreshCw className="h-4 w-4 animate-spin" />
                                ) : (
                                    <Split className="h-4 w-4" />
                                )}
                                Move {splitSel.size} to new bill
                            </Button>
                        </div>
                    )}
                    {active && kots.length > 0 && (
                        <div>
                            <label className="mb-1 block text-xs font-bold uppercase tracking-wider text-stone-400">
                                KOTs — reprint or cancel
                            </label>
                            <div className="space-y-1">
                                {kots.map((k) => (
                                    <div
                                        key={k.id}
                                        className={cn(
                                            'flex items-center gap-2 rounded-lg border px-3 py-2 text-sm',
                                            k.status === 'cancelled'
                                                ? 'border-stone-200 bg-stone-50'
                                                : 'border-stone-200',
                                        )}
                                    >
                                        <span
                                            className={cn(
                                                'font-semibold',
                                                k.status === 'cancelled' && 'text-stone-400 line-through',
                                            )}
                                        >
                                            #{active.id}-{k.seq}
                                        </span>
                                        {k.course && (
                                            <span className="rounded bg-stone-100 px-1.5 py-0.5 text-[10px] font-bold uppercase text-stone-500">
                                                {k.course}
                                            </span>
                                        )}
                                        <span className="text-xs text-stone-400">
                                            {k.items} item{k.items === 1 ? '' : 's'}
                                        </span>
                                        {k.status === 'cancelled' && (
                                            <span className="text-[10px] font-bold uppercase text-red-400">
                                                Cancelled
                                            </span>
                                        )}
                                        <div className="ml-auto flex shrink-0 gap-1.5">
                                            <button
                                                type="button"
                                                onClick={() => window.open(`/kots/${k.id}`, '_blank')}
                                                className="rounded bg-stone-100 px-2 py-1 text-[11px] font-semibold text-stone-600 hover:bg-stone-200"
                                            >
                                                Reprint
                                            </button>
                                            {k.status !== 'cancelled' && (
                                                <button
                                                    type="button"
                                                    onClick={() => cancelKot(k.id)}
                                                    disabled={busyAny}
                                                    className="flex items-center gap-1 rounded bg-red-50 px-2 py-1 text-[11px] font-semibold text-red-500 hover:bg-red-100 disabled:opacity-40"
                                                >
                                                    {isBusy(`cancelKot:${k.id}`) && (
                                                        <RefreshCw className="h-3 w-3 animate-spin" />
                                                    )}
                                                    Cancel
                                                </button>
                                            )}
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}
                    <Button
                        variant="outline"
                        size="lg"
                        className="w-full"
                        onClick={() => {
                            setManageOpen(false);
                            pressSettle('nc');
                        }}
                        disabled={!cart.length || busyAny}
                    >
                        {isBusy('settle:nc') && <RefreshCw className="h-4 w-4 animate-spin" />}Settle
                        Complimentary (NC)
                    </Button>
                    <div className="border-t border-stone-200 pt-4">
                        <label className="mb-1 block text-xs font-bold uppercase tracking-wider text-red-400">
                            Void bill
                        </label>
                        <input
                            value={voidReason}
                            onChange={(e) => setVoidReason(e.target.value)}
                            placeholder="Reason (optional)"
                            className="mb-2 w-full rounded-xl border border-stone-200 px-3 py-2.5 text-sm outline-none focus:border-red-400"
                        />
                        <Button
                            variant="danger"
                            size="lg"
                            className="w-full"
                            onClick={voidOrder}
                            disabled={busyAny}
                        >
                            {isBusy('void') ? (
                                <RefreshCw className="h-5 w-5 animate-spin" />
                            ) : (
                                <Ban className="h-5 w-5" />
                            )}
                            Void bill
                        </Button>
                    </div>
                </div>
            </Sheet>
        </div>
    );
}

initPwaInstall();
createRoot(document.getElementById('pos')).render(<App />);
