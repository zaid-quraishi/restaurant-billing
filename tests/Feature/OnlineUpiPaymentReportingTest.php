<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

// "I've paid" on the storefront only records the claim. The bill stays open until the owner
// confirms it, and the payment QR is no longer returned, so nobody pays twice.
class OnlineUpiPaymentReportingTest extends TestCase
{
    use RefreshDatabase;

    private function makeOrder(array $attrs = []): Order
    {
        Setting::current()->update(['upi_id' => 'shop@upi', 'upi_name' => 'Test Shop']);

        return Order::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'type' => 'takeaway',
            'channel' => 'online',
            'service' => 'pickup',
            'payment_mode' => 'upi',
            'status' => 'open',
            'kitchen_status' => 'pending',
            'fulfillment_status' => 'pending',
            'subtotal' => 100, 'tax' => 5, 'total' => 105,
        ], $attrs));
    }

    public function test_report_paid_sets_timestamp_and_hides_qr(): void
    {
        $order = $this->makeOrder();

        $payload = $this->postJson("/shop/api/orders/{$order->uuid}/report-paid")
            ->assertOk()
            ->json();

        $this->assertNotNull($payload['payment_reported_at']);
        $this->assertNull($payload['upi_uri']);
        $this->assertNull($payload['upi_id']);
        $this->assertSame('open', $payload['status']);

        $this->assertNotNull($order->fresh()->payment_reported_at);
        $this->assertSame('open', $order->fresh()->status, 'reporting paid must never itself mark the order paid');
    }

    public function test_report_paid_is_idempotent_and_does_not_change_status(): void
    {
        $order = $this->makeOrder();
        $this->travelTo(now());

        $first = $this->postJson("/shop/api/orders/{$order->uuid}/report-paid")->assertOk()->json();

        $this->travel(5)->minutes();
        $second = $this->postJson("/shop/api/orders/{$order->uuid}/report-paid")->assertOk()->json();

        $this->assertSame($first['payment_reported_at'], $second['payment_reported_at'], 'a repeat report must not bump the timestamp');
        $this->assertSame('open', $second['status']);

        $this->assertSame(1, Order::whereNotNull('payment_reported_at')->count());
    }

    public function test_report_paid_on_store_channel_order_404s(): void
    {
        $order = $this->makeOrder(['channel' => 'store']);

        $this->postJson("/shop/api/orders/{$order->uuid}/report-paid")->assertNotFound();

        $this->assertNull($order->fresh()->payment_reported_at);
    }

    public function test_report_paid_on_already_paid_order_is_a_noop(): void
    {
        $order = $this->makeOrder(['status' => 'paid', 'paid_at' => now()]);

        $payload = $this->postJson("/shop/api/orders/{$order->uuid}/report-paid")
            ->assertOk()
            ->json();

        $this->assertNull($payload['payment_reported_at']);
        $this->assertSame('paid', $payload['status']);
        $this->assertNull($order->fresh()->payment_reported_at);
    }

    public function test_report_paid_on_cod_order_is_a_noop(): void
    {
        $order = $this->makeOrder(['payment_mode' => null]);

        $payload = $this->postJson("/shop/api/orders/{$order->uuid}/report-paid")
            ->assertOk()
            ->json();

        $this->assertNull($payload['payment_reported_at']);
        $this->assertNull($order->fresh()->payment_reported_at);
    }

    public function test_order_status_hides_qr_once_payment_reported(): void
    {
        $order = $this->makeOrder();

        // Before reporting: the QR is live.
        $before = $this->getJson("/shop/api/orders/{$order->uuid}")->assertOk()->json();
        $this->assertNotNull($before['upi_uri']);

        $this->postJson("/shop/api/orders/{$order->uuid}/report-paid")->assertOk();

        // A later poll (not just the report-paid response itself) must also hide it.
        $after = $this->getJson("/shop/api/orders/{$order->uuid}")->assertOk()->json();
        $this->assertNull($after['upi_uri']);
        $this->assertNull($after['upi_id']);
        $this->assertNotNull($after['payment_reported_at']);
    }
}
