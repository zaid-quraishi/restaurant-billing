<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

// Three routes change the lines of an open bill: add items, reduce a line, cancel a kitchen
// ticket. After each one subtotal, tax and total must match the lines that remain, the receipt
// must add up to its own total, and the discount the cashier entered must be left alone.
class ItemMutationInvariantTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsOwner(): User
    {
        $user = User::factory()->create(['role' => 'owner']);
        $this->actingAs($user);

        return $user;
    }

    private function menuItem(string $name, float $price, float $gstRate): MenuItem
    {
        $cat = Category::create(['name' => 'Mains', 'station' => 'Kitchen', 'is_active' => true]);

        return MenuItem::create([
            'category_id' => $cat->id,
            'name' => $name,
            'price' => $price,
            'gst_rate' => $gstRate,
            'is_veg' => true,
        ]);
    }

    // Real create-order route, always open (no payment_mode) so addItems/reduceItem/
    // cancelKot can all act on it afterward.
    private function openOrder(array $items): array
    {
        return $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'takeaway',
            'payment_mode' => null,
            'items' => $items,
        ])->assertStatus(201)->json();
    }

    // Tolerates the U+2212 minus and thousands separators.
    private function extractMoney(string $html, string $label): float
    {
        $ok = preg_match('/'.preg_quote($label, '/').'<\/span>\s*<span[^>]*>[^\d]*([\d,]+\.\d{2})/u', $html, $m);
        $this->assertSame(1, $ok, "Could not find a \"{$label}\" money line in the receipt HTML.");

        return (float) str_replace(',', '', $m[1]);
    }

    // Three totals-block shapes: CGST+SGST (GSTIN set), combined GST line (no
    // GSTIN), and NO tax line at all on a zero-tax bill (e.g. fully discounted —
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

    // A bill without a discount has no such line.
    private function extractDiscount(string $html): float
    {
        return str_contains($html, '>Discount<') ? $this->extractMoney($html, 'Discount') : 0.0;
    }

    // Asserts the three-way conservation invariant against a live order JSON payload
    // (subtotal/tax/total/discount/items as returned by the route under test), plus
    // an independent cross-check of subtotal/tax derived from the item lines themselves.
    private function assertConserves(array $order, string $url): void
    {
        $subtotal = (float) $order['subtotal'];
        $tax = (float) $order['tax'];
        $discount = (float) $order['discount'];
        $total = (float) $order['total'];

        $lineSubtotal = array_sum(array_map(fn (array $i) => (float) $i['line_total'], $order['items']));
        // Mirror recompute(): the discount reduces the taxable base (Sec 15(3)(a)),
        // so per-line GST applies to each line's share of the discounted goods value.
        $effective = min($discount, $lineSubtotal);
        $ratio = $lineSubtotal > 0 ? ($lineSubtotal - $effective) / $lineSubtotal : 0.0;
        $lineTax = array_sum(array_map(
            fn (array $i) => round((float) $i['line_total'] * $ratio * (float) $i['gst_rate'] / 100, 2),
            $order['items']
        ));

        $this->assertLessThanOrEqual(0.01, abs($lineSubtotal - $subtotal), sprintf(
            'subtotal equals sum of remaining line totals expected=%.2f actual=%.2f delta=%.2f url=%s',
            $lineSubtotal, $subtotal, abs($lineSubtotal - $subtotal), $url
        ));

        $this->assertLessThanOrEqual(0.01, abs($lineTax - $tax), sprintf(
            'tax equals sum of per line gst expected=%.2f actual=%.2f delta=%.2f url=%s',
            $lineTax, $tax, abs($lineTax - $tax), $url
        ));

        $effective = min($discount, $subtotal + $tax);
        $expectedTotal = max(0, round($subtotal + $tax - $effective, 2));
        $this->assertLessThanOrEqual(0.01, abs($expectedTotal - $total), sprintf(
            'total equals subtotal plus tax minus capped discount expected=%.2f actual=%.2f delta=%.2f url=%s',
            $expectedTotal, $total, abs($expectedTotal - $total), $url
        ));
    }

    // Receipt-level reconciliation: whatever the receipt actually prints for
    // Subtotal/Discount/Tax must sum to its own printed Total.
    private function assertReceiptReconciles(int $orderId): void
    {
        $receiptUrl = "/orders/{$orderId}/receipt";
        $html = $this->get($receiptUrl)->assertOk()->getContent();

        $subtotal = $this->extractMoney($html, 'Subtotal');
        $discount = $this->extractDiscount($html);
        $tax = $this->extractTax($html);
        $total = $this->extractMoney($html, 'Total');

        $expected = $subtotal - $discount + $tax;
        $delta = abs($expected - $total);

        $this->assertLessThanOrEqual(0.01, $delta, sprintf(
            'receipt lines sum to total expected=%.2f actual=%.2f delta=%.2f url=%s',
            $expected, $total, $delta, $receiptUrl
        ));
    }

    // Two GST rates (5% and 12%), so taxing the bill as one lump would give a different number.
    public function test_conservation_after_adding_items_to_an_open_order(): void
    {
        $x = $this->menuItem('Mutation Item X', 100.00, 5);
        $y = $this->menuItem('Mutation Item Y', 60.00, 12);
        $this->actingAsOwner();

        $order = $this->openOrder([['menu_item_id' => $x->id, 'qty' => 2]]);
        // Pre-addItems sanity: 200.00 subtotal, 10.00 tax, 210.00 total.
        $this->assertEqualsWithDelta(200.00, (float) $order['subtotal'], 0.01);
        $this->assertEqualsWithDelta(10.00, (float) $order['tax'], 0.01);

        $addUrl = "/api/orders/{$order['id']}/items";
        $after = $this->postJson($addUrl, [
            'items' => [['menu_item_id' => $y->id, 'qty' => 1]],
        ])->assertOk()->json();

        // Pinned numbers: 200.00 + 60.00 = 260.00 subtotal; 10.00 + 7.20 = 17.20 tax;
        // 277.20 total (no discount). Sum-then-round on 260*avg-rate would NOT give
        // these figures, so this also catches a regression to bill-level tax.
        $this->assertEqualsWithDelta(260.00, (float) $after['subtotal'], 0.01, sprintf(
            'addItems_subtotal_rises_by_new_line expected=%.2f actual=%.2f delta=%.2f url=%s',
            260.00, (float) $after['subtotal'], abs(260.00 - (float) $after['subtotal']), $addUrl
        ));
        $this->assertEqualsWithDelta(17.20, (float) $after['tax'], 0.01, sprintf(
            'addItems_tax_summed_per_line expected=%.2f actual=%.2f delta=%.2f url=%s',
            17.20, (float) $after['tax'], abs(17.20 - (float) $after['tax']), $addUrl
        ));
        $this->assertEqualsWithDelta(277.20, (float) $after['total'], 0.01, sprintf(
            'addItems_total_reconciles expected=%.2f actual=%.2f delta=%.2f url=%s',
            277.20, (float) $after['total'], abs(277.20 - (float) $after['total']), $addUrl
        ));

        $this->assertConserves($after, $addUrl);
        $this->assertReceiptReconciles((int) $after['id']);
    }

    // Route 2/3: POST api/orders/{order}/items/{item}/reduce. Order has TWO lines
    // (Z reduced, W untouched) so "subtotal == sum of remaining line_totals" is a
    // real sum across lines, not a single-line coincidence. GST rate 18% on a
    // 45.50-unit-price line is chosen so a naive recompute (e.g. re-deriving tax
    // from the OLD qty, or from unit_price without the new qty) is caught.
    public function test_conservation_after_reducing_an_item_qty(): void
    {
        $z = $this->menuItem('Mutation Item Z', 45.50, 18);
        $w = $this->menuItem('Mutation Item W', 30.00, 5);
        $this->actingAsOwner();

        $order = $this->openOrder([
            ['menu_item_id' => $z->id, 'qty' => 3],
            ['menu_item_id' => $w->id, 'qty' => 1],
        ]);
        // Pre-reduce sanity: 136.50 + 30.00 = 166.50 subtotal; 24.57 + 1.50 = 26.07 tax.
        $this->assertEqualsWithDelta(166.50, (float) $order['subtotal'], 0.01);
        $this->assertEqualsWithDelta(26.07, (float) $order['tax'], 0.01);

        $zLineId = collect($order['items'])->firstWhere('name', 'Mutation Item Z')['id'];

        $reduceUrl = "/api/orders/{$order['id']}/items/{$zLineId}/reduce";
        $after = $this->postJson($reduceUrl, ['qty' => 1])->assertOk()->json();

        // Z: qty 3 -> 2, line_total 136.50 -> 91.00, tax 24.57 -> 16.38.
        // W untouched: 30.00 / 1.50. Combined: subtotal 121.00, tax 17.88.
        $this->assertEqualsWithDelta(121.00, (float) $after['subtotal'], 0.01, sprintf(
            'reduceItem_subtotal_drops_by_reduced_units expected=%.2f actual=%.2f delta=%.2f url=%s',
            121.00, (float) $after['subtotal'], abs(121.00 - (float) $after['subtotal']), $reduceUrl
        ));
        $this->assertEqualsWithDelta(17.88, (float) $after['tax'], 0.01, sprintf(
            'reduceItem_tax_recomputed_from_new_qty expected=%.2f actual=%.2f delta=%.2f url=%s',
            17.88, (float) $after['tax'], abs(17.88 - (float) $after['tax']), $reduceUrl
        ));
        $this->assertEqualsWithDelta(138.88, (float) $after['total'], 0.01, sprintf(
            'reduceItem_total_reconciles expected=%.2f actual=%.2f delta=%.2f url=%s',
            138.88, (float) $after['total'], abs(138.88 - (float) $after['total']), $reduceUrl
        ));

        $this->assertConserves($after, $reduceUrl);
        $this->assertReceiptReconciles((int) $after['id']);
    }

    // Route 3/3: POST api/kots/{kot}/cancel. Order gets TWO KOTs — the founding
    // round (P) via /api/orders, a second round (Q) via addItems — then the SECOND
    // KOT is cancelled via the real cancel route. Q's line must drop out of
    // subtotal/tax/total entirely (Order::items() filters cancelled_at IS NULL —
    // driven here through the API, never asserted against a hand-set DB column).
    public function test_conservation_after_cancelling_a_kot(): void
    {
        $p = $this->menuItem('Mutation Item P', 80.00, 5);
        $q = $this->menuItem('Mutation Item Q', 120.00, 12);
        $this->actingAsOwner();

        $order = $this->openOrder([['menu_item_id' => $p->id, 'qty' => 1]]);
        $this->assertEqualsWithDelta(84.00, (float) $order['total'], 0.01);

        $addUrl = "/api/orders/{$order['id']}/items";
        $withSecondRound = $this->postJson($addUrl, [
            'items' => [['menu_item_id' => $q->id, 'qty' => 1]],
        ])->assertOk()->json();

        // Sanity: both rounds now on the bill. 80.00 + 120.00 = 200.00 subtotal;
        // 4.00 + 14.40 = 18.40 tax; 218.40 total.
        $this->assertEqualsWithDelta(200.00, (float) $withSecondRound['subtotal'], 0.01);
        $this->assertEqualsWithDelta(18.40, (float) $withSecondRound['tax'], 0.01);

        $secondKotId = $withSecondRound['last_kot_id'];
        $this->assertNotNull($secondKotId, 'addItems must return last_kot_id for the fired round.');

        $cancelUrl = "/api/kots/{$secondKotId}/cancel";
        $cancelled = $this->postJson($cancelUrl)->assertOk()->json();
        $after = $cancelled['order'];

        // Q's line must be gone: bill reverts EXACTLY to the P-only state (84.00),
        // not merely "changed" — pinning it proves cancellation, not coincidence.
        $this->assertCount(1, $after['items'], sprintf(
            'cancelKot_drops_cancelled_lines_from_items expected=1 actual=%d url=%s',
            count($after['items']), $cancelUrl
        ));
        $this->assertEqualsWithDelta(80.00, (float) $after['subtotal'], 0.01, sprintf(
            'cancelKot_subtotal_reverts_to_surviving_lines expected=%.2f actual=%.2f delta=%.2f url=%s',
            80.00, (float) $after['subtotal'], abs(80.00 - (float) $after['subtotal']), $cancelUrl
        ));
        $this->assertEqualsWithDelta(4.00, (float) $after['tax'], 0.01, sprintf(
            'cancelKot_tax_reverts_to_surviving_lines expected=%.2f actual=%.2f delta=%.2f url=%s',
            4.00, (float) $after['tax'], abs(4.00 - (float) $after['tax']), $cancelUrl
        ));
        $this->assertEqualsWithDelta(84.00, (float) $after['total'], 0.01, sprintf(
            'cancelKot_total_reverts_to_surviving_lines expected=%.2f actual=%.2f delta=%.2f url=%s',
            84.00, (float) $after['total'], abs(84.00 - (float) $after['total']), $cancelUrl
        ));

        $this->assertConserves($after, $cancelUrl);
        $this->assertReceiptReconciles((int) $after['id']);
    }

    // A discount of 500 on a 210 bill, then the bill grows to 367.50. The stored discount must
    // stay 500, and the receipt must cap it at the new amount.
    public function test_add_items_raises_the_bill_without_ever_shrinking_the_stored_discount(): void
    {
        $a = $this->menuItem('Mutation Item A', 200.00, 5);
        $b = $this->menuItem('Mutation Item B', 150.00, 5);
        $this->actingAsOwner();

        $order = $this->openOrder([['menu_item_id' => $a->id, 'qty' => 1]]);
        // Bill before discount: 200.00 subtotal, 10.00 tax, 210.00 total.
        $this->assertEqualsWithDelta(210.00, (float) $order['total'], 0.01);

        // The bill grows from 210.00 to 367.50.
        $discountUrl = "/api/orders/{$order['id']}/discount";
        $discounted = $this->postJson($discountUrl, ['discount' => 500])->assertOk()->json();

        $this->assertEqualsWithDelta(500.00, (float) $discounted['discount'], 0.01);
        // Total clamps to 0 (effective discount capped at the 210.00 bill).
        $this->assertEqualsWithDelta(0.00, (float) $discounted['total'], 0.01);

        // Real cashier route (the one this file owns): add a second line, growing
        // the bill from 210.00 to 367.50 (200 + 150 subtotal, 10 + 7.50 tax).
        $addUrl = "/api/orders/{$order['id']}/items";
        $after = $this->postJson($addUrl, [
            'items' => [['menu_item_id' => $b->id, 'qty' => 1]],
        ])->assertOk()->json();

        $this->assertEqualsWithDelta(350.00, (float) $after['subtotal'], 0.01);
        // Discount (500, clamped to the 350 subtotal) wipes the whole taxable
        // base — Sec 15(3)(a) — so tax on this fully-discounted bill is zero.
        $this->assertEqualsWithDelta(0.00, (float) $after['tax'], 0.01);

        // THE core assertion: stored discount is BYTE-FOR-BYTE unchanged at 500 —
        // never shrunk toward the old 210 bill, and never bumped either.
        $storedDiscount = (float) $after['discount'];
        $this->assertEqualsWithDelta(500.00, $storedDiscount, 0.01, sprintf(
            'stored discount never shrunk by addItems expected=%.2f actual=%.2f delta=%.2f url=%s',
            500.00, $storedDiscount, abs(500.00 - $storedDiscount), $addUrl
        ));

        // Total re-derives from the NEW bill: effective = min(500, 367.50) = 367.50,
        // so total = max(0, round(367.50 - 367.50, 2)) = 0.00 again (still fully
        // covered by the oversized discount, but against the GROWN bill now).
        $this->assertEqualsWithDelta(0.00, (float) $after['total'], 0.01, sprintf(
            'addItems_total_reclamps_to_grown_bill expected=%.2f actual=%.2f delta=%.2f url=%s',
            0.00, (float) $after['total'], abs(0.00 - (float) $after['total']), $addUrl
        ));

        $this->assertConserves($after, $addUrl);

        // Receipt: displayed discount must show the NEW cap (367.50) — proving the
        // display layer re-derives from the CURRENT bill on every render, not a
        // value frozen at the moment the discount was entered (210.00) and not the
        // raw stored 500.00 either.
        $receiptUrl = "/orders/{$after['id']}/receipt";
        $html = $this->get($receiptUrl)->assertOk()->getContent();
        $printedDiscount = $this->extractMoney($html, 'Discount');

        // Clamped to the grown SUBTOTAL (350) — the discount reduces the taxable
        // goods value (Sec 15(3)(a)), so subtotal is its ceiling, not subtotal+tax.
        $this->assertEqualsWithDelta(350.00, $printedDiscount, 0.01, sprintf(
            'receipt discount reclamps to grown bill not old bill or raw value expected=%.2f actual=%.2f delta=%.2f url=%s',
            350.00, $printedDiscount, abs(350.00 - $printedDiscount), $receiptUrl
        ));

        $this->assertReceiptReconciles((int) $after['id']);
    }

    // CGST Act Sec 15(3)(a): GST is charged on the discounted value. 200 at 5% with a 20 discount:
    // taxable 180, tax 9.00, total 189.00.
    public function test_discount_reduces_the_taxable_base_before_gst(): void
    {
        $a = $this->menuItem('Taxable Base Item', 200.00, 5);
        $this->actingAsOwner();

        $order = $this->openOrder([['menu_item_id' => $a->id, 'qty' => 1]]);

        $discounted = $this->postJson(
            "/api/orders/{$order['id']}/discount",
            ['discount' => 20]
        )->assertOk()->json();

        $this->assertEqualsWithDelta(200.00, (float) $discounted['subtotal'], 0.001);
        $this->assertEqualsWithDelta(9.00, (float) $discounted['tax'], 0.001, 'GST must be charged on the discounted base (180 @ 5%)');
        $this->assertEqualsWithDelta(189.00, (float) $discounted['total'], 0.001);

        $this->assertReceiptReconciles((int) $discounted['id']);
    }
}
