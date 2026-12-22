<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

// The cashier's reprint list shows the bills closed today, in the shop's own timezone.
// Timestamps store IST wall-clock, so converting the window to UTC would drop everything after
// 18:30. Checked at three different hours.
class HistoryWindowInvariantTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function actingAsCashier(): User
    {
        $user = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($user);

        return $user;
    }

    public static function nowHourProvider(): array
    {
        return [
            'now = 21:30 IST (the reported dinner-service moment)' => ['21:30:00'],
            'now = 03:00 IST (past midnight)' => ['03:00:00'],
            'now = 23:00 IST (late night, near the next day boundary)' => ['23:00:00'],
        ];
    }

    #[DataProvider('nowHourProvider')]
    public function test_dinner_bill_stays_in_same_day_history_regardless_of_current_hour(string $nowTime): void
    {
        $this->actingAsCashier();

        $today = Carbon::now('Asia/Kolkata')->toDateString();

        // A bill paid at 21:00 IST, with the clock frozen there so Eloquent stamps it.
        Carbon::setTestNow(Carbon::parse("{$today} 21:00:00", 'Asia/Kolkata'));

        $order = Order::create([
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'channel' => 'store',
            'status' => 'paid',
            'subtotal' => 100, 'tax' => 5, 'discount' => 0, 'total' => 105,
        ]);

        $orderId = $order->id;

        // Move the clock to the hour under test, then call the real route.
        Carbon::setTestNow(Carbon::parse("{$today} {$nowTime}", 'Asia/Kolkata'));

        $response = $this->getJson('/api/orders/history');
        $response->assertOk();

        $ids = collect($response->json())->pluck('id')->all();

        $this->assertContains($orderId, $ids, sprintf(
            'dinner bill visible in same day history now=%s order_created_at=%s ids=%s url=%s',
            "{$today} {$nowTime}", "{$today} 21:00:00", json_encode($ids), '/api/orders/history'
        ));
    }

    // Business-day boundary: a bill OPENED before midnight but SETTLED after it
    // belongs to the night the cashier just worked. history() windows on
    // COALESCE(paid_at, voided_at, created_at), so the settle moment — not the
    // open moment — decides the day and the just-settled bill stays reprintable.
    public function test_bill_opened_before_midnight_and_settled_after_stays_in_history(): void
    {
        $this->actingAsCashier();

        $today = Carbon::now('Asia/Kolkata')->toDateString();
        $yesterday = Carbon::parse($today, 'Asia/Kolkata')->subDay()->toDateString();

        Carbon::setTestNow(Carbon::parse("{$yesterday} 23:00:00", 'Asia/Kolkata'));

        $order = Order::create([
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'channel' => 'store',
            'status' => 'paid',
            'paid_at' => Carbon::parse("{$today} 00:15:00", 'Asia/Kolkata'),
            'subtotal' => 100, 'tax' => 5, 'discount' => 0, 'total' => 105,
        ]);

        $orderId = $order->id;

        Carbon::setTestNow(Carbon::parse("{$today} 00:30:00", 'Asia/Kolkata'));

        $ids = collect($this->getJson('/api/orders/history')->assertOk()->json())
            ->pluck('id')->all();

        $this->assertContains($orderId, $ids,
            'post midnight settle stays in history — a bill settled at 00:15 must be in the drawer at 00:30 even though it was opened at 23:00 the previous calendar day');
    }
}
