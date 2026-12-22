<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Ingredient;
use App\Models\Kot;
use App\Models\MenuItem;
use App\Models\NotificationPreference;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\RestaurantTable;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class BillRulesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private MenuItem $dish;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['role' => 'owner']);
        $category = Category::create(['name' => 'Mains', 'station' => 'Kitchen']);
        $this->dish = MenuItem::create(['category_id' => $category->id, 'name' => 'Thali', 'price' => 100, 'gst_rate' => 5]);
        $this->actingAsRole('cashier');
    }

    // ---- nothing leaves a bill without the owner hearing of it

    public function test_no_charge_combined_with_a_discount_still_alerts_with_the_full_value(): void
    {
        $this->newBill(10, ['payment_mode' => 'nc', 'discount' => 99999])->assertCreated();

        $this->assertStringContainsString('₹1,050.00 waived', $this->alerts()->sole()['title']);
    }

    public function test_no_charge_on_an_already_discounted_bill_alerts_with_the_full_value(): void
    {
        $id = $this->newBill(10)->json('id');
        $this->postJson("/api/orders/{$id}/discount", ['discount' => 1000])->assertOk();
        $this->postJson("/api/orders/{$id}/settle", ['payment_mode' => 'nc'])->assertOk();

        $this->assertTrue($this->alerts()->contains(fn (array $a) => str_contains($a['title'], '₹1,050.00 waived')));
    }

    public function test_the_threshold_silences_mail_but_never_the_record(): void
    {
        config(['queue.default' => 'database']);
        Setting::current()->update(['discount_alert_threshold' => 999999]);
        $this->owner->notifications()->delete();
        NotificationPreference::create([
            'user_id' => $this->owner->id, 'category' => 'large_discount', 'channel' => 'mail', 'enabled' => true,
        ]);

        $id = $this->newBill(1)->json('id');
        $this->postJson("/api/orders/{$id}/discount", ['discount' => 50])->assertOk();

        $this->assertCount(1, $this->alerts());
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_removed_units_stay_on_record_and_alert_the_owner(): void
    {
        $bill = $this->newBill(10)->json();
        $this->postJson("/api/orders/{$bill['id']}/items/{$bill['items'][0]['id']}/reduce", ['qty' => 9])
            ->assertOk()->assertJsonPath('total', '105.00');

        $removed = Order::find($bill['id'])->removedItems()->sole();
        $this->assertSame([9, '900.00', auth()->id()], [$removed->qty, $removed->line_total, $removed->cancelled_by]);
        $this->assertStringContainsString('₹900.00 removed from bill', $this->alerts()->sole()['title']);

        $this->actingAs($this->owner)->get("/admin/orders/{$bill['id']}")->assertOk()->assertSee('9 × Thali')->assertSee('Removed items');
    }

    public function test_cancelling_a_kitchen_ticket_alerts_the_owner_but_an_owner_does_not_alert_himself(): void
    {
        $this->newBill(3);
        $this->postJson('/api/kots/'.Kot::sole()->id.'/cancel')->assertOk();
        $this->assertStringContainsString('₹300.00 removed', $this->alerts()->sole()['title']);

        $this->actingAs($this->owner);
        $bill = $this->newBill(1)->json();
        $this->deleteJson("/api/orders/{$bill['id']}/items/{$bill['items'][0]['id']}")->assertOk();
        $this->assertCount(1, $this->alerts());
    }

    // ---- the kitchen screen

    public function test_ready_does_not_cover_a_round_the_cook_has_not_seen(): void
    {
        $id = $this->newBill(1)->json('id');
        $seen = Kot::pluck('id');
        $this->postJson("/api/orders/{$id}/items", ['items' => [['menu_item_id' => $this->dish->id, 'qty' => 1]]])->assertOk();

        $this->actingAsRole('kitchen');
        $this->postJson("/api/orders/{$id}/ready", ['station' => 'Kitchen', 'kot_ids' => $seen])->assertStatus(409);
        $this->getJson('/api/kds')->assertJsonCount(1)->assertJsonCount(2, '0.items');

        $this->postJson("/api/orders/{$id}/ready", ['station' => 'Kitchen', 'kot_ids' => Kot::pluck('id')])->assertOk();
        $this->getJson('/api/kds')->assertJsonCount(0);
    }

    public function test_a_bill_paid_up_front_reaches_the_kitchen_until_it_is_ready(): void
    {
        $id = $this->newBill(1, ['payment_mode' => 'cash'])->assertJsonPath('status', 'paid')->json('id');

        $this->actingAsRole('kitchen');
        $this->getJson('/api/kds')->assertJsonCount(1)->assertJsonPath('0.id', $id);
        $this->postJson("/api/orders/{$id}/ready", ['kot_ids' => Kot::pluck('id')])->assertOk();
        $this->getJson('/api/kds')->assertJsonCount(0);
        $this->assertSame('paid', Order::find($id)->status);
    }

    // ---- replays

    public function test_a_round_replayed_after_the_bill_was_settled_opens_no_second_bill(): void
    {
        $table = RestaurantTable::create(['name' => 'T1']);
        $first = $this->newBill(1, ['table_id' => $table->id, 'type' => 'dine_in'])->json('id');
        $round = ['uuid' => (string) Str::uuid(), 'type' => 'dine_in', 'table_id' => $table->id, 'items' => [['menu_item_id' => $this->dish->id, 'qty' => 1]]];
        $this->postJson('/api/orders', $round)->assertOk();
        $this->postJson("/api/orders/{$first}/settle", ['payment_mode' => 'cash'])->assertOk();

        $this->postJson('/api/orders', $round)->assertOk()->assertJsonPath('id', $first);
        $this->assertSame([1, 2], [Order::count(), OrderItem::count()]);
    }

    // ---- splitting

    public function test_splitting_a_bill_does_not_change_what_the_guest_pays(): void
    {
        $dear = MenuItem::create(['category_id' => $this->dish->category_id, 'name' => 'Feast', 'price' => 900, 'gst_rate' => 5]);
        $bill = $this->newBill(1, ['items' => [['menu_item_id' => $this->dish->id, 'qty' => 1], ['menu_item_id' => $dear->id, 'qty' => 1]]])->json();
        $this->postJson("/api/orders/{$bill['id']}/discount", ['discount' => 300])->assertOk()->assertJsonPath('total', '735.00');

        $halves = $this->postJson("/api/orders/{$bill['id']}/split", ['item_ids' => [$bill['items'][1]['id']]])->assertOk()->json();

        $this->assertSame(['73.50', '661.50'], [$halves['source']['total'], $halves['split']['total']]);
        $this->assertSame(['30.00', '270.00'], [$halves['source']['discount'], $halves['split']['discount']]);
    }

    // ---- who sees what

    public function test_a_waiter_sees_open_table_bills_without_the_guests_details(): void
    {
        $body = ['type' => 'dine_in', 'customer' => ['name' => 'Asha', 'phone' => '9000000001']];
        $open = $this->newBill(1, $body)->assertJsonPath('customer.name', 'Asha')->json('id');
        $paid = $this->newBill(1, [...$body, 'payment_mode' => 'cash'])->json('id');
        $online = $this->newBill(1)->json('id');
        Order::whereKey($online)->update(['channel' => 'online', 'address' => '1 Example Street']);

        $this->actingAsRole('waiter');
        $this->getJson("/api/orders/{$open}")->assertOk()->assertJsonMissingPath('customer')->assertJsonMissingPath('customer_id');
        $this->getJson("/api/orders/{$paid}")->assertNotFound();
        $this->getJson("/api/orders/{$online}")->assertNotFound();
    }

    // ---- stock and loyalty

    public function test_a_void_gives_back_what_was_taken_even_if_the_recipe_changed(): void
    {
        $rice = Ingredient::create(['name' => 'Rice', 'unit' => 'g', 'stock' => 100]);
        $recipe = $this->dish->recipeItems()->create(['ingredient_id' => $rice->id, 'qty' => 2]);
        $id = $this->newBill(10)->json('id');
        $this->assertSame('80.000', $rice->fresh()->stock);

        $recipe->update(['qty' => 6]);
        $this->postJson("/api/orders/{$id}/void")->assertOk();

        $this->assertSame('100.000', $rice->fresh()->stock);
    }

    public function test_online_orders_alert_on_low_stock_and_earn_loyalty_when_marked_paid(): void
    {
        Setting::current()->update(['online_ordering' => true]);
        $rice = Ingredient::create(['name' => 'Rice', 'unit' => 'g', 'stock' => 10, 'low_stock_threshold' => 5]);
        $this->dish->recipeItems()->create(['ingredient_id' => $rice->id, 'qty' => 3]);

        $this->orderOnline(2)->assertCreated();
        $this->assertStringContainsString('Rice is low', $this->alerts()->sole()['title']);

        $this->actingAs($this->owner);
        Livewire::test(ListOrders::class)->callTableAction('markPaid', Order::sole());
        $this->assertSame(['paid', 2], [Order::sole()->status, Customer::sole()->loyalty_points]);
    }

    public function test_a_dish_in_a_hidden_category_cannot_be_ordered_online(): void
    {
        Setting::current()->update(['online_ordering' => true]);
        $this->dish->category->update(['is_active' => false]);

        $this->orderOnline(1)->assertStatus(422);
        $this->assertSame(0, Order::count());
    }

    // ---- input that does not fit

    public function test_an_absurd_discount_is_a_validation_error_and_a_bad_id_in_the_url_is_a_404(): void
    {
        $id = $this->newBill(1)->json('id');
        $this->postJson("/api/orders/{$id}/discount", ['discount' => 1e12])->assertStatus(422)->assertJsonValidationErrors('discount');

        $this->actingAs($this->owner)->get('/admin/orders/abc')->assertNotFound();
    }

    // ---- helpers

    private function newBill(int $qty, array $extra = [])
    {
        return $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(), 'type' => 'takeaway',
            'items' => [['menu_item_id' => $this->dish->id, 'qty' => $qty]],
            ...$extra,
        ]);
    }

    private function orderOnline(int $qty)
    {
        return $this->postJson('/shop/api/orders', [
            'uuid' => (string) Str::uuid(),
            'items' => [['menu_item_id' => $this->dish->id, 'qty' => $qty]],
            'customer' => ['name' => 'Asha', 'phone' => '9000000001'],
            'service' => 'pickup', 'payment' => 'cod',
        ]);
    }

    private function alerts()
    {
        return $this->owner->notifications()->get()->pluck('data');
    }

    private function actingAsRole(string $role): void
    {
        $this->actingAs(User::factory()->create(['role' => $role]));
    }
}
