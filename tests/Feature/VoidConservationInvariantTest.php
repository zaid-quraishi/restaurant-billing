<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

// A valid discount can exceed the bill once a line is removed. The entered discount stays as
// it was, the totals still add up, and so does the printed receipt.
class VoidConservationInvariantTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsOwner(): User
    {
        $user = User::factory()->create(['role' => 'owner']);
        $this->actingAs($user);

        return $user;
    }

    // Copied from ReceiptArithmeticInvariantTest — same U+2212-minus-sign /
    // number_format()-thousands-separator handling.
    private function extractMoney(string $html, string $label): float
    {
        $ok = preg_match('/'.preg_quote($label, '/').'<\/span>\s*<span[^>]*>[^\d]*([\d,]+\.\d{2})/u', $html, $m);
        $this->assertSame(1, $ok, "Could not find a \"{$label}\" money line in the receipt HTML.");

        return (float) str_replace(',', '', $m[1]);
    }

    // Copied from ReceiptArithmeticInvariantTest — handles all three totals-block
    // shapes (CGST+SGST when GSTIN is set, a single combined GST line otherwise,
    // and NO tax line at all on a zero-tax bill — e.g. fully-discounted, where
    // the discount wiped the taxable base).
    private function extractTax(string $html): float
    {
        if (str_contains($html, '>CGST<')) {
            return $this->extractMoney($html, 'CGST') + $this->extractMoney($html, 'SGST');
        }
        if (str_contains($html, '>GST<')) {
            return $this->extractMoney($html, 'GST');
        }

        return 0.0;
    }

    public function test_deleting_a_line_item_after_a_legitimate_discount_still_reconciles(): void
    {
        $owner = $this->actingAsOwner();

        Setting::current()->update(['gstin' => '22AAAAA0000A1Z5', 'address' => '12 MG Road, Pune']);

        $order = Order::create([
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'channel' => 'store',
            'status' => 'open',
            'subtotal' => 0, 'tax' => 0, 'discount' => 0, 'total' => 0,
        ]);
        // Rs 150 line that will be deleted, Rs 50 line that stays — a Rs 200
        // bill (150 + 50) up front, matching the discount entered on it below.
        $deleteItem = $order->items()->create([
            'name' => 'Butter Chicken', 'station' => 'Kitchen',
            'unit_price' => 150, 'gst_rate' => 5, 'qty' => 1, 'line_total' => 150,
        ]);
        $keepItem = $order->items()->create([
            'name' => 'Paneer Tikka', 'station' => 'Kitchen',
            'unit_price' => 50, 'gst_rate' => 5, 'qty' => 1, 'line_total' => 50,
        ]);

        [$order, $keepItemId, $deleteItemId] = [$order, $keepItem->id, $deleteItem->id];

        // Real cashier route: Rs 200 discount on the current Rs 200 (+ Rs 10 tax)
        // bill — legitimate, doesn't even hit the cap yet (200 <= 210).
        $this->actingAs($owner);

        $discountResponse = $this->postJson("/api/orders/{$order->id}/discount", ['discount' => 200]);
        $discountResponse->assertOk();

        // Real cashier route: delete the Rs 150 line. Only the Rs 50 line remains,
        // so the bill shrinks to Rs 50 (+ Rs 2.50 tax) — but the stored discount
        // stays 200 by design, now exceeding the shrunk bill.
        $this->actingAs($owner);

        $deleteResponse = $this->deleteJson("/api/orders/{$order->id}/items/{$deleteItemId}");
        $deleteResponse->assertOk();

        $fresh = $deleteResponse->json();
        $subtotal = (float) $fresh['subtotal'];
        $tax = (float) $fresh['tax'];
        $storedDiscount = (float) $fresh['discount'];
        $total = (float) $fresh['total'];

        // Removing a line must not shrink the stored discount.
        $this->assertEqualsWithDelta(200.0, $storedDiscount, 0.01, sprintf(
            'stored discount never shrunk by delete expected=%.2f actual=%.2f delta=%.2f url=%s',
            200.0, $storedDiscount, abs(200.0 - $storedDiscount), "/api/orders/{$order->id}/items/{$deleteItemId}"
        ));

        // (a) Order-level reconciliation: subtotal - min(discount, subtotal+tax) + tax
        // must equal the stored total, using the SAME cap recompute() itself applies.
        $effective = min($storedDiscount, $subtotal + $tax);
        $expectedTotal = max(0, round($subtotal + $tax - $effective, 2));
        $delta = abs($expectedTotal - $total);

        $this->assertLessThanOrEqual(0.01, $delta, sprintf(
            'order totals reconcile after item delete expected=%.2f actual=%.2f delta=%.2f url=%s',
            $expectedTotal, $total, $delta, "/api/orders/{$order->id}"
        ));

        // (b) Receipt-level: the printed lines (Subtotal - Discount + GST) must sum
        // to the printed Total — using whatever the receipt actually prints for
        // Discount (the display-layer cap), not the raw stored value.
        $receiptUrl = "/orders/{$order->id}/receipt";
        $receiptResponse = $this->get($receiptUrl);
        $receiptResponse->assertOk();
        $html = $receiptResponse->getContent();

        $printedSubtotal = $this->extractMoney($html, 'Subtotal');
        $printedDiscount = $this->extractMoney($html, 'Discount');
        $printedTax = $this->extractTax($html);
        $printedTotal = $this->extractMoney($html, 'Total');

        $expectedPrintedTotal = $printedSubtotal - $printedDiscount + $printedTax;
        $receiptDelta = abs($expectedPrintedTotal - $printedTotal);

        $this->assertLessThanOrEqual(0.01, $receiptDelta, sprintf(
            'receipt lines sum to total after item delete expected=%.2f actual=%.2f delta=%.2f url=%s',
            $expectedPrintedTotal, $printedTotal, $receiptDelta, $receiptUrl
        ));

        // The receipt must print the CAPPED discount (50.00 — the shrunk bill's
        // SUBTOTAL: the discount reduces the taxable goods value per Sec 15(3)(a),
        // so subtotal is its ceiling), never the raw 200 the cashier originally
        // entered — the exact display-layer guard on the void/reduce path.
        $this->assertEqualsWithDelta(50.0, $printedDiscount, 0.01, sprintf(
            'receipt discount capped to shrunk bill expected=%.2f actual=%.2f delta=%.2f url=%s',
            50.0, $printedDiscount, abs(50.0 - $printedDiscount), $receiptUrl
        ));
    }
}
