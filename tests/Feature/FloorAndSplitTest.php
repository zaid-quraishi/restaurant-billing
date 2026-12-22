<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\RestaurantTable;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

// Two open bills on one table (a split for separate payment) must both show on the floor, a
// split may not land on another table's bill, and every bill line carries is_veg.
class FloorAndSplitTest extends TestCase
{
    use RefreshDatabase;

    // The owner passes every role gate.
    private function actingAsOwner(): User
    {
        $user = User::factory()->create(['role' => 'owner']);
        $this->actingAs($user);

        return $user;
    }

    private function menuItem(bool $veg = true, ?string $name = null): MenuItem
    {
        $cat = Category::create(['name' => 'Mains', 'station' => 'Kitchen', 'is_active' => true]);

        return MenuItem::create([
            'category_id' => $cat->id,
            'name' => $name ?? ($veg ? 'Paneer Tikka' : 'Chicken Tikka'),
            'price' => 200, 'gst_rate' => 5, 'is_veg' => $veg,
        ]);
    }

    private function table(string $name = 'T1'): RestaurantTable
    {
        return RestaurantTable::create(['name' => $name, 'is_active' => true]);
    }

    public function test_split_without_table_id_stays_on_source_table_and_floor_shows_both_bills(): void
    {
        $item = $this->menuItem();
        $table = $this->table();
        $this->actingAsOwner();

        $order = $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'table_id' => $table->id,
            'payment_mode' => null,
            'items' => [
                ['menu_item_id' => $item->id, 'qty' => 1],
                ['menu_item_id' => $item->id, 'qty' => 1],
            ],
        ])->assertStatus(201)->json();

        $itemIds = collect($order['items'])->pluck('id')->all();
        $this->assertCount(2, $itemIds);

        $split = $this->postJson("/api/orders/{$order['id']}/split", [
            'item_ids' => [$itemIds[0]],
        ])->assertOk()->json();

        // Both bills stay on the same table: split for separate payment.
        $this->assertSame($table->id, $split['source']['table_id']);
        $this->assertSame($table->id, $split['split']['table_id']);
        $this->assertSame('open', $split['source']['status']);
        $this->assertSame('open', $split['split']['status']);

        $floor = $this->getJson('/api/floor')->assertOk()->json();
        $entry = collect($floor)->firstWhere('id', $table->id);

        $this->assertNotNull($entry, 'table missing from /api/floor entirely');
        $this->assertTrue($entry['occupied']);
        $this->assertSame(2, $entry['open_bills'], 'second open bill silently dropped');
    }

    public function test_split_onto_a_different_occupied_table_is_rejected_with_422(): void
    {
        $item = $this->menuItem();
        $tableA = $this->table('T1');
        $tableB = $this->table('T2');
        $this->actingAsOwner();

        $orderA = $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'table_id' => $tableA->id,
            'payment_mode' => null,
            'items' => [['menu_item_id' => $item->id, 'qty' => 1], ['menu_item_id' => $item->id, 'qty' => 1]],
        ])->assertStatus(201)->json();

        // Table B already has its own unrelated open bill.
        $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'table_id' => $tableB->id,
            'payment_mode' => null,
            'items' => [['menu_item_id' => $item->id, 'qty' => 1]],
        ])->assertStatus(201);

        $itemId = $orderA['items'][0]['id'];

        $res = $this->postJson("/api/orders/{$orderA['id']}/split", [
            'item_ids' => [$itemId],
            'table_id' => $tableB->id,
        ])->assertStatus(422);

        $this->assertStringContainsString('already has an open bill', $res->json('message'));
    }

    public function test_split_onto_a_different_free_table_is_allowed(): void
    {
        $item = $this->menuItem();
        $tableA = $this->table('T1');
        $tableB = $this->table('T2');
        $this->actingAsOwner();

        $orderA = $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'table_id' => $tableA->id,
            'payment_mode' => null,
            'items' => [['menu_item_id' => $item->id, 'qty' => 1], ['menu_item_id' => $item->id, 'qty' => 1]],
        ])->assertStatus(201)->json();

        $itemId = $orderA['items'][0]['id'];

        $split = $this->postJson("/api/orders/{$orderA['id']}/split", [
            'item_ids' => [$itemId],
            'table_id' => $tableB->id,
        ])->assertOk()->json();

        $this->assertSame($tableB->id, $split['split']['table_id']);
    }

    // Two open bills on one table: the floor groups them, "ready" reflects either one, and the
    // primary bill is the most recently opened, which is also the one a new round is appended to.
    public function test_ready_reflects_any_open_bill_and_primary_is_most_recent(): void
    {
        $this->actingAsOwner();
        $table = $this->table('T3');

        $older = Order::create([
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'channel' => 'store',
            'table_id' => $table->id,
            'status' => 'open',
            'kitchen_status' => 'pending',
            'subtotal' => 100, 'tax' => 5, 'total' => 105,
        ]);
        $newer = Order::create([
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'channel' => 'store',
            'table_id' => $table->id,
            'status' => 'open',
            'kitchen_status' => 'ready',
            'subtotal' => 60, 'tax' => 3, 'total' => 63,
        ]);

        $floor = $this->getJson('/api/floor')->assertOk()->json();
        $row = collect($floor)->firstWhere('id', $table->id);

        $this->assertNotNull($row, 'table missing from /api/floor response');
        $this->assertTrue($row['occupied']);
        $this->assertSame(2, $row['open_bills']);
        $this->assertSame($newer->id, $row['order_id'], 'the most recently opened bill is the primary one shown');
        $this->assertTrue($row['ready'], "ready must reflect ANY of the table's open bills being ready");
    }

    public function test_show_and_store_return_is_veg_per_item(): void
    {
        $veg = $this->menuItem(true);
        $nonVeg = $this->menuItem(false);
        $table = $this->table();
        $this->actingAsOwner();

        $order = $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'table_id' => $table->id,
            'payment_mode' => null,
            'items' => [
                ['menu_item_id' => $veg->id, 'qty' => 1],
                ['menu_item_id' => $nonVeg->id, 'qty' => 1],
            ],
        ])->assertStatus(201)->json();

        // store()'s own response already carries is_veg...
        $byMenuItem = collect($order['items'])->keyBy('menu_item_id');
        $this->assertTrue((bool) $byMenuItem[$veg->id]['is_veg']);
        $this->assertFalse((bool) $byMenuItem[$nonVeg->id]['is_veg']);

        // ...and so does show(), which is what captain's table-hydrate hits.
        $shown = $this->getJson("/api/orders/{$order['id']}")->assertOk()->json();
        $byMenuItem = collect($shown['items'])->keyBy('menu_item_id');
        $this->assertTrue((bool) $byMenuItem[$veg->id]['is_veg']);
        $this->assertFalse((bool) $byMenuItem[$nonVeg->id]['is_veg']);
    }
}
