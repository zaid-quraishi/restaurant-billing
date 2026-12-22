<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

// A discount larger than the bill is stored as entered and capped in the total, so the receipt
// has to cap the printed discount as well. Otherwise the lines of a tax invoice do not add up
// to its total.
class ReceiptArithmeticInvariantTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsOwner(): User
    {
        $user = User::factory()->create(['role' => 'owner']);
        $this->actingAs($user);

        return $user;
    }

    // Reads the amount printed next to a label: tolerates the rupee sign, the U+2212 minus and
    // thousands separators.
    private function extractMoney(string $html, string $label): float
    {
        $ok = preg_match('/'.preg_quote($label, '/').'<\/span>\s*<span[^>]*>[^\d]*([\d,]+\.\d{2})/u', $html, $m);
        $this->assertSame(1, $ok, "Could not find a \"{$label}\" money line in the receipt HTML.");

        return (float) str_replace(',', '', $m[1]);
    }

    // The totals block has three shapes (receipt.blade.php): CGST+SGST when the shop
    // has a GSTIN, a single combined "GST" line when it doesn't, and NO tax line at
    // all on a zero-tax bill (e.g. fully discounted — the discount wiped the taxable
    // base, so printing "CGST ₹0.00" would be a Bill-of-Supply contradiction).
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

    // What the bill should be, computed from the raw line totals, tax rates and entered discount.
    // It does not read the order's own subtotal, tax or total, because those are the output under
    // test.
    private function expectedFromSourceOfTruth(Order $order, float $enteredDiscount): array
    {
        $subtotal = 0.0;
        foreach ($order->items()->get(['line_total', 'gst_rate']) as $item) {
            $subtotal += (float) $item->line_total;
        }

        // Same statutory formula as recompute() — reimplemented independently here,
        // not read back from anything the app computed: the discount reduces the
        // TAXABLE goods value (CGST Act Sec 15(3)(a)), so it clamps to the subtotal
        // and tax is per-line on the discounted proportion.
        $discount = min($enteredDiscount, $subtotal);
        $ratio = $subtotal > 0 ? ($subtotal - $discount) / $subtotal : 0.0;
        $tax = 0.0;
        foreach ($order->items()->get(['line_total', 'gst_rate']) as $item) {
            $tax += round((float) $item->line_total * $ratio * (float) $item->gst_rate / 100, 2);
        }
        $total = max(0, round($subtotal - $discount + $tax, 2));

        return compact('subtotal', 'tax', 'discount', 'total');
    }

    public function test_receipt_line_items_sum_to_the_printed_total_when_discount_exceeds_the_bill(): void
    {
        $owner = $this->actingAsOwner();
        $enteredDiscount = 500.0;

        Setting::current()->update(['gstin' => '22AAAAA0000A1Z5', 'address' => '12 MG Road, Pune']);

        $order = Order::create([
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'channel' => 'store',
            'status' => 'open',
            'subtotal' => 0, 'tax' => 0, 'discount' => 0, 'total' => 0,
        ]);
        $order->items()->create([
            'name' => 'Paneer Tikka', 'station' => 'Kitchen',
            'unit_price' => 200, 'gst_rate' => 5, 'qty' => 1, 'line_total' => 200,
        ]);

        // Real cashier route: enter a Rs 500 discount on a Rs 200 (+ Rs 10 tax) bill.
        $this->actingAs($owner);

        $discountResponse = $this->postJson("/api/orders/{$order->id}/discount", ['discount' => $enteredDiscount]);
        $discountResponse->assertOk();

        $receiptUrl = "/orders/{$order->id}/receipt";
        $receiptResponse = $this->get($receiptUrl);
        $receiptResponse->assertOk();
        $html = $receiptResponse->getContent();

        $subtotal = $this->extractMoney($html, 'Subtotal');
        $discount = $this->extractMoney($html, 'Discount');
        $tax = $this->extractTax($html);
        $total = $this->extractMoney($html, 'Total');

        // (1) INTERNAL consistency — the four printed numbers agree with each other. Still
        // worth having (catches e.g. a stray rounding drift between lines), but on its own
        // it's a self-referential check: an artifact that is wrong in a uniform way (every
        // number computed from the same broken tax, say) sails through it undetected.
        $selfConsistencyExpected = $subtotal - $discount + $tax;
        $selfConsistencyDelta = abs($selfConsistencyExpected - $total);

        $this->assertLessThanOrEqual(0.01, $selfConsistencyDelta, sprintf(
            'receipt lines sum to total expected=%.2f actual=%.2f delta=%.2f url=%s',
            $selfConsistencyExpected, $total, $selfConsistencyDelta, $receiptUrl
        ));

        // (2) EXTERNAL oracle — the printed numbers agree with money computed independently
        // from the order's own raw item facts (never from the render, never from anything
        // recompute() output). This is the check that actually catches a wrong-but-internally
        // -consistent receipt, e.g. GST computed as zero everywhere.
        $expected = $this->expectedFromSourceOfTruth($order->fresh(), $enteredDiscount);

        foreach (['subtotal' => $subtotal, 'tax' => $tax, 'discount' => $discount, 'total' => $total] as $label => $actual) {
            $this->assertEqualsWithDelta($expected[$label], $actual, 0.01, sprintf(
                'receipt %s_matches_source_of_truth expected=%.2f actual=%.2f url=%s',
                $label, $expected[$label], $actual, $receiptUrl
            ));
        }
    }
}
