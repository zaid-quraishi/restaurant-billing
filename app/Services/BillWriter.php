<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Ingredient;
use App\Models\Kot;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Notifications\LowStockReached;
use Illuminate\Support\Facades\DB;

// The arithmetic and the side effects of a bill, shared by the till and the storefront.
//
// Every method expects to run inside the caller's transaction, on an order the caller has
// just created or holds a row lock on.
class BillWriter
{
    public function __construct(private readonly OwnerNotifier $notifier) {}

    /**
     * Sends a batch of items to the kitchen as one ticket, adds them to the bill and takes
     * their ingredients out of stock.
     *
     * @param  array<int, array{menu_item_id: int, item_variation_id?: int|null, qty: int}>  $items
     */
    public function fireRound(Order $order, array $items, ?string $course = null, ?string $uuid = null): Kot
    {
        $kot = $order->kots()->create([
            'seq' => $order->kots()->count() + 1,
            'uuid' => $uuid,
            'course' => $course ?: null,
            'status' => 'printed',
        ]);

        $menu = MenuItem::with(['category', 'recipeItems', 'variations'])
            ->whereIn('id', collect($items)->pluck('menu_item_id')->unique())
            // Guests can only order what the storefront shows; the till may sell anything.
            ->when($order->channel === 'online', fn ($q) => $q->where('is_active', true)
                ->whereHas('category', fn ($c) => $c->where('is_active', true)))
            ->get()
            ->keyBy('id');

        $now = now();
        $rows = [];
        $used = [];

        foreach ($items as $line) {
            $item = $menu->get($line['menu_item_id']);
            abort_if($item === null, 422, 'One of these dishes is no longer available.');

            // An item with variations has no price of its own, so one must be chosen: never
            // fall back to the base price because the client left it out.
            $variation = null;
            if ($item->variations->isNotEmpty() || ! empty($line['item_variation_id'])) {
                $variation = $item->variations->firstWhere('id', (int) ($line['item_variation_id'] ?? 0));
                abort_if($variation === null, 422, "Choose a variation for {$item->name}.");
            }

            $price = (float) ($variation?->price ?? $item->price);
            $qty = (int) $line['qty'];

            // Usage per unit is stored on the line, so giving stock back later does not
            // depend on what the recipe says by then.
            $usage = [];
            foreach ($item->recipeItems as $ingredient) {
                $id = $ingredient->ingredient_id;
                $usage[$id] = ($usage[$id] ?? 0) + (float) $ingredient->qty;
                $used[$id] = ($used[$id] ?? 0) + (float) $ingredient->qty * $qty;
            }

            $rows[] = [
                'order_id' => $order->id,
                'kot_id' => $kot->id,
                'menu_item_id' => $item->id,
                'item_variation_id' => $variation?->id,
                'name' => $item->name.($variation ? " ({$variation->name})" : ''),
                'station' => $item->category?->station ?? 'Kitchen',
                'unit_price' => $price,
                'gst_rate' => (float) $item->gst_rate,
                'qty' => $qty,
                'line_total' => round($price * $qty, 2),
                'stock_usage' => $usage ? json_encode($usage) : null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        OrderItem::insert($rows);
        $this->takeFromStock($used);

        // The order is cooking again. A stale "ready" flag would make the kitchen screen
        // hide the new round.
        $order->update(['kitchen_status' => 'pending', 'ready_stations' => []]);

        return $kot;
    }

    /**
     * Derives subtotal, tax and total from the lines on the bill.
     *
     * CGST Act Sec 15(3)(a): a discount on the invoice reduces the value of supply, so each
     * line is taxed on its share of the discounted goods value. The discount is capped at the
     * goods value for the computation only; the amount the cashier entered is never
     * overwritten, or cancelling a line would shrink it for good.
     */
    public function recompute(Order $order): void
    {
        $order->load('items');

        $subtotal = round($order->items->sum(fn (OrderItem $line): float => (float) $line->line_total), 2);
        $discount = min((float) $order->discount, $subtotal);
        $ratio = $subtotal > 0 ? ($subtotal - $discount) / $subtotal : 0.0;
        $tax = $this->tax($order, $ratio);

        $order->update([
            'subtotal' => $subtotal,
            'tax' => $tax,
            'total' => max(0, round($subtotal - $discount + $tax, 2)),
        ]);
    }

    /** What the guest would pay without any discount. */
    public function fullValue(Order $order): float
    {
        return round((float) $order->subtotal + $this->tax($order, 1.0), 2);
    }

    /** Books the payment and awards loyalty: 1 point per ₹100, nothing on a no-charge bill. */
    public function markPaid(Order $order, string $mode): void
    {
        $points = $order->customer_id && $mode !== 'nc' ? (int) floor((float) $order->total / 100) : 0;

        $order->update([
            'status' => 'paid',
            'payment_mode' => $mode,
            'paid_at' => now(),
            // Kept on the order, so a void takes back exactly this many.
            'points_awarded' => $points,
        ]);

        if ($points > 0) {
            Customer::whereKey($order->customer_id)->increment('loyalty_points', $points);
        }
    }

    private function tax(Order $order, float $ratio): float
    {
        return round($order->items->sum(
            fn (OrderItem $line): float => round((float) $line->line_total * $ratio * (float) $line->gst_rate / 100, 2),
        ), 2);
    }

    /** @param array<int, float> $used ingredient id => quantity */
    private function takeFromStock(array $used): void
    {
        // Always in the same order: two rounds that share ingredients would otherwise be able
        // to deadlock.
        ksort($used);

        $low = [];
        foreach ($used as $id => $qty) {
            $row = DB::selectOne(
                'update ingredients set stock = stock - ?, updated_at = ? where id = ?
                 returning id, name, unit, stock, low_stock_threshold, is_active',
                [$qty, now(), $id],
            );

            // Alert when the level crosses the threshold, not while it stays below it, or a
            // depleted ingredient would alert on every order for the rest of the day.
            $threshold = (float) $row->low_stock_threshold;
            if ($row->is_active && $threshold > 0 && (float) $row->stock <= $threshold && (float) $row->stock + $qty > $threshold) {
                $low[] = (new Ingredient)->newFromBuilder((array) $row);
            }
        }

        // After commit: in Postgres a failed insert aborts the whole transaction, so an alert
        // must not be able to take the round down with it.
        DB::afterCommit(function () use ($low): void {
            foreach ($low as $ingredient) {
                $this->notifier->notifyOwners(LowStockReached::for($ingredient));
            }
        });
    }
}
