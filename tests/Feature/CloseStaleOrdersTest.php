<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\RecipeItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\TestCase;

// An abandoned in-store tab must eventually void itself, so it stops absorbing every later
// round fired on that table. Online pre-orders can legitimately stay open longer.
class CloseStaleOrdersTest extends TestCase
{
    use RefreshDatabase;

    private function makeOrder(string $channel, \DateTimeInterface $createdAt): Order
    {
        $o = Order::create([
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'channel' => $channel,
            'status' => 'open',
            'subtotal' => 100, 'tax' => 5, 'total' => 105,
        ]);
        $o->forceFill(['created_at' => $createdAt])->save();

        return $o->fresh();
    }

    public function test_close_stale_voids_old_store_bills_but_spares_fresh_and_online(): void
    {
        $staleStore = $this->makeOrder('store', now()->subHours(13));
        $freshStore = $this->makeOrder('store', now()->subHours(2));
        $staleOnline = $this->makeOrder('online', now()->subHours(13));

        Artisan::call('orders:close-stale');

        $staleStore->refresh();
        $this->assertSame('void', $staleStore->status);
        $this->assertNotNull($staleStore->voided_at);
        $this->assertStringStartsWith('auto:', (string) $staleStore->void_reason);

        $freshStore->refresh();
        $this->assertSame('open', $freshStore->status, '2h-old store bill must not be touched');

        $staleOnline->refresh();
        $this->assertSame('open', $staleOnline->status, 'online channel must be exempt from auto-void');
    }

    // Stock is decremented when a round fires, paid or not, so an auto-voided tab has to give it
    // back exactly like a manual void.
    public function test_close_stale_restores_stock_decremented_by_a_fired_kot(): void
    {
        $ingredient = Ingredient::create(['name' => 'Cheese', 'unit' => 'g', 'stock' => 100, 'is_active' => true]);
        $cat = Category::create(['name' => 'Mains', 'is_active' => true]);
        $menuItem = MenuItem::create(['category_id' => $cat->id, 'name' => 'Pizza', 'price' => 250, 'gst_rate' => 5, 'is_active' => true]);
        RecipeItem::create(['menu_item_id' => $menuItem->id, 'ingredient_id' => $ingredient->id, 'qty' => 2]);

        $item = $menuItem;

        $this->actingAs(User::factory()->create(['role' => 'cashier']));

        // Fire qty 3 => ingredient decremented by 2 * 3 = 6 (100 -> 94).
        $order = $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'payment_mode' => null,
            'items' => [['menu_item_id' => $item->id, 'qty' => 3]],
        ])->assertStatus(201)->json();

        Order::whereKey($order['id'])->update(['created_at' => now()->subHours(13)]);
        $this->assertEqualsWithDelta(94.0, (float) RecipeItem::where('menu_item_id', $item->id)->first()->ingredient->stock, 0.001);

        Artisan::call('orders:close-stale');

        $this->assertSame('void', Order::find($order['id'])->status);
        $this->assertEqualsWithDelta(100.0, (float) RecipeItem::where('menu_item_id', $item->id)->first()->ingredient->stock, 0.001, 'close stale restores kot stock expected=100.0');
    }
}
