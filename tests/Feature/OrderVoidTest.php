<?php

namespace Tests\Feature;

use App\Filament\Pages\Reports;
use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

// Voiding a paid bill reverses booked revenue and loyalty points, so only the owner may do it.
// An open bill can be voided by the cashier.
class OrderVoidTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->create(['role' => $role]);
        $this->actingAs($user);

        return $user;
    }

    private function makeOrder(string $status): Order
    {
        return Order::create([
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'channel' => 'store',
            'status' => $status,
            'paid_at' => $status === 'paid' ? now() : null,
            'subtotal' => 100, 'tax' => 5, 'total' => 105,
        ]);
    }

    public function test_cashier_can_void_an_open_order(): void
    {
        $this->actingAsRole('cashier');
        $order = $this->makeOrder('open');

        $this->postJson("/api/orders/{$order->id}/void", ['reason' => 'wrong order'])
            ->assertOk();

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'void']);
    }

    public function test_cashier_cannot_void_a_settled_bill(): void
    {
        $this->actingAsRole('cashier');
        $order = $this->makeOrder('paid');

        $this->postJson("/api/orders/{$order->id}/void", ['reason' => 'refund'])
            ->assertStatus(403);

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'paid']);
    }

    public function test_owner_can_void_a_settled_bill(): void
    {
        $this->actingAsRole('owner');
        $order = $this->makeOrder('paid');

        $this->postJson("/api/orders/{$order->id}/void", ['reason' => 'refund'])
            ->assertOk();

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'void']);
    }

    // "reverses booked revenue" (class docblock) — proven against Reports.php's OWN,
    // independently-implemented query (which sums status='paid' orders), not by
    // re-reading $order->status back off the model. If void() ever stopped flipping
    // the order out of 'paid', this order would keep showing up in the sales report.
    private function reportedNet(): float
    {
        $page = new Reports;
        $page->mount();

        return $page->getStatsProperty()['net'];
    }

    public function test_voiding_a_settled_bill_reverses_the_revenue_it_booked(): void
    {
        $this->actingAsRole('owner');
        $order = $this->makeOrder('paid'); // subtotal 100, tax 5, total 105

        $netBefore = $this->reportedNet();
        $this->assertEqualsWithDelta(105.0, $netBefore, 0.001, 'the paid order should be counted as booked revenue before void');

        $this->postJson("/api/orders/{$order->id}/void", ['reason' => 'refund'])
            ->assertOk();

        $netAfter = $this->reportedNet();
        $this->assertEqualsWithDelta(0.0, $netAfter, 0.001, 'void() must reverse the booked revenue: a voided order must drop out of Reports\' net entirely');
    }

    public function test_voiding_a_settled_bill_reverses_the_loyalty_points_it_earned(): void
    {
        $this->actingAsRole('owner');

        // Points from an earlier order, to prove only this order's award is taken back.
        $customer = Customer::create([
            'name' => 'Regular', 'phone' => '9998887777', 'loyalty_points' => 20,
        ]);

        $order = Order::create([
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'channel' => 'store',
            'status' => 'paid',
            'paid_at' => now(),
            'customer_id' => $customer->id,
            'points_awarded' => 5,
            'subtotal' => 500, 'tax' => 25, 'total' => 525,
        ]);

        $this->postJson("/api/orders/{$order->id}/void", ['reason' => 'refund'])
            ->assertOk();

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'void', 'points_awarded' => 0]);

        $pointsAfter = Customer::find($customer->id)->loyalty_points;
        $this->assertSame(15, $pointsAfter, sprintf(
            'void() must reverse exactly the 5 points this order awarded (20 -> 15), not zero the customer out or leave them uncredited: actual=%d',
            $pointsAfter
        ));
    }
}
