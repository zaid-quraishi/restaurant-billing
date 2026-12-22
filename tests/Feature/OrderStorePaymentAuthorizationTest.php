<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

// Waiters may create orders but not settle or discount them, even by calling the API directly.
class OrderStorePaymentAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->create(['role' => $role]);
        $this->actingAs($user);

        return $user;
    }

    private function makeMenuItem(float $price = 100): MenuItem
    {
        $cat = Category::create(['name' => 'Mains', 'is_active' => true]);

        return MenuItem::create(['category_id' => $cat->id, 'name' => 'Item', 'price' => $price, 'gst_rate' => 5]);
    }

    public function test_waiter_cannot_settle_payment_on_order_create(): void
    {
        $this->actingAsRole('waiter');
        $item = $this->makeMenuItem();

        $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'takeaway',
            'payment_mode' => 'cash',
            'items' => [['menu_item_id' => $item->id, 'qty' => 1]],
        ])->assertStatus(403);
    }

    public function test_waiter_cannot_apply_a_discount_on_order_create(): void
    {
        $this->actingAsRole('waiter');
        $item = $this->makeMenuItem();

        $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'takeaway',
            'payment_mode' => null,
            'discount' => 100,
            'items' => [['menu_item_id' => $item->id, 'qty' => 1]],
        ])->assertStatus(403);
    }

    public function test_cashier_can_still_settle_payment_on_order_create(): void
    {
        $this->actingAsRole('cashier');
        $item = $this->makeMenuItem();

        $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'takeaway',
            'payment_mode' => 'cash',
            'items' => [['menu_item_id' => $item->id, 'qty' => 1]],
        ])->assertStatus(201)
            ->assertJsonPath('status', 'paid');
    }

    public function test_waiter_can_still_send_a_normal_open_order(): void
    {
        $this->actingAsRole('waiter');
        $item = $this->makeMenuItem();

        $this->postJson('/api/orders', [
            'uuid' => (string) Str::uuid(),
            'type' => 'takeaway',
            'payment_mode' => null,
            'items' => [['menu_item_id' => $item->id, 'qty' => 1]],
        ])->assertStatus(201)
            ->assertJsonPath('status', 'open');
    }
}
