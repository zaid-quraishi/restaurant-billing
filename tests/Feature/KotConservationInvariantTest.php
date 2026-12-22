<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Kot;
use App\Models\MenuItem;
use App\Models\RestaurantTable;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

// merge() must move the source bill's kitchen tickets along with its lines. A ticket left on
// the voided source could never be cancelled or reprinted, and nothing in the response would
// show it.
class KotConservationInvariantTest extends TestCase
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

    private function kotIdsFor(int $orderId): array
    {
        return Kot::where('order_id', $orderId)->pluck('id')->sort()->values()->all();
    }

    public function test_merge_repoints_every_kot_from_source_onto_target(): void
    {
        $dosa = $this->menuItem('Masala Dosa', 150);
        $naan = $this->menuItem('Butter Naan', 60);
        $tableA = $this->table('K1');
        $tableB = $this->table('K2');
        $this->actingAsOwner();

        // Source bill: TWO rounds -> two KOTs. First round fires on create,
        // second round fires via the real addItems route (a captain sending an
        // extra round to a table that's already got a running bill).
        $source = $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'table_id' => $tableA->id,
            'payment_mode' => null,
            'items' => [['menu_item_id' => $dosa->id, 'qty' => 1]],
        ])->assertStatus(201)->json();

        $this->postJson("/api/orders/{$source['id']}/items", [
            'items' => [['menu_item_id' => $dosa->id, 'qty' => 1]],
        ])->assertOk();

        // Target bill: one round -> one KOT.
        $target = $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'table_id' => $tableB->id,
            'payment_mode' => null,
            'items' => [['menu_item_id' => $naan->id, 'qty' => 2]],
        ])->assertStatus(201)->json();

        $sourceKotIdsBefore = $this->kotIdsFor($source['id']);
        $targetKotIdsBefore = $this->kotIdsFor($target['id']);

        $this->assertCount(2, $sourceKotIdsBefore, sprintf(
            'source bill has two fired kots before merge expected=%d actual=%d ids=%s',
            2, count($sourceKotIdsBefore), json_encode($sourceKotIdsBefore)
        ));
        $this->assertCount(1, $targetKotIdsBefore, sprintf(
            'target bill has one fired kot before merge expected=%d actual=%d ids=%s',
            1, count($targetKotIdsBefore), json_encode($targetKotIdsBefore)
        ));

        $expectedTargetKotIdsAfter = collect($sourceKotIdsBefore)
            ->merge($targetKotIdsBefore)
            ->sort()->values()->all();
        $totalKotsBefore = count($sourceKotIdsBefore) + count($targetKotIdsBefore); // 3

        $mergeUrl = "/api/orders/{$source['id']}/merge";
        $this->postJson($mergeUrl, ['into' => $target['id']])->assertOk();

        $sourceKotIdsAfter = $this->kotIdsFor($source['id']);
        $targetKotIdsAfter = $this->kotIdsFor($target['id']);

        // (a) No ticket still points at the voided source.
        $this->assertCount(0, $sourceKotIdsAfter, sprintf(
            'merge leaves no kot pointing at voided source expected=%d actual=%d ids=%s url=%s',
            0, count($sourceKotIdsAfter), json_encode($sourceKotIdsAfter), $mergeUrl
        ));

        // (b) Every ticket from both bills is on the target: the exact set of ids, not just a
        // count.
        $this->assertSame($expectedTargetKotIdsAfter, $targetKotIdsAfter, sprintf(
            'merge repoints every source kot onto target expected_ids=%s actual_ids=%s expected_count=%d actual_count=%d url=%s',
            json_encode($expectedTargetKotIdsAfter), json_encode($targetKotIdsAfter),
            count($expectedTargetKotIdsAfter), count($targetKotIdsAfter), $mergeUrl
        ));

        // (c) Conservation: merge re-points KOTs, it never creates or destroys
        // any — total count across the two orders is unchanged (3 before, 3
        // after).
        $totalKotsAfter = count($sourceKotIdsAfter) + count($targetKotIdsAfter);
        $this->assertSame($totalKotsBefore, $totalKotsAfter, sprintf(
            'merge conserves total kot count expected=%d actual=%d delta=%d url=%s',
            $totalKotsBefore, $totalKotsAfter, abs($totalKotsBefore - $totalKotsAfter), $mergeUrl
        ));
        $this->assertSame(3, $totalKotsAfter);
    }
}
