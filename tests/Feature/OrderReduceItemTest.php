<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Ingredient;
use App\Models\Kot;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\RecipeItem;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Livewire\DatabaseNotifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

// Taking single units off a fired line.
class OrderReduceItemTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->create(['role' => $role]);
        $this->actingAs($user);

        return $user;
    }

    // Menu item wired to a RecipeItem(qty 2) on an Ingredient(stock 100), plus the
    // cashier who'll fire/reduce the bill.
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

    public function test_reducing_qty_restores_only_those_units_then_removing_the_rest_clears_the_line(): void
    {
        $item = $this->seedMenuItem();
        $this->actingAsRole('cashier');

        // Fire qty 3 => ingredient decremented by 2 * 3 = 6 (100 -> 94).
        $order = $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'payment_mode' => null,
            'items' => [['menu_item_id' => $item->id, 'qty' => 3]],
        ])->assertStatus(201)->json();
        $lineId = $order['items'][0]['id'];
        $this->assertEqualsWithDelta(94.0, $this->stockFor($item), 0.001);

        // (a) Reduce by 1 => line qty 3 -> 2, line_total recomputed, stock restores
        // exactly 2 units (2 * 1) back to 96, order recomputed for the new qty.
        $res = $this->postJson("/api/orders/{$order['id']}/items/{$lineId}/reduce", ['qty' => 1])
            ->assertOk()->json();
        $this->assertEqualsWithDelta(96.0, $this->stockFor($item), 0.001);
        $line = collect($res['items'])->firstWhere('id', $lineId);
        $this->assertSame(2, $line['qty']);
        $this->assertEqualsWithDelta(500.0, (float) $line['line_total'], 0.001); // 250 * 2
        $this->assertEqualsWithDelta(500.0, (float) $res['subtotal'], 0.001);

        // (b) Reducing by at least the remaining quantity removes the line and restores the rest.
        $this->postJson("/api/orders/{$order['id']}/items/{$lineId}/reduce", ['qty' => 5])
            ->assertOk();
        $this->assertDatabaseMissing('order_items', ['id' => $lineId, 'cancelled_at' => null]);
        $this->assertSame(3, (int) Order::find($order['id'])->removedItems()->sum('qty'), 'every removed unit is on record');
        $this->assertEqualsWithDelta(100.0, $this->stockFor($item), 0.001);
    }

    public function test_reduce_on_a_paid_order_is_rejected(): void
    {
        $item = $this->seedMenuItem();
        $this->actingAsRole('cashier');

        $order = $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'payment_mode' => 'cash',
            'items' => [['menu_item_id' => $item->id, 'qty' => 3]],
        ])->assertStatus(201)->json();
        $lineId = $order['items'][0]['id'];

        $this->postJson("/api/orders/{$order['id']}/items/{$lineId}/reduce", ['qty' => 1])
            ->assertStatus(422);

        // Untouched: qty and stock stay exactly as the paid bill left them.
        $this->assertDatabaseHas('order_items', ['id' => $lineId, 'qty' => 3]);
        $this->assertEqualsWithDelta(94.0, $this->stockFor($item), 0.001);
    }

    // EnsureRole redirects a user with the wrong role to their own screen, for JSON requests too.
    public function test_reduce_as_kitchen_role_is_rejected(): void
    {
        $item = $this->seedMenuItem();
        $this->actingAsRole('cashier');
        $order = $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'payment_mode' => null,
            'items' => [['menu_item_id' => $item->id, 'qty' => 3]],
        ])->assertStatus(201)->json();
        $lineId = $order['items'][0]['id'];

        $this->actingAsRole('kitchen');
        $this->postJson("/api/orders/{$order['id']}/items/{$lineId}/reduce", ['qty' => 1])
            ->assertStatus(302);

        $this->assertDatabaseHas('order_items', ['id' => $lineId, 'qty' => 3]);
        $this->assertEqualsWithDelta(94.0, $this->stockFor($item), 0.001);
    }

    /** A cashier fires five units, then takes two of them off. */
    private function reducedOrder(): array
    {
        $item = $this->seedMenuItem();
        $this->actingAsRole('cashier');
        $order = $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'payment_mode' => null,
            'items' => [['menu_item_id' => $item->id, 'qty' => 5]],
        ])->assertStatus(201)->json();
        $this->postJson("/api/orders/{$order['id']}/items/{$order['items'][0]['id']}/reduce", ['qty' => 2])->assertOk();

        return $order;
    }

    // A saved notification is not enough: the panel's bell lists only rows in its own format.
    public function test_the_owner_sees_the_removal_in_the_bell(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $order = $this->reducedOrder();

        $this->actingAs($owner);
        Filament::setCurrentPanel('admin');
        $bell = Livewire::test(DatabaseNotifications::class);
        $this->assertSame(1, $bell->instance()->getUnreadNotificationsCount());
        $bell->set('isOpen', true)->assertSee('removed from bill')->assertSee("/admin/orders/{$order['id']}");
    }

    public function test_a_reprinted_ticket_leaves_out_what_was_removed(): void
    {
        $this->reducedOrder();
        $kot = Kot::sole();

        $this->get("/kots/{$kot->id}")->assertOk()->assertSee('3 items');
        $this->postJson("/api/kots/{$kot->id}/cancel")->assertOk();
        $this->get("/kots/{$kot->id}")->assertOk()->assertSee('5 items');
    }
}
