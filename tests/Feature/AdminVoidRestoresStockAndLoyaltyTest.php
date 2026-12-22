<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\RecipeItem;
use App\Models\User;
use App\Services\OrderVoidService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

// The panel's Void actions go through OrderVoidService like the till, so voiding a paid bill
// restores its stock and takes back the loyalty points it earned.
class AdminVoidRestoresStockAndLoyaltyTest extends TestCase
{
    use RefreshDatabase;

    public function test_voiding_a_paid_order_from_admin_restores_stock_and_reverses_loyalty(): void
    {
        $ingredient = Ingredient::create(['name' => 'Cheese', 'unit' => 'g', 'stock' => 100, 'is_active' => true]);
        $cat = Category::create(['name' => 'Mains', 'is_active' => true]);
        $menuItem = MenuItem::create(['category_id' => $cat->id, 'name' => 'Pizza', 'price' => 250, 'gst_rate' => 5, 'is_active' => true]);
        RecipeItem::create(['menu_item_id' => $menuItem->id, 'ingredient_id' => $ingredient->id, 'qty' => 2]);

        $customer = Customer::create(['name' => 'Regular', 'phone' => '9999900000', 'loyalty_points' => 12]);

        // A bill that fired one KOT (qty 3 -> ingredient decremented 100 -> 94),
        // then was settled paid and awarded loyalty (floor(787.50/100) = 7).
        $order = Order::create([
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'channel' => 'store',
            'status' => 'paid',
            'customer_id' => $customer->id,
            'payment_mode' => 'cash',
            'paid_at' => now(),
            'subtotal' => 750, 'tax' => 37.50, 'total' => 787.50,
            'points_awarded' => 7,
        ]);
        $order->items()->create([
            'menu_item_id' => $menuItem->id,
            'name' => 'Pizza', 'station' => 'Kitchen',
            'unit_price' => 250, 'gst_rate' => 5, 'qty' => 3, 'line_total' => 750,
            'stock_usage' => [$ingredient->id => 2],
        ]);
        Ingredient::whereKey($ingredient->id)->decrement('stock', 6); // 100 -> 94
        $customer->increment('loyalty_points', 7); // 12 -> 19

        $this->actingAs(User::factory()->create(['role' => 'owner']));

        Livewire::test(ListOrders::class)
            ->callTableAction('void', $order, data: ['reason' => 'admin cleanup']);

        $order->refresh();
        $this->assertSame('void', $order->status);

        $this->assertEqualsWithDelta(100.0, (float) $ingredient->fresh()->stock, 0.001, 'admin void restores stock expected=100.0');
        $this->assertSame(19 - 7, $customer->fresh()->loyalty_points, 'admin void reverses loyalty expected=12');
        $this->assertSame(0, $order->points_awarded);
    }

    public function test_voiding_a_paid_order_from_the_order_detail_page_restores_stock_and_reverses_loyalty(): void
    {
        // The order page has its own Void action, separate from the table's.
        $ingredient = Ingredient::create(['name' => 'Cheese', 'unit' => 'g', 'stock' => 100, 'is_active' => true]);
        $cat = Category::create(['name' => 'Mains', 'is_active' => true]);
        $menuItem = MenuItem::create(['category_id' => $cat->id, 'name' => 'Pizza', 'price' => 250, 'gst_rate' => 5, 'is_active' => true]);
        RecipeItem::create(['menu_item_id' => $menuItem->id, 'ingredient_id' => $ingredient->id, 'qty' => 2]);

        $customer = Customer::create(['name' => 'Regular', 'phone' => '9999900000', 'loyalty_points' => 12]);

        $order = Order::create([
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'channel' => 'store',
            'status' => 'paid',
            'customer_id' => $customer->id,
            'payment_mode' => 'cash',
            'paid_at' => now(),
            'subtotal' => 750, 'tax' => 37.50, 'total' => 787.50,
            'points_awarded' => 7,
        ]);
        $order->items()->create([
            'menu_item_id' => $menuItem->id,
            'name' => 'Pizza', 'station' => 'Kitchen',
            'unit_price' => 250, 'gst_rate' => 5, 'qty' => 3, 'line_total' => 750,
            'stock_usage' => [$ingredient->id => 2],
        ]);
        Ingredient::whereKey($ingredient->id)->decrement('stock', 6); // 100 -> 94
        $customer->increment('loyalty_points', 7); // 12 -> 19

        $this->actingAs(User::factory()->create(['role' => 'owner']));

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->callAction('void', data: ['reason' => 'admin cleanup']);

        $order->refresh();
        $this->assertSame('void', $order->status);

        $this->assertEqualsWithDelta(100.0, (float) $ingredient->fresh()->stock, 0.001, 'view order void restores stock expected=100.0');
        $this->assertSame(19 - 7, $customer->fresh()->loyalty_points, 'view order void reverses loyalty expected=12');
        $this->assertSame(0, $order->points_awarded);
    }

    public function test_voiding_an_already_void_order_from_admin_is_rejected_not_double_processed(): void
    {
        $order = Order::create([
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'channel' => 'store',
            'status' => 'void',
            'void_reason' => 'first void',
            'voided_at' => now(),
            'subtotal' => 100, 'tax' => 5, 'total' => 105,
        ]);

        $this->actingAs(User::factory()->create(['role' => 'owner']));

        // Calling the service directly here (the action is hidden from an
        // already-void record via ->visible(), so this exercises the same
        // guard the table action relies on for a raced double-click).
        $this->expectException(HttpException::class);
        app(OrderVoidService::class)->void($order, 'second attempt', null, true);
    }
}
