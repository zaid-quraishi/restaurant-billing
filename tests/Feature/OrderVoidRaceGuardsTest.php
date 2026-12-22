<?php

namespace Tests\Feature;

use App\Http\Controllers\OrderController;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\RecipeItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

// Two check-then-act races where the caller holds something it read before the lock: the
// order's status in the clean-up command, the order line in voidItem and reduceItem.
class OrderVoidRaceGuardsTest extends TestCase
{
    use RefreshDatabase;

    private function seedMenuItem(): MenuItem
    {
        $ingredient = Ingredient::create(['name' => 'Cheese', 'unit' => 'g', 'stock' => 100, 'is_active' => true]);
        $cat = Category::create(['name' => 'Mains', 'is_active' => true]);
        $item = MenuItem::create(['category_id' => $cat->id, 'name' => 'Pizza', 'price' => 250, 'gst_rate' => 5, 'is_active' => true]);
        RecipeItem::create(['menu_item_id' => $item->id, 'ingredient_id' => $ingredient->id, 'qty' => 2]);

        return $item;
    }

    private function stockFor(MenuItem $item): float
    {
        return (float) RecipeItem::where('menu_item_id', $item->id)->first()->ingredient->stock;
    }

    // orders:close-stale selects open bills, and void() re-reads each row under its lock. A bill
    // settled in between must be skipped, not voided. An Order::retrieved hook settles the row
    // right after the command's SELECT, so the command holds a stale "open" model.
    public function test_close_stale_skips_a_bill_settled_between_its_select_and_the_row_lock(): void
    {
        $menuItem = $this->seedMenuItem();

        $customer = Customer::create(['name' => 'Regular', 'phone' => '9999900001', 'loyalty_points' => 12]);

        $order = Order::create([
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'channel' => 'store',
            'status' => 'open',
            'customer_id' => $customer->id,
            'subtotal' => 750, 'tax' => 37.50, 'total' => 787.50,
            'points_awarded' => 7,
        ]);
        $order->items()->create([
            'menu_item_id' => $menuItem->id,
            'name' => 'Pizza', 'qty' => 3, 'unit_price' => 250, 'line_total' => 750,
        ]);
        $order->forceFill(['created_at' => now()->subHours(13)])->save();

        [$orderId, $customerId] = [$order->id, $customer->id];

        // The concurrent settle(): fires once, on the command's own hydration.
        $raced = false;
        Order::retrieved(function (Order $o) use ($orderId, &$raced) {
            if ($o->getKey() === $orderId && $o->status === 'open' && ! $raced) {
                $raced = true;
                Order::whereKey($orderId)->update(['status' => 'paid', 'payment_mode' => 'cash', 'paid_at' => now()]);
            }
        });

        Artisan::call('orders:close-stale');

        $this->assertTrue($raced, 'the race hook never fired — the test is not exercising the window');

        $order = Order::find($orderId);
        $this->assertSame('paid', $order->status, 'cron never voids a settled bill');
        $this->assertSame(7, (int) $order->points_awarded);
        $this->assertSame(12, (int) Customer::find($customerId)->loyalty_points, 'loyalty must not be clawed back');

        // Stock was never restored — the void never happened.
        $this->assertEqualsWithDelta(100.0, $this->stockFor($menuItem), 0.001);
    }

    // $item is bound before the order lock is taken. Of two concurrent requests the loser still
    // holds the old copy of the line, and must not restore its stock a second time.
    public function test_double_void_of_the_same_line_restores_its_stock_only_once(): void
    {
        $menuItem = $this->seedMenuItem();
        $user = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($user);

        // Fire qty 3 => 2 * 3 = 6 units consumed (100 -> 94).
        $order = $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'payment_mode' => null,
            'items' => [['menu_item_id' => $menuItem->id, 'qty' => 3]],
        ])->assertStatus(201)->json();
        $lineId = $order['items'][0]['id'];
        $this->assertEqualsWithDelta(94.0, $this->stockFor($menuItem), 0.001);

        $controller = app(OrderController::class);
        $orderModel = Order::findOrFail($order['id']);

        // Both "requests" bind the line while it still exists — the pre-lock read.
        $boundA = OrderItem::findOrFail($lineId);
        $boundB = OrderItem::findOrFail($lineId);

        $controller->voidItem($orderModel, $boundA);

        $status = null;
        try {
            $controller->voidItem($orderModel->fresh(), $boundB);
        } catch (HttpException $e) {
            $status = $e->getStatusCode();
        }
        $this->assertSame(422, $status, 'the losing request must be rejected, not re-run');

        // Restored exactly once: 94 + 6 = 100, not 106.
        $this->assertEqualsWithDelta(100.0, $this->stockFor($menuItem), 0.001, 'void item restores stock once');
    }

    // Same stale-row hazard through reduceItem: the loser must not take back units
    // the winner already returned.
    public function test_double_reduce_of_the_same_line_restores_stock_only_once(): void
    {
        $menuItem = $this->seedMenuItem();
        $user = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($user);

        $order = $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'payment_mode' => null,
            'items' => [['menu_item_id' => $menuItem->id, 'qty' => 3]],
        ])->assertStatus(201)->json();
        $lineId = $order['items'][0]['id'];

        $controller = app(OrderController::class);
        $orderModel = Order::findOrFail($order['id']);

        $boundA = OrderItem::findOrFail($lineId);
        $boundB = OrderItem::findOrFail($lineId);

        // Winner takes the whole line back (qty 3 >= 3 => line deleted, +6 stock).
        $controller->reduceItem(request()->merge(['qty' => 3]), $orderModel, $boundA);

        $status = null;
        try {
            $controller->reduceItem(request()->merge(['qty' => 3]), $orderModel->fresh(), $boundB);
        } catch (HttpException $e) {
            $status = $e->getStatusCode();
        }
        $this->assertSame(422, $status);

        $this->assertEqualsWithDelta(100.0, $this->stockFor($menuItem), 0.001, 'reduce item restores stock once');
    }
}
