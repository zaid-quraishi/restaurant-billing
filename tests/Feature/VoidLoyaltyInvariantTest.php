<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\MenuItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

// Voiding a paid bill takes back exactly the loyalty points it earned. The customer starts
// with points from elsewhere, so "reversed this order's points" and "reset to zero" give
// different results.
class VoidLoyaltyInvariantTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsOwner(): User
    {
        $user = User::factory()->create(['role' => 'owner']);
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

    public function test_voiding_a_paid_bill_reverses_exactly_the_points_it_awarded(): void
    {
        // Rs 500 line, 5% GST -> subtotal 500, tax 25, total 525 -> floor(525/100) = 5 points.
        $item = $this->menuItem('Chicken Biryani', 500);
        $this->actingAsOwner();

        // Pre-existing, UNRELATED balance from some earlier order — proves the
        // reversal subtracts this order's own award rather than zeroing the
        // customer out.
        $customer = Customer::create([
            'name' => 'Regular', 'phone' => '9999900000', 'loyalty_points' => 12,
        ]);

        $pointsBefore = Customer::find($customer->id)->loyalty_points;
        $this->assertSame(12, $pointsBefore);

        // Open dine-in bill (no payment_mode yet), one line.
        $order = $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'takeaway',
            'payment_mode' => null,
            'items' => [['menu_item_id' => $item->id, 'qty' => 1]],
        ])->assertStatus(201)->json();

        // Settle cash, attaching the SAME customer by phone so awardLoyalty()
        // credits the row we're tracking.
        $settleUrl = "/api/orders/{$order['id']}/settle";
        $settled = $this->postJson($settleUrl, [
            'payment_mode' => 'cash',
            'customer' => ['phone' => '9999900000', 'name' => 'Regular'],
        ])->assertOk()->json();

        $this->assertSame('paid', $settled['status']);
        $pointsAwarded = (int) $settled['points_awarded'];
        $this->assertSame(5, $pointsAwarded, sprintf(
            'settle awards expected points expected=%d actual=%d url=%s',
            5, $pointsAwarded, $settleUrl
        ));

        $pointsAfterSettle = Customer::find($customer->id)->loyalty_points;
        $this->assertSame(17, $pointsAfterSettle, sprintf(
            'settle credits points to customer expected=%d actual=%d delta=%d url=%s',
            17, $pointsAfterSettle, abs(17 - $pointsAfterSettle), $settleUrl
        ));

        // Only an owner may void a paid bill.
        $voidUrl = "/api/orders/{$order['id']}/void";
        $voided = $this->postJson($voidUrl, ['reason' => 'customer walked out after paying'])
            ->assertOk()
            ->json();

        $this->assertSame('void', $voided['status']);
        $this->assertSame(0, (int) $voided['points_awarded'], sprintf(
            'void clears points awarded on order expected=%d actual=%d url=%s',
            0, (int) $voided['points_awarded'], $voidUrl
        ));

        // THE invariant: the customer's balance must be back to the
        // pre-settle 12 — not 17 (never reversed) and not 0 (reversal that
        // wipes the whole customer's balance instead of subtracting this
        // order's own award).
        $pointsAfterVoid = Customer::find($customer->id)->loyalty_points;
        $delta = abs(12 - $pointsAfterVoid);

        $this->assertSame(12, $pointsAfterVoid, sprintf(
            'void reverses exactly points awarded by this order before=%d after_settle=%d after_void=%d expected=%d actual=%d delta=%d url=%s',
            $pointsBefore, $pointsAfterSettle, $pointsAfterVoid, 12, $pointsAfterVoid, $delta, $voidUrl
        ));
    }
}
