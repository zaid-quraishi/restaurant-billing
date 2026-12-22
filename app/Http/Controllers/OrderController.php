<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Kot;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Setting;
use App\Notifications\ItemsRemoved;
use App\Notifications\LargeDiscountApplied;
use App\Services\BillWriter;
use App\Services\OrderVoidService;
use App\Services\OwnerNotifier;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OrderController extends Controller
{
    public function __construct(
        private readonly BillWriter $bills,
        private readonly OrderVoidService $voidService,
        private readonly OwnerNotifier $notifier,
    ) {}

    // Max lines per bill/round and max qty per line — a sane cap against a
    // malformed or malicious payload trying to create an absurdly large bill.
    private const MAX_ITEMS = 50;

    private const MAX_QTY = 100;

    private const MAX_AMOUNT = 9_999_999;

    // Create an order. payment_mode set (till/QSR) => paid now; null (waiter) => open.
    public function store(Request $request)
    {
        $data = $request->validate([
            'uuid' => ['required', 'uuid'],
            'type' => ['required', 'in:dine_in,takeaway'],
            'table_id' => ['nullable', 'integer', 'exists:restaurant_tables,id'],
            'payment_mode' => ['nullable', 'in:cash,upi,card,nc'],
            'discount' => ['nullable', 'numeric', 'min:0', 'max:'.self::MAX_AMOUNT],
            'course' => ['nullable', 'string', 'max:40'],
            'customer' => ['nullable', 'array'],
            'customer.name' => ['nullable', 'string', 'max:120'],
            'customer.phone' => ['nullable', 'string', 'max:20'],
            'items' => ['required', 'array', 'min:1', 'max:'.self::MAX_ITEMS],
            'items.*.menu_item_id' => ['required', 'integer', 'exists:menu_items,id'],
            'items.*.item_variation_id' => ['nullable', 'integer', 'exists:item_variations,id'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:'.self::MAX_QTY],
        ]);

        if ($replay = $this->replayed($data['uuid'])) {
            return $replay;
        }

        // payment_mode/discount settle the bill immediately — waiters only send to
        // the kitchen, they don't take payment. Without this, a waiter could hit
        // this endpoint directly (bypassing the captain UI, which never sends these
        // fields) and mark their own order paid with a full discount.
        abort_if(
            (! empty($data['payment_mode']) || ! empty($data['discount']))
                && ! in_array(auth()->user()->role, ['cashier', 'owner'], true),
            403,
            'Only a cashier can settle payment or apply a discount.'
        );

        $paid = ! empty($data['payment_mode']);

        // One shared open bill per table: an open dine-in send (from either the
        // waiter or the cashier) appends to the table's running order instead of
        // creating a second, orphaned one. Doesn't touch takeaway/immediately-paid
        // orders, and split() deliberately makes its own second open order.
        $shared = $data['type'] === 'dine_in' && ! empty($data['table_id']) && ! $paid;

        $kot = null;

        $write = function () use ($data, $paid, $shared, &$kot) {
            if ($shared) {
                // Serialises two simultaneous first rounds, so they cannot both see "no open
                // bill yet" and each create one. A row lock cannot do this: there is no row
                // to lock yet.
                $this->lockTable((int) $data['table_id']);

                // The row lock makes a concurrent settle or void win outright: once it has
                // committed, this no longer finds an open bill and starts a new one.
                $open = Order::where('status', 'open')
                    ->where('channel', 'store')
                    ->where('table_id', $data['table_id'])
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->first();

                if ($open) {
                    // Checked again now that the table is locked: the same request may have
                    // been in flight twice.
                    if ($kot = Kot::where('uuid', $data['uuid'])->first()) {
                        return $kot->order;
                    }

                    $kot = $this->bills->fireRound($open, $data['items'], $data['course'] ?? null, $data['uuid']);
                    $this->attachCustomer($open, $data['customer'] ?? null);
                    $this->bills->recompute($open);

                    return $open;
                }
            }

            $new = Order::create([
                'uuid' => $data['uuid'],
                'type' => $data['type'],
                'channel' => 'store',
                'table_id' => $data['table_id'] ?? null,
                'created_by' => auth()->id(),
                'discount' => $data['discount'] ?? 0,
                'discount_by' => empty($data['discount']) ? null : auth()->id(),
                'status' => 'open',
            ]);
            $kot = $this->bills->fireRound($new, $data['items'], $data['course'] ?? null, $data['uuid']);
            $this->attachCustomer($new, $data['customer'] ?? null);
            $this->bills->recompute($new);
            if ($paid) {
                $this->bills->markPaid($new, $data['payment_mode']);
            }

            return $new;
        };

        try {
            $order = DB::transaction($write);
        } catch (UniqueConstraintViolationException $e) {
            // Two copies of the same request at once: the unique uuid let exactly one
            // through, and the other returns that bill.
            return $this->replayed($data['uuid']) ?? throw $e;
        }

        $created = $order->wasRecentlyCreated;
        if ($created && $order->payment_mode === 'nc') {
            $this->alertDiscount($order, $this->bills->fullValue($order), noCharge: true);
        } elseif ($created) {
            $this->alertDiscount($order, min((float) $order->discount, (float) $order->subtotal));
        }

        return $this->bill($order, $kot->id, $created ? 201 : 200);
    }

    // Open bills for the POS/captain floor and bill lists.
    public function openOrders()
    {
        return Order::where('status', 'open')
            ->with(['items', 'table', 'customer'])
            ->orderBy('id')
            ->get();
    }

    // Cashier history: today's completed (paid/void) in-store orders, newest first.
    // Reprinting reuses the /orders/{order}/receipt route + the show() endpoint below —
    // neither checks order status, so a settled or voided bill loads/prints the same way.
    public function history()
    {
        return Order::where('channel', 'store')
            ->whereIn('status', ['paid', 'void'])
            // Timestamps store IST wall-clock (app.timezone = Asia/Kolkata), so the
            // window is computed in the same frame and not converted to UTC.
            // Window on the moment the bill was CLOSED (paid_at / voided_at), not
            // created_at: a bill opened 23:00 and settled 00:30 must still show in
            // the drawer after midnight — it was just settled, whatever calendar
            // day it was opened on. created_at is the last-resort fallback only.
            ->whereBetween(DB::raw('COALESCE(paid_at, voided_at, created_at)'), [now('Asia/Kolkata')->startOfDay(), now('Asia/Kolkata')->endOfDay()])
            ->with('table')
            ->orderByDesc('id')
            ->get();
    }

    // The cashier reprints paid and voided bills through this too, so status is not
    // restricted for them. A waiter only ever needs the open bill on a table.
    public function show(Order $order)
    {
        abort_if(
            auth()->user()->role === 'waiter' && ($order->status !== 'open' || $order->channel !== 'store'),
            404,
        );

        return $this->bill($order);
    }

    // Extra round: append items to an open order and re-fire the KOT. Accepts an
    // optional client kot_uuid so a replayed request (e.g. captain's offline queue
    // retrying after a flaky connection) doesn't double-fire the same round.
    public function addItems(Request $request, Order $order)
    {
        abort_if($order->channel !== 'store', 404);

        $data = $request->validate([
            'course' => ['nullable', 'string', 'max:40'],
            'kot_uuid' => ['nullable', 'uuid'],
            'items' => ['required', 'array', 'min:1', 'max:'.self::MAX_ITEMS],
            'items.*.menu_item_id' => ['required', 'integer', 'exists:menu_items,id'],
            'items.*.item_variation_id' => ['nullable', 'integer', 'exists:item_variations,id'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:'.self::MAX_QTY],
        ]);

        // The ticket may have moved to another bill since, so answer with the bill it is on.
        if (! empty($data['kot_uuid']) && $replay = $this->replayed($data['kot_uuid'])) {
            return $replay;
        }

        $kot = null;
        try {
            DB::transaction(function () use ($order, $data, &$kot) {
                // A concurrent settle or void wins outright: never add a round, and its stock
                // usage, to a bill that was just paid or cancelled.
                $locked = $this->lockOpenOrder($order, 'Bill is not open.');

                $kot = $this->bills->fireRound($locked, $data['items'], $data['course'] ?? null, $data['kot_uuid'] ?? null);
                $this->bills->recompute($locked);
            });
        } catch (UniqueConstraintViolationException $e) {
            return $this->replayed($data['kot_uuid'] ?? $order->uuid) ?? throw $e;
        }

        return $this->bill($order, $kot->id);
    }

    // Cashier takes payment on an open order.
    public function settle(Request $request, Order $order)
    {
        abort_if($order->channel !== 'store', 404);

        $data = $request->validate([
            'payment_mode' => ['required', 'in:cash,upi,card,nc'],
            'customer' => ['nullable', 'array'],
            'customer.name' => ['nullable', 'string', 'max:120'],
            'customer.phone' => ['nullable', 'string', 'max:20'],
        ]);

        // No client-sent total is accepted: the amount is what recompute() stored.
        $settled = DB::transaction(function () use ($order, $data) {
            // Two concurrent settles (double tap, second device, offline retry) must book
            // the payment and award loyalty exactly once: the loser finds no open row.
            $locked = $this->lockOpenOrder($order, 'Order already settled.');

            $this->attachCustomer($locked, $data['customer'] ?? null);
            $this->bills->markPaid($locked, $data['payment_mode']);

            return $locked;
        });

        // "No charge" waives the whole bill, whatever discount was on it already.
        if ($data['payment_mode'] === 'nc') {
            $this->alertDiscount($settled, $this->bills->fullValue($settled), noCharge: true);
        }

        return $this->bill($settled);
    }

    // Bill-level discount on an open order.
    public function discount(Request $request, Order $order)
    {
        abort_if($order->channel !== 'store', 404);
        $data = $request->validate(['discount' => ['required', 'numeric', 'min:0', 'max:'.self::MAX_AMOUNT]]);

        DB::transaction(function () use ($order, $data) {
            // Without the lock, a discount that raced a settle would rewrite the total of a
            // bill that was already paid.
            $locked = $this->lockOpenOrder($order);

            $locked->discount = $data['discount'];
            $locked->discount_by = auth()->id();
            $this->bills->recompute($locked);
        });

        $this->alertDiscount($order, (float) $data['discount']);

        return $this->bill($order);
    }

    // Every way of knocking money off a bill as a whole ends here: discount(), a discount
    // sent with a new bill, and "no charge". Always recorded for the owners; the threshold
    // only decides whether it is also pushed or mailed. Removing single lines has its own
    // alert, see removeUnits(). Call after commit.
    private function alertDiscount(Order $order, float $amount, bool $noCharge = false): void
    {
        if ($amount > 0) {
            $this->notifier->notifyOwners(new LargeDiscountApplied(
                (int) $order->getKey(),
                $amount,
                auth()->user()?->name,
                $noCharge,
                belowThreshold: $amount <= (float) Setting::current()->discount_alert_threshold,
            ));
        }
    }

    // Void / cancel an order (restores stock). Stays cross-channel on purpose — it's
    // a safe cancel, not a money-booking action, and stays symmetric with the online
    // depletion at KOT fire. Records who voided it and reverses any loyalty points the
    // bill earned, so a settle-then-void round trip can't farm free points.
    public function void(Request $request, Order $order)
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        abort_if($order->status === 'void', 422, 'Already void.');
        // A settled bill has already booked revenue and (if paid) awarded loyalty —
        // voiding it reverses both, so only the owner can override a cashier's
        // settle. An open bill stays cashier-voidable (no money booked yet).
        abort_if($order->status === 'paid' && $request->user()->role !== 'owner', 403, 'Only the owner can void a settled bill.');

        $this->voidService->void($order, $data['reason'] ?? null, auth()->id(), $request->user()->role === 'owner');

        return $this->bill($order);
    }

    // Remove one line from an open bill (restores its stock).
    public function voidItem(Order $order, OrderItem $item)
    {
        return $this->removeUnits($order, $item, null);
    }

    // Take N units off a fired line. Taking all of them removes the line.
    public function reduceItem(Request $request, Order $order, OrderItem $item)
    {
        $data = $request->validate(['qty' => ['required', 'integer', 'min:1', 'max:'.self::MAX_QTY]]);

        return $this->removeUnits($order, $item, (int) $data['qty']);
    }

    // Removed units stay on record as a cancelled line with the name of who removed them,
    // and the owners are told when that was not an owner. Otherwise serving ten, removing
    // nine and settling for one would leave no trace.
    private function removeUnits(Order $order, OrderItem $item, ?int $units)
    {
        abort_if($order->channel !== 'store' || $item->order_id !== $order->id, 404);

        $removed = DB::transaction(function () use ($order, $item, $units) {
            $locked = $this->lockOpenOrder($order, 'Can only edit open bills.');

            // $item was bound before the lock. Of two concurrent requests the loser still
            // holds the old copy, and must not restore the same stock again.
            $line = OrderItem::whereKey($item->getKey())->whereNull('cancelled_at')->first();
            abort_if($line === null, 422, 'Item already removed.');

            $left = (int) $line->qty - ($units ?? (int) $line->qty);
            if ($left > 0) {
                $line->update(['qty' => $left, 'line_total' => round((float) $line->unit_price * $left, 2)]);
                $line = $line->replicate();
                $line->qty = $units;
                $line->line_total = round((float) $line->unit_price * $units, 2);
            }

            $this->cancelLines(collect([$line]));
            $this->bills->recompute($locked);

            return $line;
        });

        $this->alertRemoved($order, "{$removed->qty} × {$removed->name}", (float) $removed->line_total);

        return $this->bill($order);
    }

    /** @param Collection<int, OrderItem> $lines */
    private function cancelLines(Collection $lines): void
    {
        $this->voidService->restoreStock($lines);
        foreach ($lines as $line) {
            $line->cancelled_at = now();
            $line->cancelled_by = auth()->id();
            $line->save();
        }
    }

    private function alertRemoved(Order $order, string $what, float $value): void
    {
        if (auth()->user()->role !== 'owner' && $value > 0) {
            $this->notifier->notifyOwners(new ItemsRemoved((int) $order->getKey(), $what, $value, auth()->user()->name));
        }
    }

    // Move an open bill to another table.
    public function transfer(Request $request, Order $order)
    {
        abort_if($order->channel !== 'store', 404);
        $data = $request->validate(['table_id' => ['required', 'integer', 'exists:restaurant_tables,id']]);

        DB::transaction(function () use ($order, $data) {
            // Table before bill, the same order as store(), so the two cannot deadlock.
            $this->lockTable((int) $data['table_id']);
            $locked = $this->lockOpenOrder($order);
            $this->abortIfOccupied((int) $data['table_id'], $locked);

            $locked->update(['table_id' => $data['table_id']]);
        });

        return $this->bill($order);
    }

    // Merge this open bill's items into another open bill; this one is voided.
    public function merge(Request $request, Order $order)
    {
        abort_if($order->channel !== 'store', 404);
        $data = $request->validate(['into' => ['required', 'integer', 'exists:orders,id']]);
        $targetId = (int) $data['into'];
        abort_if($order->id === $targetId, 422, 'Cannot merge a bill into itself.');

        $target = null;
        DB::transaction(function () use ($order, $targetId, &$target) {
            // Lock both rows in a fixed (ascending id) order so two concurrent merges
            // that reference each other (A into B, B into A) can't deadlock, and so a
            // concurrent settle()/void() on either bill loses the race cleanly instead
            // of half-completing a merge against a bill that just changed status.
            $locked = Order::whereIn('id', [$order->id, $targetId])
                ->where('channel', 'store')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $source = $locked->get($order->id);
            $target = $locked->get($targetId);
            abort_if($source === null || $target === null, 404);
            abort_if($source->status !== 'open' || $target->status !== 'open', 422, 'Both bills must be open.');

            OrderItem::where('order_id', $source->id)->update(['order_id' => $target->id]);
            // Every item moves, so every ticket moves with it. Without this, cancelling one
            // of those KOTs later would hit the voided source order and be refused.
            Kot::where('order_id', $source->id)->update(['order_id' => $target->id]);
            $target->update([
                'kitchen_status' => 'pending',
                'ready_stations' => [],
                // A discount was promised to the guest, so it follows the items. The sum
                // may exceed the merged bill: recompute() caps it.
                'discount' => (float) $source->discount + (float) $target->discount,
            ]);
            $this->bills->recompute($target);
            // Not OrderVoidService: the items moved, so there is no stock or loyalty to
            // give back.
            $source->update([
                'status' => 'void',
                'void_reason' => 'merged into #'.$target->id,
                'void_by' => auth()->id(),
                'voided_at' => now(),
            ]);
        });

        return $this->bill($target);
    }

    // Split selected items off an open bill into a new open bill.
    public function split(Request $request, Order $order)
    {
        abort_if($order->channel !== 'store', 404);
        $data = $request->validate([
            'item_ids' => ['required', 'array', 'min:1'],
            'item_ids.*' => ['integer'],
            'table_id' => ['nullable', 'integer', 'exists:restaurant_tables,id'],
        ]);

        $new = DB::transaction(function () use ($order, $data) {
            $target = (int) ($data['table_id'] ?? 0);
            if ($target) {
                $this->lockTable($target);
            }
            $locked = $this->lockOpenOrder($order);

            $items = $locked->items()->whereIn('id', $data['item_ids'])->get();
            abort_if($items->isEmpty(), 422, 'No matching items.');
            abort_if($items->count() >= $locked->items()->count(), 422, 'Leave at least one item on the original bill.');

            // Without a table the new bill stays on the same one ("split for separate
            // payment"). A different table must be free, exactly as in transfer().
            if ($target && $target !== $locked->table_id) {
                $this->abortIfOccupied($target, $locked);
            }

            // The discount was promised on the whole bill, so each half keeps the share that
            // belongs to its goods.
            $moved = (float) $items->sum('line_total');
            $goods = (float) $locked->items()->sum('line_total');
            $share = $goods > 0 ? round((float) $locked->discount * $moved / $goods, 2) : 0.0;
            $locked->discount = round((float) $locked->discount - $share, 2);

            $new = Order::create([
                'uuid' => (string) Str::uuid(),
                'type' => $locked->type,
                'channel' => $locked->channel,
                'table_id' => $data['table_id'] ?? $locked->table_id,
                'created_by' => $locked->created_by,
                'discount' => $share,
                'discount_by' => $share > 0 ? $locked->discount_by : null,
                'status' => 'open',
                'kitchen_status' => 'ready', // items were already cooked on the source bill
            ]);

            // Re-point the moved items' KOTs so a later cancel/reprint acts on the
            // bill that owns the item now. A KOT whose every live item moved to the new
            // bill is reassigned wholesale; a KOT split across both bills (some
            // lines stay, some move) is cloned so each bill gets its own slip for
            // its share — the source keeps the original for what it still owns.
            $itemIds = $items->pluck('id');
            $newKotFor = [];
            foreach ($items->groupBy('kot_id') as $kotId => $movedItems) {
                if (! $kotId) {
                    continue;
                }
                $kot = Kot::find($kotId);
                if (! $kot) {
                    continue;
                }
                $stillOnSource = $kot->items()
                    ->whereNull('cancelled_at')
                    ->whereNotIn('id', $movedItems->pluck('id'))
                    ->exists();

                if (! $stillOnSource) {
                    $kot->update(['order_id' => $new->id]);
                    $newKotFor[$kotId] = $kot->id;
                } else {
                    $clone = $new->kots()->create([
                        'seq' => $new->kots()->count() + 1,
                        'course' => $kot->course,
                        'status' => $kot->status,
                    ]);
                    $newKotFor[$kotId] = $clone->id;
                }
            }

            OrderItem::whereIn('id', $itemIds)->update(['order_id' => $new->id]);
            foreach ($newKotFor as $oldKotId => $newKotId) {
                OrderItem::whereIn('id', $itemIds)->where('kot_id', $oldKotId)->update(['kot_id' => $newKotId]);
            }

            $this->bills->recompute($new);
            $this->bills->recompute($locked);

            return $new;
        });

        return response()->json([
            'source' => $order->fresh()->load(['items', 'table']),
            'split' => $new->load(['items', 'table']),
        ]);
    }

    // List the KOTs fired on an order (for reprint / cancel in the till).
    public function kots(Order $order)
    {
        return $order->kots()
            ->withCount(['items as live_items' => fn ($q) => $q->whereNull('cancelled_at')])
            ->orderBy('seq')
            ->get()
            ->map(fn ($k) => [
                'id' => $k->id,
                'seq' => $k->seq,
                'course' => $k->course,
                'status' => $k->status,
                'items' => $k->live_items,
                'at' => $k->created_at,
            ]);
    }

    // Cancel a whole KOT: restore stock, drop its lines from the bill, keep the record.
    public function cancelKot(Kot $kot)
    {
        $order = $kot->order;
        abort_if($order->channel !== 'store', 404);

        $value = DB::transaction(function () use ($kot, $order) {
            // Also serialises a second cancel of the same ticket, which the fresh read below
            // then rejects.
            $locked = $this->lockOpenOrder($order);

            $freshKot = Kot::whereKey($kot->id)->first();
            abort_if($freshKot === null || $freshKot->status === 'cancelled', 422, 'KOT already cancelled.');

            $lines = $freshKot->items()->whereNull('cancelled_at')->get();
            $this->cancelLines($lines);
            $freshKot->update(['status' => 'cancelled']);
            $this->bills->recompute($locked);

            return (float) $lines->sum('line_total');
        });

        $this->alertRemoved($order, "kitchen ticket {$kot->seq}", $value);

        return response()->json([
            'order' => $order->fresh()->load(['items', 'table', 'customer']),
            'kot' => $kot->fresh(),
        ]);
    }

    // ---- helpers ----

    // The open order under a row lock, or a 422. Every endpoint that changes a bill goes
    // through here, so a concurrent settle or void always wins instead of being overwritten.
    private function lockOpenOrder(Order $order, string $message = 'Bill already settled.'): Order
    {
        $locked = Order::whereKey($order->getKey())->where('status', 'open')->lockForUpdate()->first();
        abort_if($locked === null, 422, $message);

        return $locked;
    }

    // Held until commit or rollback. Taken before any order row, everywhere.
    private function lockTable(int $tableId): void
    {
        DB::select('select pg_advisory_xact_lock(?::bigint)', [$tableId]);
    }

    // Needs lockTable() first, or two bills could both find the table free. Landing on an
    // occupied table would orphan one of the bills; merging is the right action there.
    private function abortIfOccupied(int $tableId, Order $except): void
    {
        abort_if(
            Order::where('status', 'open')
                ->where('channel', 'store')
                ->where('table_id', $tableId)
                ->whereKeyNot($except->getKey())
                ->exists(),
            422,
            'That table already has an open bill — merge the bills instead.',
        );
    }

    // The answer to a request that already went through, looked up by its idempotency key:
    // as a new bill, or as a round that landed on an existing one. The second also finds
    // rounds whose bill was settled, merged or split since.
    private function replayed(string $uuid): ?JsonResponse
    {
        $kot = Kot::where('uuid', $uuid)->first();
        $order = $kot?->order ?? Order::where('uuid', $uuid)->where('channel', 'store')->first();

        return $order ? $this->bill($order, $kot?->id) : null;
    }

    // One bill as the till and captain screens use it. Waiters do not get the guest's name
    // and phone number: looking those up is a cashier's job.
    private function bill(Order $order, ?int $lastKotId = null, int $status = 200): JsonResponse
    {
        $order = $order->fresh(['items.menuItem:id,is_veg', 'table', 'customer']);
        $order->items->each(fn (OrderItem $line) => $line
            ->setAttribute('is_veg', (bool) ($line->menuItem->is_veg ?? true))
            ->unsetRelation('menuItem'));

        if (auth()->user()->role === 'waiter') {
            $order->unsetRelation('customer')->makeHidden(['customer_id', 'address', 'notes']);
        }
        if ($lastKotId !== null) {
            $order->setAttribute('last_kot_id', $lastKotId);
        }

        return response()->json($order, $status);
    }

    private function attachCustomer(Order $order, ?array $c): void
    {
        if (! $c || empty($c['phone'])) {
            return;
        }
        $customer = Customer::firstOrCreate(['phone' => $c['phone']], ['name' => $c['name'] ?? null]);
        if (! empty($c['name']) && $customer->name !== $c['name']) {
            $customer->update(['name' => $c['name']]);
        }
        $order->update(['customer_id' => $customer->id]);
    }
}
