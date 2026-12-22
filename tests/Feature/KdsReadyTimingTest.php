<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Kot;
use App\Models\MenuItem;
use App\Models\RestaurantTable;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

// A station can mark its own part ready, the whole order can be marked ready, and a new round
// puts it back to cooking.
class KdsReadyTimingTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->create(['role' => $role]);
        $this->actingAs($user);

        return $user;
    }

    public function test_ready_marks_one_station_then_all_then_refire_resets(): void
    {
        $grillCat = Category::create(['name' => 'Mains', 'station' => 'Grill', 'is_active' => true]);
        $barCat = Category::create(['name' => 'Drinks', 'station' => 'Bar', 'is_active' => true]);
        $grillItem = MenuItem::create(['category_id' => $grillCat->id, 'name' => 'Steak', 'price' => 300, 'gst_rate' => 5]);
        $barItem = MenuItem::create(['category_id' => $barCat->id, 'name' => 'Mojito', 'price' => 150, 'gst_rate' => 5]);
        $table = RestaurantTable::create(['name' => 'T7', 'is_active' => true]);

        // Cashier fires the initial bill with items on two stations.
        $this->actingAsRole('cashier');
        $order = $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'table_id' => $table->id,
            'payment_mode' => null,
            'items' => [
                ['menu_item_id' => $grillItem->id, 'qty' => 1],
                ['menu_item_id' => $barItem->id, 'qty' => 1],
            ],
        ])->assertStatus(201)->json();

        // Kitchen takes over from here.
        $this->actingAsRole('kitchen');

        // Partial: mark only Grill ready — order stays "pending" (Bar still cooking).
        $partial = $this->postJson("/api/orders/{$order['id']}/ready", ['station' => 'Grill', 'kot_ids' => Kot::pluck('id')])
            ->assertOk()->json();
        $this->assertSame(['Grill'], $partial['ready_stations']);
        $this->assertSame('pending', $partial['kitchen_status']);

        // Whole order: no station => everything ready.
        $full = $this->postJson("/api/orders/{$order['id']}/ready", ['kot_ids' => Kot::pluck('id')])
            ->assertOk()->json();
        $this->assertEqualsCanonicalizing(['Grill', 'Bar'], $full['ready_stations']);
        $this->assertSame('ready', $full['kitchen_status']);

        // Re-fire (another round hits the kitchen): both flags reset so KDS shows
        // the order as cooking again, not stale-ready.
        $this->actingAsRole('cashier');
        $refired = $this->postJson("/api/orders/{$order['id']}/items", [
            'items' => [['menu_item_id' => $grillItem->id, 'qty' => 1]],
        ])->assertOk()->json();

        $this->assertSame([], $refired['ready_stations']);
        $this->assertSame('pending', $refired['kitchen_status']);
    }
}
