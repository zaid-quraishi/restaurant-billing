<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PosOrderMathTest extends TestCase
{
    use RefreshDatabase;

    // A mixed-rate bill is taxed per line. calcTotals in resources/js/pos/main.jsx mirrors this
    // formula, and the UPI QR amount depends on both agreeing.
    public function test_instore_mixed_rate_bill_total_uses_per_line_rounding(): void
    {
        $cat = Category::create(['name' => 'Mains', 'is_active' => true]);
        $a = MenuItem::create(['category_id' => $cat->id, 'name' => 'Item A', 'price' => 99.90, 'gst_rate' => 5, 'is_active' => true]);
        $b = MenuItem::create(['category_id' => $cat->id, 'name' => 'Item B', 'price' => 199.90, 'gst_rate' => 5, 'is_active' => true]);
        $user = User::factory()->create(['role' => 'cashier']);

        $this->actingAs($user);

        $res = $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'payment_mode' => null,
            'items' => [
                ['menu_item_id' => $a->id, 'qty' => 1],
                ['menu_item_id' => $b->id, 'qty' => 1],
            ],
        ])->assertStatus(201)->json();

        // Naive sum-then-round ((99.90+199.90) * 5% rounded once) gives 14.99 —
        // per-line rounding (round(99.90,2)*5% + round(199.90,2)*5%, each rounded)
        // gives 15.00. This pins the per-line formula.
        $this->assertEqualsWithDelta(299.80, $res['subtotal'], 0.001);
        $this->assertEqualsWithDelta(15.00, $res['tax'], 0.001);
        $this->assertEqualsWithDelta(314.80, $res['total'], 0.001);
    }
}
