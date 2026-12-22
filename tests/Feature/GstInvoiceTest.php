<?php

namespace Tests\Feature;

use App\Filament\Resources\Categories\Pages\ListCategories;
use App\Filament\Widgets\SalesChart;
use App\Filament\Widgets\TodayStats;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

// Which GST document a bill prints as, and that the dashboard chart and stats agree.
class GstInvoiceTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function actingAsOwner(): User
    {
        $user = User::factory()->create(['role' => 'owner']);
        $this->actingAs($user);

        return $user;
    }

    // A registered shop's bill is a Tax Invoice: GSTIN in the header, tax split into CGST and
    // SGST, and Subtotal - Discount + GST = Total.
    public function test_receipt_shows_gstin_cgst_sgst_and_discount_for_a_registered_paid_order(): void
    {
        $this->actingAsOwner();

        Setting::current()->update(['gstin' => '22AAAAA0000A1Z5', 'address' => '12 MG Road, Pune']);

        $order = Order::create([
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'channel' => 'store',
            'status' => 'paid',
            'paid_at' => now(),
            'subtotal' => 200, 'tax' => 10, 'discount' => 20, 'total' => 190,
        ]);
        $order->items()->create([
            'name' => 'Paneer Tikka', 'station' => 'Kitchen',
            'unit_price' => 200, 'gst_rate' => 5, 'qty' => 1, 'line_total' => 200,
        ]);

        $response = $this->get("/orders/{$order->id}/receipt");

        $response->assertOk();
        $response->assertSee('Tax Invoice');
        $response->assertSee('GSTIN 22AAAAA0000A1Z5');
        $response->assertSee('CGST');
        $response->assertSee('SGST');
        $response->assertSee('Discount');
        $response->assertDontSee('Bill of Supply');

        // Read the amounts from the rendered HTML, not from the model, and compare them with the
        // literals of the fixture above.
        $html = $response->getContent();
        $amountAfterLabel = function (string $label) use ($html): float {
            // Skips over the intervening closing tag/markup (and the U+2212 minus sign
            // in front of the Discount amount) to the next rupee amount.
            $found = preg_match('/'.preg_quote($label, '/').'.{0,80}?₹([\d,]+\.\d{2})/su', $html, $m);
            $this->assertSame(1, $found, "receipt did not print a rupee amount next to \"{$label}\"");

            return (float) str_replace(',', '', $m[1]);
        };

        $subtotal = $amountAfterLabel('Subtotal');
        $discount = $amountAfterLabel('Discount');
        $cgst = $amountAfterLabel('CGST');
        $sgst = $amountAfterLabel('SGST');
        $total = $amountAfterLabel('Total');

        $this->assertSame(200.0, $subtotal);
        $this->assertSame(20.0, $discount);
        $this->assertEqualsWithDelta(10.0, $cgst + $sgst, 0.001);
        $this->assertSame(190.0, $total);
        $this->assertEqualsWithDelta(
            $total, $subtotal - $discount + $cgst + $sgst, 0.001,
            'printed Subtotal - Discount + CGST + SGST must reconcile to the printed Total'
        );
    }

    // A registered shop's zero-tax bill is a Bill of Supply.
    public function test_receipt_shows_bill_of_supply_when_gst_rate_is_zero(): void
    {
        $this->actingAsOwner();

        Setting::current()->update(['gstin' => '22AAAAA0000A1Z5']);

        $order = Order::create([
            'uuid' => (string) Str::uuid(),
            'type' => 'takeaway',
            'channel' => 'store',
            'status' => 'paid',
            'paid_at' => now(),
            'subtotal' => 100, 'tax' => 0, 'discount' => 0, 'total' => 100,
        ]);
        $order->items()->create([
            'name' => 'Bottled Water', 'station' => 'Kitchen',
            'unit_price' => 100, 'gst_rate' => 0, 'qty' => 1, 'line_total' => 100,
        ]);

        $response = $this->get("/orders/{$order->id}/receipt");

        $response->assertOk();
        $response->assertSee('Bill of Supply');
        $response->assertDontSee('Tax Invoice');
    }

    // An UNREGISTERED shop (no GSTIN) may issue neither a Tax Invoice nor a
    // Bill of Supply — its bills print as a plain "Receipt", with no tax lines.
    public function test_receipt_is_plain_receipt_when_shop_has_no_gstin(): void
    {
        $this->actingAsOwner();

        $order = Order::create([
            'uuid' => (string) Str::uuid(),
            'type' => 'takeaway',
            'channel' => 'store',
            'status' => 'paid',
            'paid_at' => now(),
            'subtotal' => 100, 'tax' => 0, 'discount' => 0, 'total' => 100,
        ]);
        $order->items()->create([
            'name' => 'Bottled Water', 'station' => 'Kitchen',
            'unit_price' => 100, 'gst_rate' => 0, 'qty' => 1, 'line_total' => 100,
        ]);

        $response = $this->get("/orders/{$order->id}/receipt");

        $response->assertOk();
        $response->assertSee('Receipt');
        $response->assertDontSee('Bill of Supply');
        $response->assertDontSee('Tax Invoice');
    }

    private function makeOrder(Carbon $paidAt): Order
    {
        return Order::create([
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'channel' => 'store',
            'status' => 'paid',
            'paid_at' => $paidAt,
            'subtotal' => 100, 'tax' => 5, 'total' => 105,
        ]);
    }

    // SalesChart and TodayStats must put an early-morning IST sale on the same calendar day.
    public function test_sales_chart_and_today_stats_agree_on_an_early_ist_morning_sale(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-11 00:15:00', 'Asia/Kolkata'));

        $this->makeOrder(now()); // 00:15 IST today
        $this->makeOrder(now()->subMinutes(30)); // 23:45 IST yesterday

        $stats = (new \ReflectionMethod(TodayStats::class, 'getStats'))->invoke(new TodayStats);
        $chart = (new \ReflectionMethod(SalesChart::class, 'getData'))->invoke(new SalesChart);

        // TodayStats: exactly 1 order counted as "today".
        $this->assertSame(1, $stats[0]->getValue());

        // SalesChart's last bucket (index 13, today's IST calendar day) must hold
        // that same order's total — not the previous day's.
        $data = $chart['datasets'][0]['data'];
        $this->assertEqualsWithDelta(105.0, $data[13], 0.001);
        $this->assertEqualsWithDelta(105.0, $data[12], 0.001);
    }

    // Categories are reorderable, like menu items.
    public function test_categories_table_is_reorderable_by_position(): void
    {
        $this->actingAsOwner();

        $table = Livewire::test(ListCategories::class)->instance()->getTable();

        $this->assertTrue($table->isReorderable());
        $this->assertSame('position', $table->getReorderColumn());
        $this->assertSame('position', $table->getDefaultSortColumn());
    }
}
