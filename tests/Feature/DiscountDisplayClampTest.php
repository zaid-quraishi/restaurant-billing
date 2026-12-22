<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

// The stored discount is what the cashier typed and may exceed the bill after a line is
// removed. The panel's order list and detail page must show it capped, like the receipt does.
class DiscountDisplayClampTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsOwner(): User
    {
        $user = User::factory()->create(['role' => 'owner']);
        $this->actingAs($user);

        return $user;
    }

    // The stored discount (500) far exceeds the goods value (200), so no tax is due either.
    private function makeOverdiscountedOrder(): Order
    {
        $order = Order::create([
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'channel' => 'store',
            'status' => 'open',
            'subtotal' => 200, 'tax' => 0, 'discount' => 500, 'total' => 0,
        ]);
        $order->items()->create([
            'name' => 'Paneer Tikka', 'station' => 'Kitchen',
            'unit_price' => 200, 'gst_rate' => 5, 'qty' => 1, 'line_total' => 200,
        ]);

        return $order;
    }

    public function test_order_view_page_clamps_the_discount_shown_in_the_bill_section(): void
    {
        $owner = $this->actingAsOwner();

        $order = $this->makeOverdiscountedOrder();

        $url = "/admin/orders/{$order->id}";
        $this->actingAs($owner);

        $response = $this->get($url);

        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('− ₹200.00', $html, sprintf(
            'order infolist discount clamped expected=200.00 actual=missing url=%s', $url
        ));
        $this->assertStringNotContainsString('500.00', $html, sprintf(
            'order infolist discount clamped raw_stored_discount=500.00 leaked_into_render url=%s', $url
        ));
    }

    public function test_orders_list_clamps_the_discount_column(): void
    {
        $owner = $this->actingAsOwner();

        $order = $this->makeOverdiscountedOrder();

        $url = '/admin/orders';
        $this->actingAs($owner);

        $response = $this->get($url);

        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('₹200.00', $html, sprintf(
            'orders table discount clamped expected=200.00 actual=missing url=%s order=%d', $url, $order->id
        ));
        $this->assertStringNotContainsString('500.00', $html, sprintf(
            'orders table discount clamped raw_stored_discount=500.00 leaked_into_render url=%s order=%d', $url, $order->id
        ));
    }
}
