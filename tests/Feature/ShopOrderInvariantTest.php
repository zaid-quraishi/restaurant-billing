<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Query;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

// The storefront routes are public, so whatever a client sends: prices come from the server's
// menu, an online uuid never resolves to an in-store bill, and a retry returns the first
// order.
class ShopOrderInvariantTest extends TestCase
{
    use RefreshDatabase;

    private function menuItem(string $name, float $price, float $gstRate = 5): MenuItem
    {
        // firstOrCreate does not load the column default, so set it explicitly.
        Setting::current()->update(['online_ordering' => true]);

        $cat = Category::create(['name' => 'Mains', 'station' => 'Kitchen', 'is_active' => true]);

        return MenuItem::create([
            'category_id' => $cat->id,
            'name' => $name,
            'price' => $price,
            'gst_rate' => $gstRate,
            'is_veg' => true,
            'is_active' => true,
        ]);
    }

    private function baseOrderBody(int $menuItemId, array $overrides = []): array
    {
        return array_merge([
            'uuid' => (string) Str::uuid(),
            'items' => [
                ['menu_item_id' => $menuItemId, 'qty' => 2],
            ],
            'customer' => ['name' => 'Asha Kulkarni', 'phone' => '9876543210'],
            'service' => 'pickup',
            'payment' => 'upi',
        ], $overrides);
    }

    // ---- placeOrder: reconciliation ----

    public function test_place_order_reconciles_from_its_own_stored_line_items(): void
    {
        $item = $this->menuItem('Veg Thali', 180.00, 5);

        $response = $this->postJson('/shop/api/orders', $this->baseOrderBody($item->id));
        $response->assertStatus(201);
        $order = $response->json();

        // Independently re-derived from the real menu item's own server-side price —
        // never re-using the app's formula on the app's own output.
        $expectedSubtotal = round(180.00 * 2, 2);
        $expectedTax = round($expectedSubtotal * 5 / 100, 2);
        $expectedTotal = round($expectedSubtotal + $expectedTax, 2);

        $deltaSubtotal = abs($expectedSubtotal - (float) $order['subtotal']);
        $deltaTax = abs($expectedTax - (float) $order['tax']);
        $deltaTotal = abs($expectedTotal - (float) $order['total']);

        $this->assertLessThanOrEqual(0.01, $deltaSubtotal, sprintf(
            'place order subtotal from server price expected=%.2f actual=%.2f delta=%.2f url=%s',
            $expectedSubtotal, (float) $order['subtotal'], $deltaSubtotal, '/shop/api/orders'
        ));
        $this->assertLessThanOrEqual(0.01, $deltaTax, sprintf(
            'place order tax from server price expected=%.2f actual=%.2f delta=%.2f url=%s',
            $expectedTax, (float) $order['tax'], $deltaTax, '/shop/api/orders'
        ));
        $this->assertLessThanOrEqual(0.01, $deltaTotal, sprintf(
            'place order total from server price expected=%.2f actual=%.2f delta=%.2f url=%s',
            $expectedTotal, (float) $order['total'], $deltaTotal, '/shop/api/orders'
        ));

        // Cross-check: the persisted order's totals must reconcile from its OWN
        // stored line items (line_total/gst_rate), read straight back out of the DB —
        // not merely equal the request-time echo.
        $fresh = Order::where('uuid', $order['uuid'])->with('items')->first();
        $lineSubtotal = $fresh->items->sum(fn ($i) => (float) $i->line_total);
        $lineTax = $fresh->items->sum(fn ($i) => round((float) $i->line_total * (float) $i->gst_rate / 100, 2));

        $dbCheck = [
            'subtotal' => (float) $fresh->subtotal, 'line_subtotal' => $lineSubtotal,
            'tax' => (float) $fresh->tax, 'line_tax' => $lineTax,
        ];

        $deltaLineSubtotal = abs($dbCheck['subtotal'] - $dbCheck['line_subtotal']);
        $deltaLineTax = abs($dbCheck['tax'] - $dbCheck['line_tax']);

        $this->assertLessThanOrEqual(0.01, $deltaLineSubtotal, sprintf(
            'place order subtotal reconciles from own lines expected=%.2f actual=%.2f delta=%.2f url=%s',
            $dbCheck['line_subtotal'], $dbCheck['subtotal'], $deltaLineSubtotal, '/shop/api/orders'
        ));
        $this->assertLessThanOrEqual(0.01, $deltaLineTax, sprintf(
            'place order tax reconciles from own lines expected=%.2f actual=%.2f delta=%.2f url=%s',
            $dbCheck['line_tax'], $dbCheck['tax'], $deltaLineTax, '/shop/api/orders'
        ));
    }

