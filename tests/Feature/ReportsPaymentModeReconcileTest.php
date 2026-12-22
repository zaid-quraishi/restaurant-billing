<?php

namespace Tests\Feature;

use App\Filament\Pages\Reports;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

// Every paid bill is counted once in the payment-mode breakdown, including no-charge bills and
// bills without a mode, and the discount figure is what was really deducted, so the report
// adds up.
class ReportsPaymentModeReconcileTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeOrder(array $overrides): Order
    {
        return Order::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'channel' => 'store',
            'status' => 'paid',
            'paid_at' => now(),
        ], $overrides));
    }

    public function test_payment_mode_breakdown_covers_nc_and_null_mode_and_reconciles_with_net(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-11 12:00:00', 'Asia/Kolkata'));

        // Plain cash sale.
        $this->makeOrder(['payment_mode' => 'cash', 'subtotal' => 100, 'tax' => 5, 'discount' => 0, 'total' => 105]);
        // Plain UPI sale.
        $this->makeOrder(['payment_mode' => 'upi', 'subtotal' => 200, 'tax' => 10, 'discount' => 0, 'total' => 210]);
        // Complimentary (nc) — fully comped away.
        $this->makeOrder(['payment_mode' => 'nc', 'subtotal' => 150, 'tax' => 0, 'discount' => 150, 'total' => 0]);
        // Paid without a payment mode.
        $this->makeOrder(['payment_mode' => null, 'subtotal' => 50, 'tax' => 0, 'discount' => 0, 'total' => 50]);
        // Over-discounted cash sale: `discount` (raw, never shrunk) exceeds subtotal+tax;
        // `total` is clamped to 0 by recompute()'s max(0, ...), same as production.
        $this->makeOrder(['payment_mode' => 'cash', 'subtotal' => 50, 'tax' => 0, 'discount' => 1000, 'total' => 0]);

        $page = new Reports;
        $page->mount();

        $stats = $page->getStatsProperty();
        $byMode = $page->getByModeProperty();

        // gross = sum(subtotal) + sum(tax) = 550 + 15 = 565; net = sum(total) = 365.
        $this->assertSame(5, $stats['orders']);
        $this->assertEqualsWithDelta(565.0, $stats['gross'], 0.001);
        $this->assertEqualsWithDelta(365.0, $stats['net'], 0.001);

        // Derived from gross - net (200), not from the raw entered discounts (1150).
        $this->assertEqualsWithDelta(200.0, $stats['discounts'], 0.001);

        // Every mode present in the data is represented, including nc and the
        // null-mode order bucketed as "other".
        $this->assertSame(2, $byMode['cash']['count']);
        $this->assertEqualsWithDelta(105.0, $byMode['cash']['total'], 0.001);
        $this->assertSame(1, $byMode['upi']['count']);
        $this->assertEqualsWithDelta(210.0, $byMode['upi']['total'], 0.001);
        $this->assertSame(1, $byMode['nc']['count']);
        $this->assertEqualsWithDelta(0.0, $byMode['nc']['total'], 0.001);
        $this->assertSame(1, $byMode['other']['count']);
        $this->assertEqualsWithDelta(50.0, $byMode['other']['total'], 0.001);
        $this->assertSame(0, $byMode['card']['count']);

        // The breakdown covers the exact same order set as net: counts and totals
        // both sum back to the top-line stats.
        $modeCounts = array_sum(array_column($byMode, 'count'));
        $modeTotals = array_sum(array_column($byMode, 'total'));
        $this->assertSame($stats['orders'], $modeCounts);
        $this->assertEqualsWithDelta($stats['net'], $modeTotals, 0.001);
    }
}
