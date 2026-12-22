<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

// GST is rounded per line and then summed. Covers a mixed-rate bill created through the real
// order route, printed by a registered shop (CGST + SGST) and an unregistered one (a single
// line).
class GstRateInvariantTest extends TestCase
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

    // 99.90 + 199.90 at 5%: rounding the sum gives 14.99, rounding each line gives 15.00. The 18%
    // item adds a second rate without rounding of its own: 15.00 + 45.00 = 60.00.
    private function createPaidMixedRateOrder(): array
    {
        $cat = Category::create(['name' => 'Mains', 'is_active' => true]);
        $a = MenuItem::create(['category_id' => $cat->id, 'name' => 'Item A', 'price' => 99.90, 'gst_rate' => 5, 'is_active' => true]);
        $b = MenuItem::create(['category_id' => $cat->id, 'name' => 'Item B', 'price' => 199.90, 'gst_rate' => 5, 'is_active' => true]);
        $c = MenuItem::create(['category_id' => $cat->id, 'name' => 'Item C', 'price' => 250.00, 'gst_rate' => 18, 'is_active' => true]);
        $user = User::factory()->create(['role' => 'cashier']);

        $this->actingAs($user);

        return $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'payment_mode' => 'cash', // paid immediately -> receipt is printable right away
            'items' => [
                ['menu_item_id' => $a->id, 'qty' => 1],
                ['menu_item_id' => $b->id, 'qty' => 1],
                ['menu_item_id' => $c->id, 'qty' => 1],
            ],
        ])->assertStatus(201)->json();
    }

    public function test_gst_is_taxed_per_line_and_split_into_cgst_and_sgst_for_a_registered_shop(): void
    {
        $this->actingAsOwner();
        Setting::current()->update(['gstin' => '22AAAAA0000A1Z5', 'address' => '12 MG Road, Pune']);

        $order = $this->createPaidMixedRateOrder();

        // Order tax is the sum of each line's own rounded tax. Rounding once at the bill level
        // would give 59.99.
        $expectedTax = 60.00;
        $actualTax = (float) $order['tax'];
        $delta = abs($expectedTax - $actualTax);
        $this->assertLessThanOrEqual(0.001, $delta, sprintf(
            'gst taxed per line expected=%.2f actual=%.2f delta=%.2f url=%s',
            $expectedTax, $actualTax, $delta, '/api/orders'
        ));

        // The same sum from the per-line data the server returned.
        $perLineSum = array_sum(array_map(
            fn (array $item) => round((float) $item['line_total'] * (float) $item['gst_rate'] / 100, 2),
            $order['items']
        ));
        $deltaPerLine = abs($perLineSum - $actualTax);
        $this->assertLessThanOrEqual(0.001, $deltaPerLine, sprintf(
            'gst taxed per line matches item data expected=%.2f actual=%.2f delta=%.2f url=%s',
            $perLineSum, $actualTax, $deltaPerLine, '/api/orders'
        ));

        $receiptUrl = "/orders/{$order['id']}/receipt";
        $receiptResponse = $this->get($receiptUrl);
        $receiptResponse->assertOk();
        $html = $receiptResponse->getContent();

        $this->assertStringContainsString('>CGST<', $html);
        $this->assertStringContainsString('>SGST<', $html);
        $this->assertStringNotContainsString('>GST<', $html); // combined line must NOT also render

        // CGST + SGST must equal the order's tax exactly.
        $cgst = $this->extractMoney($html, 'CGST');
        $sgst = $this->extractMoney($html, 'SGST');
        $splitSum = $cgst + $sgst;
        $deltaSplit = abs($splitSum - $actualTax);
        $this->assertLessThanOrEqual(0.001, $deltaSplit, sprintf(
            'cgst plus sgst equals tax expected=%.2f actual=%.2f delta=%.2f url=%s',
            $actualTax, $splitSum, $deltaSplit, $receiptUrl
        ));
    }

    public function test_gst_is_taxed_per_line_and_shown_as_a_single_combined_line_for_an_unregistered_shop(): void
    {
        $this->actingAsOwner();
        // Explicitly unregistered.
        Setting::current()->update(['gstin' => null]);

        $order = $this->createPaidMixedRateOrder();

        $expectedTax = 60.00;
        $actualTax = (float) $order['tax'];
        $delta = abs($expectedTax - $actualTax);
        $this->assertLessThanOrEqual(0.001, $delta, sprintf(
            'gst taxed per line expected=%.2f actual=%.2f delta=%.2f url=%s',
            $expectedTax, $actualTax, $delta, '/api/orders'
        ));

        $receiptUrl = "/orders/{$order['id']}/receipt";
        $receiptResponse = $this->get($receiptUrl);
        $receiptResponse->assertOk();
        $html = $receiptResponse->getContent();

        // An unregistered shop must not print a split-tax invoice.
        $this->assertStringContainsString('>GST<', $html);
        $this->assertStringNotContainsString('>CGST<', $html);
        $this->assertStringNotContainsString('>SGST<', $html);

        // The single GST line equals the order's per-line tax.
        $shownGst = $this->extractMoney($html, 'GST');
        $deltaShown = abs($shownGst - $actualTax);
        $this->assertLessThanOrEqual(0.001, $deltaShown, sprintf(
            'combined gst line equals tax expected=%.2f actual=%.2f delta=%.2f url=%s',
            $actualTax, $shownGst, $deltaShown, $receiptUrl
        ));
    }
}