    // ---- placeOrder: CRITICAL probe — client-supplied price/discount/total must never be honoured ----

    public function test_place_order_ignores_client_supplied_line_price_and_charges_the_servers_menu_price(): void
    {
        $item = $this->menuItem('Butter Chicken', 350.00, 5);

        $body = $this->baseOrderBody($item->id, [
            'items' => [
                // Hostile client tries to buy a Rs 350 item for one paisa, under every
                // plausible field name a naive implementation might read.
                ['menu_item_id' => $item->id, 'qty' => 2, 'unit_price' => 0.01, 'price' => 0.01, 'line_total' => 0.02],
            ],
        ]);

        $response = $this->postJson('/shop/api/orders', $body);
        $response->assertStatus(201);
        $order = $response->json();

        $expectedSubtotal = round(350.00 * 2, 2); // 700.00 — the server's real price, not 0.02
        $actualSubtotal = (float) $order['subtotal'];
        $delta = abs($expectedSubtotal - $actualSubtotal);

        $this->assertLessThanOrEqual(0.01, $delta, sprintf(
            'place order client price not honoured expected=%.2f actual=%.2f delta=%.2f url=%s',
            $expectedSubtotal, $actualSubtotal, $delta, '/shop/api/orders'
        ));

        $storedPrice = Order::where('uuid', $order['uuid'])->first()->items->first()->unit_price;
        $this->assertEqualsWithDelta(350.00, (float) $storedPrice, 0.01, sprintf(
            'place order stored unit price is server price expected=350.00 actual=%.2f url=%s',
            (float) $storedPrice, '/shop/api/orders'
        ));
    }

    public function test_place_order_ignores_client_supplied_discount_total_and_status(): void
    {
        $item = $this->menuItem('Masala Dosa', 120.00, 5);

        $body = $this->baseOrderBody($item->id, [
            // Hostile client tries to zero the bill and mark it already paid via
            // fields the storefront form never sends.
            'discount' => 999999,
            'total' => 0.01,
            'subtotal' => 0.01,
            'tax' => 0,
            'status' => 'paid',
            'paid_at' => now()->toIso8601String(),
        ]);

        $response = $this->postJson('/shop/api/orders', $body);
        $response->assertStatus(201);
        $order = $response->json();

        $expectedSubtotal = round(120.00 * 2, 2);
        $expectedTax = round($expectedSubtotal * 5 / 100, 2);
        $expectedTotal = round($expectedSubtotal + $expectedTax, 2);

        $this->assertEqualsWithDelta($expectedTotal, (float) $order['total'], 0.01, sprintf(
            'place order client total not honoured expected=%.2f actual=%.2f url=%s',
            $expectedTotal, (float) $order['total'], '/shop/api/orders'
        ));
        $this->assertSame('open', $order['status'], 'a spoofed status=paid in the request body must never be honoured — placeOrder always opens unpaid');

        $dbOrder = Order::where('uuid', $order['uuid'])->first();
        $this->assertEqualsWithDelta(0.0, (float) $dbOrder->discount, 0.01, 'a spoofed discount field must never reach the stored order — placeOrder has no discount concept at all');
        $this->assertSame('open', $dbOrder->status);
        $this->assertNull($dbOrder->paid_at);
    }

    // ---- reportPaid: must never itself settle the order ----

    public function test_report_paid_never_marks_the_order_paid_or_settled(): void
    {
        $item = $this->menuItem('Filter Coffee', 40.00, 5);

        $order = $this->postJson('/shop/api/orders', $this->baseOrderBody($item->id, ['payment' => 'upi']))
            ->assertStatus(201)->json();

        $response = $this->postJson("/shop/api/orders/{$order['uuid']}/report-paid");
        $response->assertOk();
        $body = $response->json();

        $this->assertSame('open', $body['status'], sprintf(
            'report paid never settles till expected=open actual=%s url=%s',
            $body['status'], "/shop/api/orders/{$order['uuid']}/report-paid"
        ));
        $this->assertNotNull($body['payment_reported_at']);

        $dbOrder = Order::where('uuid', $order['uuid'])->first();
        $this->assertSame('open', $dbOrder->status, 'reportPaid must never itself reconcile the till — only the owner\'s Filament "Mark paid" action may');
        $this->assertNull($dbOrder->paid_at);
    }

