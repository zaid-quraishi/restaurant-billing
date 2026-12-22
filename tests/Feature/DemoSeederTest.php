<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_refuses_to_run_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        try {
            (new DemoSeeder)->run();
            $this->fail('the demo seeder ran in production');
        } catch (RuntimeException) {
            $this->assertSame(0, User::count());
        }
    }

    public function test_it_leaves_a_database_with_users_alone(): void
    {
        User::factory()->create();

        $this->seed(DemoSeeder::class);

        $this->assertSame(1, User::count());
        $this->assertSame(0, MenuItem::count());
    }

    public function test_it_creates_one_login_per_role_with_the_configured_password(): void
    {
        config(['app.demo_password' => 'from-the-environment']);

        $this->seed(DemoSeeder::class);

        $this->assertEqualsCanonicalizing(['owner', 'cashier', 'kitchen', 'waiter'], User::pluck('role')->all());
        $this->assertTrue(User::all()->every(fn (User $u) => Hash::check('from-the-environment', $u->password)));
    }

    public function test_sample_bills_look_live_and_add_up(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-20 14:00:00', 'Asia/Kolkata'));

        $this->seed(DemoSeeder::class);

        $orders = Order::with(['items', 'kots'])->get();
        $paid = $orders->where('status', 'paid');
        $open = $orders->where('status', 'open');

        $this->assertCount(20, $paid);
        $this->assertCount(3, $open);
        $this->assertCount(1, $orders->where('status', 'void'));
        $this->assertTrue($open->every(fn (Order $o) => $o->table_id !== null && $o->kitchen_status === 'pending'));
        $this->assertGreaterThan(1, $paid->pluck('payment_mode')->unique()->count());
        $this->assertGreaterThan(0, Customer::sum('loyalty_points'));

        $today = now()->startOfDay();
        $this->assertTrue($paid->contains(fn (Order $o) => $o->created_at->gte($today)));
        $this->assertTrue($paid->contains(fn (Order $o) => $o->created_at->lt($today)));

        foreach ($orders as $order) {
            $subtotal = $order->items->sum(fn ($i) => round((float) $i->unit_price * $i->qty, 2));
            $tax = $order->items->sum(fn ($i) => round((float) $i->line_total * (float) $i->gst_rate / 100, 2));

            $this->assertGreaterThan(0, $order->items->count());
            $this->assertEqualsWithDelta($subtotal, (float) $order->subtotal, 0.001);
            $this->assertEqualsWithDelta($tax, (float) $order->tax, 0.001);
            $this->assertEqualsWithDelta($subtotal + $tax, (float) $order->total, 0.001);
            $this->assertTrue($order->items->every(fn ($i) => $order->kots->contains('id', $i->kot_id)));
        }
    }
}
