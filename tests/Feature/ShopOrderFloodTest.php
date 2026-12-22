<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

// POST /shop/api/orders needs no login, and every order reaches the kitchen screen and draws
// down stock. A per-IP throttle alone does not stop a distributed flood, so open orders per
// phone and orders per 10 minutes are capped too.
class ShopOrderFloodTest extends TestCase
{
    use RefreshDatabase;

    private function menuItem(): MenuItem
    {
        Setting::current()->update(['online_ordering' => true]);
        $cat = Category::create(['name' => 'Mains', 'station' => 'Kitchen', 'is_active' => true]);

        return MenuItem::create(['category_id' => $cat->id, 'name' => 'Dal', 'price' => 100, 'gst_rate' => 5, 'is_veg' => true, 'is_active' => true]);
    }

    private function order(MenuItem $item, string $phone, string $ip = '203.0.113.1')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/shop/api/orders', [
            'uuid' => (string) Str::uuid(),
            'items' => [['menu_item_id' => $item->id, 'qty' => 1]],
            'customer' => ['name' => 'Asha', 'phone' => $phone],
            'service' => 'pickup',
            'payment' => 'cod',
        ]);
    }

    public function test_one_ip_is_throttled_well_below_sixty_orders_a_minute(): void
    {
        $item = $this->menuItem();

        $statuses = [];
        for ($i = 0; $i < 12; $i++) {
            $statuses[] = $this->order($item, '98765'.str_pad((string) $i, 5, '0', STR_PAD_LEFT))->getStatusCode();
        }

        $this->assertContains(429, $statuses, 'per ip order throttle');
    }

    public function test_a_phone_cannot_hold_more_than_three_open_online_orders(): void
    {
        $item = $this->menuItem();

        for ($i = 0; $i < 3; $i++) {
            $this->order($item, '9876500001', "203.0.113.{$i}")->assertCreated();
        }
        $this->order($item, '9876500001', '203.0.113.50')->assertStatus(429);

        $this->assertSame(3, Order::where('channel', 'online')->count());
    }

    public function test_restaurant_wide_cap_stops_a_distributed_flood(): void
    {
        $item = $this->menuItem();

        $statuses = [];
        for ($i = 0; $i < 35; $i++) {
            // A fresh IP and a fresh phone every time — only a per-restaurant cap can stop this.
            $statuses[] = $this->order($item, '9'.str_pad((string) (100000000 + $i), 9, '0', STR_PAD_LEFT), "198.51.100.{$i}")->getStatusCode();
        }

        $this->assertContains(429, $statuses, 'restaurant order cap');
        $this->assertLessThanOrEqual(30, Order::where('channel', 'online')->count());
    }
}
