<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\NotificationPreference;
use App\Models\Order;
use App\Models\RecipeItem;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\NotificationCategory;
use App\Notifications\NotificationPolicy;
use App\Services\OrderVoidService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

// Which events reach the owners, and what an owner can and cannot switch off.
class OwnerNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function seedMenuItem(float $stock = 100, float $threshold = 0): MenuItem
    {
        $ingredient = Ingredient::create([
            'name' => 'Cheese', 'unit' => 'g', 'stock' => $stock,
            'low_stock_threshold' => $threshold, 'is_active' => true,
        ]);
        $cat = Category::create(['name' => 'Mains', 'is_active' => true]);
        $item = MenuItem::create(['category_id' => $cat->id, 'name' => 'Pizza', 'price' => 250, 'gst_rate' => 5, 'is_active' => true]);
        RecipeItem::create(['menu_item_id' => $item->id, 'ingredient_id' => $ingredient->id, 'qty' => 2]);

        return $item;
    }

    private function notificationsFor(User $user): Collection
    {
        return $user->notifications()->get();
    }

    // --- critical: settled bill voided -------------------------------------

    public function test_voiding_a_settled_bill_notifies_every_owner(): void
    {
        $a = User::factory()->create(['role' => 'owner', 'name' => 'Owner A']);
        $b = User::factory()->create(['role' => 'owner', 'name' => 'Owner B']);
        User::factory()->create(['role' => 'cashier', 'name' => 'Cashier C']);

        $order = Order::create([
            'uuid' => (string) Str::uuid(), 'type' => 'dine_in', 'channel' => 'store',
            'status' => 'paid', 'payment_mode' => 'cash', 'paid_at' => now(),
            'subtotal' => 750, 'tax' => 37.50, 'total' => 787.50,
        ]);

        [$ownerA, $ownerB, $order] = [$a, $b, $order];

        app(OrderVoidService::class)->void($order, 'wrong bill', $ownerA->id, true);

        foreach ([$ownerA, $ownerB] as $owner) {
            $notes = $this->notificationsFor($owner);
            $this->assertCount(1, $notes, 'each owner gets their own record');
            $this->assertSame(NotificationCategory::SettledBillVoided->value, $notes->first()->data['category']);
            $this->assertTrue($notes->first()->data['critical']);
            $this->assertStringContainsString('787.50', $notes->first()->data['body']);
        }
    }

    public function test_staff_do_not_receive_owner_notifications(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cashier = User::factory()->create(['role' => 'cashier']);
        $order = Order::create([
            'uuid' => (string) Str::uuid(), 'type' => 'dine_in', 'channel' => 'store',
            'status' => 'paid', 'payment_mode' => 'cash', 'paid_at' => now(),
            'subtotal' => 100, 'tax' => 5, 'total' => 105,
        ]);

        app(OrderVoidService::class)->void($order, null, $owner->id, true);

        $this->assertCount(0, $this->notificationsFor($cashier));
    }

    // The rule the whole severity split exists for.
    public function test_owner_cannot_mute_a_critical_in_app_alert(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);

        NotificationPreference::create([
            'user_id' => $owner->id,
            'category' => NotificationCategory::SettledBillVoided->value,
            'channel' => 'database',
            'enabled' => false,
        ]);

        $order = Order::create([
            'uuid' => (string) Str::uuid(), 'type' => 'dine_in', 'channel' => 'store',
            'status' => 'paid', 'payment_mode' => 'cash', 'paid_at' => now(),
            'subtotal' => 100, 'tax' => 5, 'total' => 105,
        ]);

        app(OrderVoidService::class)->void($order, null, $owner->id, true);

        $this->assertCount(1, $this->notificationsFor($owner), 'critical in app not mutable');
    }

    // --- critical: large discount ------------------------------------------

    public function test_every_discount_is_recorded_below_and_above_the_threshold(): void
    {
        $item = $this->seedMenuItem();
        Setting::current()->update(['discount_alert_threshold' => 200]);

        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs(User::factory()->create(['role' => 'cashier', 'name' => 'Cash C']));

        $order = $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(), 'type' => 'dine_in', 'payment_mode' => null,
            'items' => [['menu_item_id' => $item->id, 'qty' => 4]],
        ])->assertStatus(201)->json();

        // Below the ₹200 threshold: recorded in the bell, not mailed or pushed.
        $this->postJson("/api/orders/{$order['id']}/discount", ['discount' => 150])->assertOk();
        $this->assertCount(1, $this->notificationsFor($owner));

        // Above it.
        $this->postJson("/api/orders/{$order['id']}/discount", ['discount' => 500])->assertOk();
        $notes = $this->notificationsFor($owner);
        $this->assertCount(2, $notes);
        $this->assertSame(NotificationCategory::LargeDiscount->value, $notes->first()->data['category']);
        $this->assertStringContainsString('Cash C', $notes->first()->data['body']);
    }

    // --- every discount path, including "no charge", reaches the owner

    public function test_discount_sent_with_a_paid_create_alerts_and_records_who(): void
    {
        $item = $this->seedMenuItem();
        $owner = User::factory()->create(['role' => 'owner']);
        $cashier = User::factory()->create(['role' => 'cashier', 'name' => 'Cash C']);
        $this->actingAs($cashier);

        $order = $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(), 'type' => 'takeaway', 'payment_mode' => 'cash', 'discount' => 99999,
            'items' => [['menu_item_id' => $item->id, 'qty' => 1]],
        ])->assertStatus(201)->json();

        $notes = $this->notificationsFor($owner);
        $this->assertCount(1, $notes, 'paid create discount alerts');
        $this->assertSame(NotificationCategory::LargeDiscount->value, $notes->first()->data['category']);
        $this->assertStringContainsString('Cash C', $notes->first()->data['body']);
        // Alert shows what was actually knocked off (clamped to the goods value), not the raw input.
        $this->assertStringContainsString('250.00', $notes->first()->data['title']);
        $this->assertSame($cashier->id, Order::find($order['id'])->discount_by);
    }

    public function test_no_charge_settle_alerts_as_a_full_discount(): void
    {
        $item = $this->seedMenuItem();
        Setting::current()->update(['discount_alert_threshold' => 100]);

        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs(User::factory()->create(['role' => 'cashier', 'name' => 'Cash C']));

        $order = $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(), 'type' => 'dine_in', 'payment_mode' => null,
            'items' => [['menu_item_id' => $item->id, 'qty' => 2]],
        ])->assertStatus(201)->json();

        $this->postJson("/api/orders/{$order['id']}/settle", ['payment_mode' => 'nc'])->assertOk();

        $notes = $this->notificationsFor($owner);
        $this->assertCount(1, $notes, 'nc settle alerts');
        $this->assertSame(NotificationCategory::LargeDiscount->value, $notes->first()->data['category']);
        $this->assertStringContainsString('525.00', $notes->first()->data['title']);
        $this->assertStringContainsString('Cash C', $notes->first()->data['body']);
    }

    public function test_no_charge_paid_create_alerts(): void
    {
        $item = $this->seedMenuItem();
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs(User::factory()->create(['role' => 'cashier']));

        $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(), 'type' => 'takeaway', 'payment_mode' => 'nc',
            'items' => [['menu_item_id' => $item->id, 'qty' => 1]],
        ])->assertStatus(201);

        $this->assertCount(1, $this->notificationsFor($owner), 'nc create alerts');
    }

    // --- normal: low stock crossing ----------------------------------------

    public function test_low_stock_fires_on_the_crossing_and_not_again_below_it(): void
    {
        // Each round is qty 3 x recipe qty 2 = 6 units. Threshold 95 sits between
        // 100 and 94, so the first round crosses it; the second (94 -> 88) is
        // already below and must stay silent.
        $item = $this->seedMenuItem(stock: 100, threshold: 95);
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs(User::factory()->create(['role' => 'cashier']));

        $first = $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(), 'type' => 'dine_in', 'payment_mode' => null,
            'items' => [['menu_item_id' => $item->id, 'qty' => 3]],
        ])->assertStatus(201)->json();

        $notes = $this->notificationsFor($owner);
        $this->assertCount(1, $notes, 'crossing the threshold alerts once');
        $this->assertSame(NotificationCategory::LowStock->value, $notes->first()->data['category']);

        // A second round takes it further below — already alerted, stay quiet.
        $this->postJson("/api/orders/{$first['id']}/items", [
            'items' => [['menu_item_id' => $item->id, 'qty' => 3]],
        ])->assertOk();

        $this->assertCount(1, $this->notificationsFor($owner), 'low stock alerts once per crossing');
    }

    // --- normal: UPI reported ----------------------------------------------

    public function test_upi_report_notifies_once_on_the_transition(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);

        $uuid = (string) Str::uuid();
        Order::create([
            'uuid' => $uuid, 'type' => 'takeaway', 'channel' => 'online',
            'status' => 'open', 'payment_mode' => 'upi',
            'subtotal' => 400, 'tax' => 20, 'total' => 420,
        ]);

        $this->postJson("/shop/api/orders/{$uuid}/report-paid")->assertOk();
        $this->assertCount(1, $this->notificationsFor($owner));

        // The storefront polls this endpoint — a repeat must not re-alert.
        $this->postJson("/shop/api/orders/{$uuid}/report-paid")->assertOk();
        $this->assertCount(1, $this->notificationsFor($owner), 'upi report alerts once');
    }

    // --- policy: quiet hours ------------------------------------------------

    public function test_quiet_hours_suppress_outbound_for_normal_but_never_for_critical(): void
    {
        Setting::current()->update(['quiet_hours_start' => '23:00', 'quiet_hours_end' => '07:00']);

        $owner = User::factory()->create(['role' => 'owner']);

        // 02:00 IST — inside a window that spans midnight.
        $night = Carbon::parse('2026-08-17 02:00:00', 'Asia/Kolkata');
        $this->assertTrue(NotificationPolicy::inQuietHours($night), 'window spanning midnight covers 02:00');

        // 23:30 is also inside; 12:00 is not.
        $this->assertTrue(NotificationPolicy::inQuietHours(Carbon::parse('2026-08-17 23:30:00', 'Asia/Kolkata')));
        $this->assertFalse(NotificationPolicy::inQuietHours(Carbon::parse('2026-08-17 12:00:00', 'Asia/Kolkata')));

        // In-app is passive, so it is never muted by quiet hours — otherwise an
        // overnight event would disappear entirely rather than wait.
        $normal = NotificationPolicy::channelsFor($owner, NotificationCategory::LowStock, [], $night);
        $this->assertContains('database', $normal);

        $critical = NotificationPolicy::channelsFor($owner, NotificationCategory::SettledBillVoided, [], $night);
        $this->assertContains('database', $critical, 'quiet hours never mute critical');
    }

    public function test_no_quiet_window_configured_is_never_quiet(): void
    {
        Setting::current()->update(['quiet_hours_start' => null, 'quiet_hours_end' => null]);
        $this->assertFalse(NotificationPolicy::inQuietHours(Carbon::parse('2026-08-17 03:00:00', 'Asia/Kolkata')));
    }

    // --- resilience ---------------------------------------------------------

    // A notification is advisory; the void it describes has already committed and
    // restored stock. A failure here must never undo that.
    public function test_a_failing_notification_does_not_break_the_void(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $order = Order::create([
            'uuid' => (string) Str::uuid(), 'type' => 'dine_in', 'channel' => 'store',
            'status' => 'paid', 'payment_mode' => 'cash', 'paid_at' => now(),
            'subtotal' => 100, 'tax' => 5, 'total' => 105,
        ]);

        // Force the notification path to blow up mid-send.
        Notification::shouldReceive('send')
            ->andThrow(new \RuntimeException('channel exploded'));

        app(OrderVoidService::class)->void($order, 'still works', $owner->id, true);

        $this->assertSame('void', Order::find($order->id)->status, 'notification failure never rolls back');
    }
}
