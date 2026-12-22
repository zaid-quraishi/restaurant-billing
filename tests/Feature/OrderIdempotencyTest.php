<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Kot;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\RestaurantTable;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

// A client retry must never duplicate an order or a kitchen ticket: a replayed create, a
// replayed round, and a replayed create that landed as a new round on a table's open bill.
class OrderIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsCashier(): User
    {
        $user = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($user);

        return $user;
    }

    private function makeMenuItem(string $name, float $price = 100): MenuItem
    {
        $cat = Category::create(['name' => 'Mains', 'is_active' => true]);

        return MenuItem::create(['category_id' => $cat->id, 'name' => $name, 'price' => $price, 'gst_rate' => 5]);
    }

    private function makeTable(string $name = 'T1'): RestaurantTable
    {
        return RestaurantTable::create(['name' => $name, 'is_active' => true]);
    }

    // duplicate POST /api/orders with the same client uuid.
    public function test_duplicate_create_request_does_not_double_the_order(): void
    {
        $this->actingAsCashier();
        $item = $this->makeMenuItem('Paneer Tikka');
        $uuid = (string) Str::uuid();
        $body = [
            'uuid' => $uuid,
            'type' => 'takeaway',
            'payment_mode' => null,
            'items' => [['menu_item_id' => $item->id, 'qty' => 2]],
        ];

        $first = $this->postJson('/api/orders', $body)->assertStatus(201)->json();
        $second = $this->postJson('/api/orders', $body)->assertStatus(200)->json();

        $this->assertSame($first['id'], $second['id']);
        $this->assertSame(1, Order::count());
        $this->assertSame(2, (int) OrderItem::where('order_id', $first['id'])->where('menu_item_id', $item->id)->sum('qty'));
    }

    // duplicate POST /api/orders/{id}/items with the same kot_uuid.
    public function test_duplicate_add_items_request_does_not_double_the_kot(): void
    {
        $this->actingAsCashier();
        $table = $this->makeTable('T5');
        $itemA = $this->makeMenuItem('Dal Makhani');
        $itemB = $this->makeMenuItem('Butter Naan');

        $order = $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'table_id' => $table->id,
            'payment_mode' => null,
            'items' => [['menu_item_id' => $itemA->id, 'qty' => 1]],
        ])->assertStatus(201)->json();

        $kotUuid = (string) Str::uuid();
        $appendBody = ['kot_uuid' => $kotUuid, 'items' => [['menu_item_id' => $itemB->id, 'qty' => 3]]];

        $this->postJson("/api/orders/{$order['id']}/items", $appendBody)->assertOk();
        $this->postJson("/api/orders/{$order['id']}/items", $appendBody)->assertOk();

        $this->assertSame(1, Kot::where('order_id', $order['id'])->where('uuid', $kotUuid)->count());
        $this->assertSame(3, (int) OrderItem::where('order_id', $order['id'])->where('menu_item_id', $itemB->id)->sum('qty'));
    }

    // a replayed queued-create that routes to the SHARED-APPEND
    // branch (open bill already exists on that table) must dedupe on the create's
    // own uuid, tagged on the KOT it fires — not just on orders.uuid, since no
    // second Order row is ever created on this path.
    public function test_replayed_create_that_lands_as_shared_append_does_not_double_fire(): void
    {
        $this->actingAsCashier();
        $table = $this->makeTable('T6');
        $itemA = $this->makeMenuItem('Veg Biryani');
        $itemB = $this->makeMenuItem('Gulab Jamun');

        // First bill on the table.
        $created = $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'table_id' => $table->id,
            'payment_mode' => null,
            'items' => [['menu_item_id' => $itemA->id, 'qty' => 1]],
        ])->assertStatus(201)->json();

        // A second "create" for the same table — routes to shared-append since an
        // open store bill already exists there. Its own uuid (U2) is distinct from
        // the order's uuid, so the top-level orders.uuid guard does NOT catch a
        // replay of this specific request.
        $replayUuid = (string) Str::uuid();
        $replayBody = [
            'uuid' => $replayUuid,
            'type' => 'dine_in',
            'table_id' => $table->id,
            'payment_mode' => null,
            'items' => [['menu_item_id' => $itemB->id, 'qty' => 2]],
        ];

        $first = $this->postJson('/api/orders', $replayBody)->assertStatus(200)->json();
        $replay = $this->postJson('/api/orders', $replayBody)->assertStatus(200)->json();

        $this->assertSame($created['id'], $first['id']);
        $this->assertSame($created['id'], $replay['id']);

        $this->assertSame(1, Order::count(), 'shared-append must never create a second order row');
        $this->assertSame(1, Kot::where('order_id', $created['id'])->where('uuid', $replayUuid)->count());
        $this->assertSame(2, (int) OrderItem::where('order_id', $created['id'])->where('menu_item_id', $itemB->id)->sum('qty'), 'item B must land exactly once, not twice');
    }
}
