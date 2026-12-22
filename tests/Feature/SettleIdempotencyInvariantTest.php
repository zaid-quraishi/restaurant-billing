<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

// Settling or voiding the same bill twice takes effect once: one payment, one loyalty award,
// one stock restoration. The second request gets a 422.
class SettleIdempotencyInvariantTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsOwner(): User
    {
        $user = User::factory()->create(['role' => 'owner']);
        $this->actingAs($user);

        return $user;
    }

    private function openOrderWorth300(): array
    {
        $cat = Category::create(['name' => 'Mains', 'station' => 'Kitchen', 'is_active' => true]);

        // gst 0 keeps the total a round ₹300 → exactly 3 loyalty points.
        $item = MenuItem::create([
            'category_id' => $cat->id,
            'name' => 'Thali',
            'price' => 300,
            'gst_rate' => 0,
            'is_veg' => true,
        ]);

        return $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'takeaway',
            'payment_mode' => null,
            'items' => [['menu_item_id' => $item->id, 'qty' => 1]],
        ])->assertStatus(201)->json();
    }

    public function test_second_settle_is_rejected_and_loyalty_is_awarded_exactly_once(): void
    {
        $this->actingAsOwner();
        $order = $this->openOrderWorth300();

        $settleUrl = "/api/orders/{$order['id']}/settle";
        $payload = ['payment_mode' => 'cash', 'customer' => ['name' => 'Asha', 'phone' => '9876500001']];

        $this->postJson($settleUrl, $payload)->assertOk();
        $this->postJson($settleUrl, $payload)->assertStatus(422);

        $customer = Customer::where('phone', '9876500001')->firstOrFail();
        $fresh = Order::findOrFail($order['id']);

        $this->assertSame(3, $customer->loyalty_points,
            'settle awards loyalty exactly once — a replayed settle must not double the award');
        $this->assertSame(3, (int) $fresh->points_awarded);
        $this->assertSame('paid', $fresh->status);
    }

    public function test_second_void_is_rejected_and_loyalty_reversal_happens_exactly_once(): void
    {
        $this->actingAsOwner();
        $order = $this->openOrderWorth300();

        $this->postJson(
            "/api/orders/{$order['id']}/settle",
            ['payment_mode' => 'cash', 'customer' => ['name' => 'Asha', 'phone' => '9876500002']],
        )->assertOk();

        // Seed extra points so a double-reversal would be visible (not clamped at 0).
        Customer::where('phone', '9876500002')->firstOrFail()->increment('loyalty_points', 10);

        $voidUrl = "/api/orders/{$order['id']}/void";
        $this->postJson($voidUrl, ['reason' => 'test'])->assertOk();
        $this->postJson($voidUrl, ['reason' => 'test'])->assertStatus(422);

        $customer = Customer::where('phone', '9876500002')->firstOrFail();

        // 3 awarded + 10 seeded − 3 reversed once = 10. A double reversal would leave 7.
        $this->assertSame(10, $customer->loyalty_points,
            'void reverses loyalty exactly once — a replayed void must not reverse points twice');
    }
}
