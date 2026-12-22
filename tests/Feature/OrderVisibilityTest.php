<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\RestaurantTable;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

// A bill left open past midnight is still the one a new round is appended to, so the till, the
// floor and the kitchen screen must all keep showing it.
class OrderVisibilityTest extends TestCase
{
    use RefreshDatabase;

    // Owner passes every role:... gate (EnsureRole), so one login covers
    // open-orders (cashier), floor (cashier,waiter) and kds (kitchen).
    private function actingAsOwner(): User
    {
        $user = User::factory()->create(['role' => 'owner']);
        $this->actingAs($user);

        return $user;
    }

    private function openStoreOrderOnTable(int $tableId, \DateTimeInterface $createdAt): Order
    {
        $o = Order::create([
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'channel' => 'store',
            'table_id' => $tableId,
            'status' => 'open',
            'kitchen_status' => 'pending',
            'subtotal' => 100, 'tax' => 5, 'total' => 105,
        ]);
        // forceFill + save bypasses the timestamps() auto-touch so created_at
        // sticks to the backdated value we set.
        $o->forceFill(['created_at' => $createdAt])->save();

        return $o->fresh();
    }

    public function test_prior_day_open_bill_appears_in_open_orders_and_floor(): void
    {
        $this->actingAsOwner();
        $table = RestaurantTable::create(['name' => 'T1', 'is_active' => true]);
        $order = $this->openStoreOrderOnTable($table->id, now()->subDays(2));

        $this->getJson('/api/open-orders')
            ->assertOk()
            ->assertJsonFragment(['id' => $order->id]);

        $floor = $this->getJson('/api/floor')->assertOk()->json();
        $row = collect($floor)->firstWhere('id', $table->id);
        $this->assertNotNull($row, 'table missing from /api/floor response');
        $this->assertTrue($row['occupied'], 'table with a 2-day-old open bill must read as occupied');
        $this->assertSame($order->id, $row['order_id']);
    }

    public function test_midnight_spanning_open_bill_appears_on_every_screen(): void
    {
        $this->actingAsOwner();
        $table = RestaurantTable::create(['name' => 'T2', 'is_active' => true]);
        // 23:30 IST yesterday: under 12h old (so CloseStaleOrders wouldn't touch
        // it either) but on the other side of local midnight from "now".
        $createdAt = now('Asia/Kolkata')->subDay()->setTime(23, 30)->utc();
        $order = $this->openStoreOrderOnTable($table->id, $createdAt);

        $this->getJson('/api/open-orders')
            ->assertOk()
            ->assertJsonFragment(['id' => $order->id]);

        $floor = $this->getJson('/api/floor')->assertOk()->json();
        $row = collect($floor)->firstWhere('id', $table->id);
        $this->assertNotNull($row, 'table missing from /api/floor response');
        $this->assertTrue($row['occupied']);

        $kds = $this->getJson('/api/kds')->assertOk()->json();
        $this->assertNotNull(collect($kds)->firstWhere('id', $order->id), 'order missing from /api/kds response');
    }
}
