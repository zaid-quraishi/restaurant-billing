<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

// A voided bill is final: its totals stay as they were, and it can never be settled again, not
// even when the owner voided a paid one.
class VoidRouteInvariantTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsOwner(): User
    {
        $user = User::factory()->create(['role' => 'owner']);
        $this->actingAs($user);

        return $user;
    }

    private function actingAsCashier(): User
    {
        $user = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($user);

        return $user;
    }

    private function menuItem(string $name, float $price, float $gstRate = 5): MenuItem
    {
        $cat = Category::create(['name' => 'Mains', 'station' => 'Kitchen', 'is_active' => true]);

        return MenuItem::create([
            'category_id' => $cat->id,
            'name' => $name,
            'price' => $price,
            'gst_rate' => $gstRate,
            'is_veg' => true,
        ]);
    }

    // Real create-order route. $paymentMode null => status 'open'; a mode => paid immediately.
    private function createOrder(?string $paymentMode, float $price = 200, float $gstRate = 5): array
    {
        $item = $this->menuItem('Butter Chicken', $price, $gstRate);

        return $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'takeaway',
            'payment_mode' => $paymentMode,
            'items' => [['menu_item_id' => $item->id, 'qty' => 1]],
        ])->assertStatus(201)->json();
    }

    public function test_void_reaches_terminal_state_with_consistent_totals_and_blocks_resettlement(): void
    {
        $this->actingAsOwner();
        $order = $this->createOrder(null); // open bill: subtotal 200, gst 5% -> tax 10.00, total 210.00

        $preSubtotal = (float) $order['subtotal'];
        $preTax = (float) $order['tax'];
        $preDiscount = (float) $order['discount'];
        $preTotal = (float) $order['total'];
        $this->assertSame('open', $order['status']);

        $voidUrl = "/api/orders/{$order['id']}/void";
        $voided = $this->postJson($voidUrl, ['reason' => 'Customer walked out'])
            ->assertOk()
            ->json();

        // Terminal state reached, and the actor/reason/timestamp are recorded.
        $this->assertSame('void', $voided['status'], sprintf(
            'void reaches terminal state expected=%s actual=%s url=%s',
            'void', $voided['status'], $voidUrl
        ));
        $this->assertSame('Customer walked out', $voided['void_reason']);
        $this->assertNotNull($voided['void_by']);
        $this->assertNotNull($voided['voided_at']);

        // void() does not recompute the bill, so the figures stay exactly as they were.
        $postSubtotal = (float) $voided['subtotal'];
        $postTax = (float) $voided['tax'];
        $postDiscount = (float) $voided['discount'];
        $postTotal = (float) $voided['total'];

        foreach ([
            ['subtotal', $preSubtotal, $postSubtotal],
            ['tax', $preTax, $postTax],
            ['discount', $preDiscount, $postDiscount],
            ['total', $preTotal, $postTotal],
        ] as [$label, $before, $after]) {
            $delta = abs($before - $after);
            $this->assertLessThanOrEqual(0.01, $delta, sprintf(
                'void preserves %s expected=%.2f actual=%.2f delta=%.2f url=%s',
                $label, $before, $after, $delta, $voidUrl
            ));
        }

        // And those preserved figures must still reconcile with each other
        // (subtotal - discount + tax == total) in the terminal state, exactly as
        // they did while the bill was open.
        $expectedTotal = round($postSubtotal - $postDiscount + $postTax, 2);
        $reconcileDelta = abs($expectedTotal - $postTotal);
        $this->assertLessThanOrEqual(0.01, $reconcileDelta, sprintf(
            'void totals reconcile expected=%.2f actual=%.2f delta=%.2f url=%s',
            $expectedTotal, $postTotal, $reconcileDelta, $voidUrl
        ));

        // The core money-leak check: a voided order must be rejected by settle.
        $settleUrl = "/api/orders/{$order['id']}/settle";
        $settleResponse = $this->postJson($settleUrl, ['payment_mode' => 'cash']);
        $settleResponse->assertStatus(422);

        // And the rejection must be a true no-op — re-fetch via the status-agnostic
        // show route and confirm the order is still 'void', never flipped to 'paid'.
        $fresh = $this->getJson("/api/orders/{$order['id']}")->assertOk()->json();
        $this->assertSame('void', $fresh['status'], sprintf(
            'voided order not settleable expected=%s actual=%s delta=1 url=%s',
            'void', $fresh['status'], $settleUrl
        ));
        $this->assertNull($fresh['payment_mode'] ?? null);
    }

    public function test_void_is_rejected_on_an_already_void_order(): void
    {
        $this->actingAsOwner();
        $order = $this->createOrder(null);

        $voidUrl = "/api/orders/{$order['id']}/void";
        $this->postJson($voidUrl, ['reason' => 'first void'])->assertOk();

        // Voiding twice must be rejected — void is a one-way terminal transition.
        $secondVoid = $this->postJson($voidUrl, ['reason' => 'second void']);
        $secondVoid->assertStatus(422);

        $fresh = $this->getJson("/api/orders/{$order['id']}")->assertOk()->json();
        $this->assertSame('void', $fresh['status'], sprintf(
            'double void rejected expected=%s actual=%s delta=0 url=%s',
            'void', $fresh['status'], $voidUrl
        ));
        // The reason from the rejected second attempt must never have landed.
        $this->assertSame('first void', $fresh['void_reason']);
    }

    // Only the owner may void a paid bill, and the result still cannot be settled again.
    public function test_void_on_a_settled_bill_is_owner_only_and_still_blocks_resettlement(): void
    {
        $owner = $this->actingAsOwner();
        $order = $this->createOrder('cash'); // paid immediately
        $this->assertSame('paid', $order['status']);

        $voidUrl = "/api/orders/{$order['id']}/void";

        // A plain cashier must NOT be able to void an already-settled bill.
        $this->actingAsCashier();
        $cashierAttempt = $this->postJson($voidUrl, ['reason' => 'cashier trying to void a paid bill']);
        $cashierAttempt->assertStatus(403);

        $stillPaid = $this->getJson("/api/orders/{$order['id']}")->assertOk()->json();
        $this->assertSame('paid', $stillPaid['status'], sprintf(
            'cashier cannot void settled bill expected=%s actual=%s delta=1 url=%s',
            'paid', $stillPaid['status'], $voidUrl
        ));

        // The owner can.
        $this->actingAs($owner);
        $ownerVoid = $this->postJson($voidUrl, ['reason' => 'owner reversing a mistaken settle'])
            ->assertOk()
            ->json();
        $this->assertSame('void', $ownerVoid['status']);

        // Even via the owner-override path, the now-void (previously paid) order
        // must still be rejected by settle — no route back to a booked payment.
        $settleUrl = "/api/orders/{$order['id']}/settle";
        $this->postJson($settleUrl, ['payment_mode' => 'card'])->assertStatus(422);

        $fresh = $this->getJson("/api/orders/{$order['id']}")->assertOk()->json();
        $this->assertSame('void', $fresh['status'], sprintf(
            'voided settled order not resettleable expected=%s actual=%s delta=1 url=%s',
            'void', $fresh['status'], $settleUrl
        ));
    }
}