    // ---- reportPaid: scoping — must not be reachable for a store-channel bill or a forged uuid ----

    public function test_report_paid_is_scoped_to_online_channel_and_rejects_a_forged_or_store_uuid(): void
    {
        $order = Order::create([
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'channel' => 'store', // a real in-store bill, never placed through the storefront
            'status' => 'open',
            'payment_mode' => 'upi',
            'subtotal' => 500, 'tax' => 25, 'total' => 525,
        ]);
        $order->items()->create([
            'name' => 'Thali', 'station' => 'Kitchen',
            'unit_price' => 500, 'gst_rate' => 5, 'qty' => 1, 'line_total' => 500,
        ]);

        $storeOrder = $order;

        $storeResponse = $this->postJson("/shop/api/orders/{$storeOrder->uuid}/report-paid");
        $storeResponse->assertNotFound();
        $this->assertNull($storeOrder->fresh()->payment_reported_at, 'an in-store bill must never be reachable through the public storefront report-paid route');

        $randomUuid = (string) Str::uuid();
        $forgedResponse = $this->postJson("/shop/api/orders/{$randomUuid}/report-paid");
        $forgedResponse->assertNotFound();
        $this->assertSame(0, Order::where('uuid', $randomUuid)->count(), 'report-paid must never fabricate an order for a uuid that does not exist');
    }

    public function test_report_paid_replay_does_not_double_report_or_change_state(): void
    {
        $item = $this->menuItem('Cold Coffee', 90.00, 5);
        $order = $this->postJson('/shop/api/orders', $this->baseOrderBody($item->id, ['payment' => 'upi']))
            ->assertStatus(201)->json();

        $this->travelTo(now());
        $first = $this->postJson("/shop/api/orders/{$order['uuid']}/report-paid")->assertOk()->json();

        $this->travel(10)->minutes();
        $second = $this->postJson("/shop/api/orders/{$order['uuid']}/report-paid")->assertOk()->json();

        $this->assertSame($first['payment_reported_at'], $second['payment_reported_at'], sprintf(
            'report paid replay is idempotent url=%s',
            "/shop/api/orders/{$order['uuid']}/report-paid"
        ));
        $this->assertSame('open', $second['status']);
    }

    // ---- contact: must validate and never 500 on hostile input ----

    public function test_contact_rejects_missing_required_fields_without_a_500(): void
    {
        $response = $this->postJson('/shop/api/contact', [
            'email' => 'not-even-an-email',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['name', 'message']);
        $this->assertSame(0, Query::count());
    }

    public function test_contact_does_not_500_on_hostile_input_types_and_oversized_strings(): void
    {
        $hostilePayloads = [
            // wrong type for a string field
            ['name' => 'Attacker', 'message' => ['not' => 'a string']],
            // oversized beyond the validated max
            ['name' => str_repeat('A', 5000), 'message' => str_repeat('B', 50000)],
            // null byte, a classic string-handling crasher
            ['name' => "Evil\0Name", 'message' => "Hello\0World"],
            // malformed email
            ['name' => 'Attacker', 'email' => '<script>alert(1)</script>', 'message' => 'hi'],
        ];

        foreach ($hostilePayloads as $payload) {
            $response = $this->postJson('/shop/api/contact', $payload);

            $this->assertNotSame(500, $response->getStatusCode(), sprintf(
                'contact never 500s payload=%s status=%d url=%s',
                json_encode($payload), $response->getStatusCode(), '/shop/api/contact'
            ));
            $this->assertContains($response->getStatusCode(), [201, 422], sprintf(
                'contact never 500s unexpected status=%d for payload=%s',
                $response->getStatusCode(), json_encode($payload)
            ));
        }
    }

    public function test_contact_stores_only_the_validated_fields_for_a_legitimate_submission(): void
    {
        $response = $this->postJson('/shop/api/contact', [
            'name' => 'Ravi Sharma',
            'email' => 'ravi@example.com',
            'phone' => '9876543210',
            'message' => 'Do you deliver past 10pm?',
            // Hostile extra field: Query::$fillable includes handled_at, but contact()
            // must never let a client pre-mark their own query as handled.
            'handled_at' => now()->toIso8601String(),
        ]);

        $response->assertStatus(201);

        $query = Query::first();
        $this->assertSame('Ravi Sharma', $query->name);
        $this->assertNull($query->handled_at, 'a spoofed handled_at must never be honoured on a public submission');
    }
}
