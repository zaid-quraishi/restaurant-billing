<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class StorefrontMenuTest extends TestCase
{
    use RefreshDatabase;

    // The menu exposes each item's exact GST rate, so the cart can be taxed line by line.
    public function test_shop_menu_exposes_per_item_gst_rate(): void
    {
        $cat = Category::create(['name' => 'Mains', 'is_active' => true]);
        MenuItem::create(['category_id' => $cat->id, 'name' => 'Paneer Tikka', 'price' => 200, 'gst_rate' => 18, 'is_active' => true]);

        $res = $this->getJson('/shop/api/menu')->assertOk()->json();

        // JSON round-trips a whole-number float as a bare int (18, not 18.0) —
        // assertEquals so that's not treated as a type mismatch.
        $this->assertEquals(18.0, $res[0]['items'][0]['gst_rate']);
    }

    // The cart's own estimate, computed like resources/js/shop/main.jsx does, equals what the
    // server charges.
    public function test_mixed_rate_cart_estimate_matches_server_placed_order_tax(): void
    {
        // Setting::current() firstOrCreate()s without refetching, so the
        // DB-level online_ordering default never lands on this in-memory
        // instance — set it explicitly or placeOrder aborts 422 either way.
        Setting::current()->update(['online_ordering' => true]);
        $cat = Category::create(['name' => 'Mains', 'is_active' => true]);
        $pizza = MenuItem::create(['category_id' => $cat->id, 'name' => 'Margherita Pizza', 'price' => 349, 'gst_rate' => 5, 'is_active' => true]);
        $water = MenuItem::create(['category_id' => $cat->id, 'name' => 'Bottled Water', 'price' => 40, 'gst_rate' => 18, 'is_active' => true]);

        $items = [
            ['menu_item_id' => $pizza->id, 'qty' => 3],
            ['menu_item_id' => $water->id, 'qty' => 2],
        ];
        $expectedTax = round(round(349 * 3, 2) * 5 / 100, 2) + round(round(40 * 2, 2) * 18 / 100, 2);

        $res = $this->postJson('/shop/api/orders', [
            'uuid' => (string) Str::uuid(),
            'items' => $items,
            'customer' => ['name' => 'Asha Rao', 'phone' => '9876543210'],
            'service' => 'pickup',
            'payment' => 'cod',
        ])->assertStatus(201)->json();

        $this->assertEqualsWithDelta($expectedTax, $res['tax'], 0.001);
    }

    // The till's menu includes photo URLs.
    public function test_api_menu_includes_image_url(): void
    {
        $cat = Category::create(['name' => 'Mains', 'is_active' => true]);
        MenuItem::create([
            'category_id' => $cat->id, 'name' => 'Paneer Tikka', 'price' => 200,
            'gst_rate' => 5, 'is_active' => true, 'image_path' => 'lib/paneer-tikka.jpg',
        ]);

        $user = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($user);

        $res = $this->getJson('/api/menu')->assertOk()->json();

        $this->assertSame(asset('lib/paneer-tikka.jpg'), $res[0]['menu_items'][0]['image_url']);
    }
}
