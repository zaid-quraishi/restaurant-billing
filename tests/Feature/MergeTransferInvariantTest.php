<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\RestaurantTable;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

// Money and item counts are conserved when bills are merged, including the discounts of both
// bills, and a transfer changes nothing but the table.
class MergeTransferInvariantTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsOwner(): User
    {
        $user = User::factory()->create(['role' => 'owner']);
        $this->actingAs($user);

        return $user;
    }

    private function menuItem(string $name, float $price, float $gstRate = 5): MenuItem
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

    private function table(string $name): RestaurantTable
    {
        return RestaurantTable::create(['name' => $name, 'is_active' => true]);
    }

    private function openOrder(int $tableId, array $items): array
    {
        return $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'table_id' => $tableId,
            'payment_mode' => null,
            'items' => $items,
        ])->assertStatus(201)->json();
    }

    // Two bills without discounts: the target's total afterwards equals both totals before.
    public function test_merge_conserves_money_and_item_count_with_no_discount(): void
    {
        $dosa = $this->menuItem('Masala Dosa', 150);
        $naan = $this->menuItem('Butter Naan', 60);
        $tableA = $this->table('A1');
        $tableB = $this->table('B1');
        $this->actingAsOwner();

        $source = $this->openOrder($tableA->id, [
            ['menu_item_id' => $dosa->id, 'qty' => 2], // 300 + 15 GST
        ]);
        $target = $this->openOrder($tableB->id, [
            ['menu_item_id' => $naan->id, 'qty' => 3], // 180 + 9 GST
        ]);

        $sumBefore = round((float) $source['total'] + (float) $target['total'], 2);
        $itemCountBefore = count($source['items']) + count($target['items']);

        $mergeUrl = "/api/orders/{$source['id']}/merge";
        $merged = $this->postJson($mergeUrl, ['into' => $target['id']])->assertOk()->json();

        // Tolerance: 0.01 per merged line (per-line GST rounding headroom).
        $tolerance = 0.01 * $itemCountBefore;

        $totalAfter = (float) $merged['total'];
        $delta = abs($sumBefore - $totalAfter);
        $this->assertLessThanOrEqual($tolerance, $delta, sprintf(
            'merge conserves money expected=%.2f actual=%.2f delta=%.2f url=%s',
            $sumBefore, $totalAfter, $delta, $mergeUrl
        ));

        $itemCountAfter = count($merged['items']);
        $this->assertSame($itemCountBefore, $itemCountAfter, sprintf(
            'merge conserves item count expected=%d actual=%d delta=%d url=%s',
            $itemCountBefore, $itemCountAfter, abs($itemCountBefore - $itemCountAfter), $mergeUrl
        ));

        // The source bill must be voided, never left dangling as a second
        // live copy of money that now also lives on the target.
        $voided = Order::find($source['id']);
        $this->assertSame('void', $voided->status);
    }

    // Both bills carry a discount (50 and 20). Different amounts, so "sum both" and "keep the
    // target's" give different answers.
    public function test_merge_sums_discounts_from_both_source_and_target_orders(): void
    {
        $thali = $this->menuItem('Thali', 200);
        $lassi = $this->menuItem('Lassi', 80);
        $tableA = $this->table('A2');
        $tableB = $this->table('B2');
        $this->actingAsOwner();

        $source = $this->openOrder($tableA->id, [
            ['menu_item_id' => $lassi->id, 'qty' => 1], // 80 + 4 GST
        ]);
        $target = $this->openOrder($tableB->id, [
            ['menu_item_id' => $thali->id, 'qty' => 1], // 200 + 10 GST
        ]);

        // Legitimate Rs 20 discount on the source (well under its own
        // subtotal+tax of 84) and Rs 50 on the target (well under its own
        // 210) — both comfortably clear of recompute()'s display-layer cap,
        // so neither is cap-affected and the raw sum (70) is exactly what
        // should land on the merged order.
        $discountedSource = $this->postJson(
            "/api/orders/{$source['id']}/discount",
            ['discount' => 20]
        )->assertOk()->json();
        $discountedTarget = $this->postJson(
            "/api/orders/{$target['id']}/discount",
            ['discount' => 50]
        )->assertOk()->json();

        $sumBefore = round((float) $discountedSource['total'] + (float) $discountedTarget['total'], 2);
        $itemCountBefore = count($discountedSource['items']) + count($discountedTarget['items']);

        $mergeUrl = "/api/orders/{$source['id']}/merge";
        $merged = $this->postJson($mergeUrl, ['into' => $target['id']])->assertOk()->json();

        $tolerance = 0.01 * $itemCountBefore;
        $totalAfter = (float) $merged['total'];
        $delta = abs($sumBefore - $totalAfter);

        $this->assertLessThanOrEqual($tolerance, $delta, sprintf(
            'merge conserves money with both discounts expected=%.2f actual=%.2f delta=%.2f url=%s',
            $sumBefore, $totalAfter, $delta, $mergeUrl
        ));

        // The merged discount must be the SUM of both sides (20 + 50 = 70),
        // not just whichever of the two happened to already sit on the
        // surviving order.
        $this->assertEqualsWithDelta(70.0, (float) $merged['discount'], 0.01, sprintf(
            'merge sums both discount values expected=%.2f actual=%.2f delta=%.2f url=%s',
            70.0, (float) $merged['discount'], abs(70.0 - (float) $merged['discount']), $mergeUrl
        ));

        $itemCountAfter = count($merged['items']);
        $this->assertSame($itemCountBefore, $itemCountAfter, sprintf(
            'merge conserves item count with discount expected=%d actual=%d delta=%d url=%s',
            $itemCountBefore, $itemCountAfter, abs($itemCountBefore - $itemCountAfter), $mergeUrl
        ));
    }

    // Only the bill being merged away carries a discount: 54 + 210 = 264. The discount was
    // promised to the customer, so it follows the items.
    public function test_merge_conserves_money_and_discount_when_source_order_has_a_discount(): void
    {
        $paratha = $this->menuItem('Paratha', 80);
        $thali = $this->menuItem('Family Thali', 200);
        $tableA = $this->table('A3');
        $tableB = $this->table('B3');
        $this->actingAsOwner();

        $source = $this->openOrder($tableA->id, [
            ['menu_item_id' => $paratha->id, 'qty' => 1], // 80 + 4 GST
        ]);
        $target = $this->openOrder($tableB->id, [
            ['menu_item_id' => $thali->id, 'qty' => 1], // 200 + 10 GST
        ]);

        // Legitimate Rs 30 discount entered on the SOURCE bill — the one
        // about to be merged away — via the real discount route.
        $discountedSource = $this->postJson(
            "/api/orders/{$source['id']}/discount",
            ['discount' => 30]
        )->assertOk()->json();

        // Sanity: discount reduces the taxable base (Sec 15(3)(a)) — 80 − 30 = 50
        // taxable, GST 5% on 50 = 2.50, total 52.50.
        $this->assertEqualsWithDelta(52.5, (float) $discountedSource['total'], 0.01, 'sanity: source total after its own discount');

        $sumBefore = round((float) $discountedSource['total'] + (float) $target['total'], 2);
        $itemCountBefore = count($discountedSource['items']) + count($target['items']);

        $mergeUrl = "/api/orders/{$source['id']}/merge";
        $merged = $this->postJson($mergeUrl, ['into' => $target['id']])->assertOk()->json();

        $tolerance = 0.01 * $itemCountBefore;
        $totalAfter = (float) $merged['total'];
        $delta = abs($sumBefore - $totalAfter);

        $this->assertLessThanOrEqual($tolerance, $delta, sprintf(
            'merge conserves money with source discount expected=%.2f actual=%.2f delta=%.2f url=%s',
            $sumBefore, $totalAfter, $delta, $mergeUrl
        ));

        // The source's Rs 30 discount must survive the merge, carried onto
        // the surviving order — not silently dropped.
        $this->assertEqualsWithDelta(30.0, (float) $merged['discount'], 0.01, sprintf(
            'merge carries source discount expected=%.2f actual=%.2f delta=%.2f url=%s',
            30.0, (float) $merged['discount'], abs(30.0 - (float) $merged['discount']), $mergeUrl
        ));

        $itemCountAfter = count($merged['items']);
        $this->assertSame($itemCountBefore, $itemCountAfter, sprintf(
            'merge conserves item count with source discount expected=%d actual=%d delta=%d url=%s',
            $itemCountBefore, $itemCountAfter, abs($itemCountBefore - $itemCountAfter), $mergeUrl
        ));
    }

    // The moved bill keeps its money and lines, only its table changes, and an unrelated bill is
    // untouched.
    public function test_transfer_conserves_order_money_and_leaves_other_orders_untouched(): void
    {
        $biryani = $this->menuItem('Chicken Biryani', 320);
        $sourceTable = $this->table('C1');
        $destTable = $this->table('C2');
        $unrelatedTable = $this->table('C3');
        $this->actingAsOwner();

        $order = $this->openOrder($sourceTable->id, [
            ['menu_item_id' => $biryani->id, 'qty' => 1], // 320 + 16 GST
        ]);
        // A second, unrelated open bill that the transfer call must not touch.
        $bystander = $this->openOrder($unrelatedTable->id, [
            ['menu_item_id' => $biryani->id, 'qty' => 2],
        ]);

        $transferUrl = "/api/orders/{$order['id']}/transfer";
        $transferred = $this->postJson($transferUrl, ['table_id' => $destTable->id])->assertOk()->json();

        $this->assertSame($destTable->id, $transferred['table_id']);
        $this->assertSame('open', $transferred['status']);

        foreach (['subtotal', 'tax', 'discount', 'total'] as $field) {
            $before = (float) $order[$field];
            $after = (float) $transferred[$field];
            $delta = abs($before - $after);

            $this->assertLessThanOrEqual(0.01, $delta, sprintf(
                'transfer conserves order money field=%s expected=%.2f actual=%.2f delta=%.2f url=%s',
                $field, $before, $after, $delta, $transferUrl
            ));
        }

        $this->assertSame(count($order['items']), count($transferred['items']), sprintf(
            'transfer conserves item count expected=%d actual=%d delta=%d url=%s',
            count($order['items']), count($transferred['items']),
            abs(count($order['items']) - count($transferred['items'])), $transferUrl
        ));

        // The bystander order must be byte-identical on money after a
        // transfer that has nothing to do with it.
        $bystanderAfter = Order::find($bystander['id']);
        $bystanderDelta = abs((float) $bystander['total'] - (float) $bystanderAfter->total);

        $this->assertLessThanOrEqual(0.01, $bystanderDelta, sprintf(
            'transfer does not affect unrelated orders expected=%.2f actual=%.2f delta=%.2f url=%s',
            (float) $bystander['total'], (float) $bystanderAfter->total, $bystanderDelta, $transferUrl
        ));
    }
}
