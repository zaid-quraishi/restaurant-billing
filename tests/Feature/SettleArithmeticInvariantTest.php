<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

// The money collected equals the bill, for a single payment and for a bill split in two and
// paid by cash and card.
class SettleArithmeticInvariantTest extends TestCase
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

    // Case 1: single payment mode. Settling an order must book exactly the
    // bill's own total (subtotal + per-line GST) against the one mode used.
    public function test_settle_total_collected_matches_order_total_for_a_single_payment_mode(): void
    {
        $item = $this->menuItem('Masala Dosa', 150);
        $this->actingAsOwner();

        $order = $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'takeaway',
            'payment_mode' => null,
            'items' => [['menu_item_id' => $item->id, 'qty' => 1]],
        ])->assertStatus(201)->json();

        $expectedTotal = round(150 + round(150 * 5 / 100, 2), 2); // 157.50

        $settleUrl = "/api/orders/{$order['id']}/settle";
        $settled = $this->postJson($settleUrl, ['payment_mode' => 'cash'])
            ->assertOk()
            ->json();

        $this->assertSame('paid', $settled['status']);
        $this->assertSame('cash', $settled['payment_mode']);

        $actualTotal = (float) $settled['total'];
        $delta = abs($expectedTotal - $actualTotal);

        $this->assertLessThanOrEqual(0.01, $delta, sprintf(
            'settle sum of payment splits equals order total expected=%.2f actual=%.2f delta=%.2f url=%s',
            $expectedTotal, $actualTotal, $delta, $settleUrl
        ));
    }

    // Case 2, part cash and part card: split one
    // order into two by item, settle the source cash and the split card, and
    // require that cash-collected + card-collected == the original bill's
    // combined total. Every step drives the real store()/split()/settle()
    // routes — nothing is hand-written into the DB.
    public function test_settle_sum_of_cash_and_card_splits_equals_original_order_total(): void
    {
        $mains = $this->menuItem('Paneer Butter Masala', 240);
        $sides = $this->menuItem('Butter Naan', 60);
        $this->actingAsOwner();

        $order = $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'payment_mode' => null,
            'items' => [
                ['menu_item_id' => $mains->id, 'qty' => 1], // line_total 240, gst 12.00
                ['menu_item_id' => $sides->id, 'qty' => 2], // line_total 120, gst 6.00
            ],
        ])->assertStatus(201)->json();

        // Original combined total before any split: 240 + 120 + 12.00 + 6.00 = 378.00
        $originalTotal = round(240 + 120 + round(240 * 5 / 100, 2) + round(120 * 5 / 100, 2), 2);

        $itemIds = collect($order['items'])->pluck('id')->all();
        $this->assertCount(2, $itemIds);
        $mainsLineId = collect($order['items'])->firstWhere('name', 'Paneer Butter Masala')['id'];

        $splitUrl = "/api/orders/{$order['id']}/split";
        $split = $this->postJson($splitUrl, ['item_ids' => [$mainsLineId]])
            ->assertOk()
            ->json();

        $sourceId = $split['source']['id'];
        $cardOrderId = $split['split']['id'];

        // Source bill (Butter Naan only) settles cash.
        $cashSettled = $this->postJson("/api/orders/{$sourceId}/settle", ['payment_mode' => 'cash'])
            ->assertOk()
            ->json();

        // Split-off bill (Paneer Butter Masala) settles card.
        $cardSettled = $this->postJson("/api/orders/{$cardOrderId}/settle", ['payment_mode' => 'card'])
            ->assertOk()
            ->json();

        $this->assertSame('paid', $cashSettled['status']);
        $this->assertSame('cash', $cashSettled['payment_mode']);
        $this->assertSame('paid', $cardSettled['status']);
        $this->assertSame('card', $cardSettled['payment_mode']);

        $sumOfSplits = round((float) $cashSettled['total'] + (float) $cardSettled['total'], 2);
        $delta = abs($originalTotal - $sumOfSplits);

        $this->assertLessThanOrEqual(0.01, $delta, sprintf(
            'settle sum of payment splits equals order total expected=%.2f actual=%.2f delta=%.2f url=%s',
            $originalTotal, $sumOfSplits, $delta, $splitUrl
        ));
    }
}
