<?php

namespace Tests\Feature;

use App\Filament\Resources\Categories\Pages\CreateCategory;
use App\Filament\Resources\RestaurantTables\Pages\CreateRestaurantTable;
use App\Filament\Widgets\TodayStats;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class AdminReportingTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeOrder(Carbon $paidAt): Order
    {
        return Order::create([
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'channel' => 'store',
            'status' => 'paid',
            'paid_at' => $paidAt,
            'subtotal' => 100, 'tax' => 5, 'total' => 105,
        ]);
    }

    // "Today" is the shop's IST calendar day. A bill paid 15 minutes into the new day counts; one
    // from 23:45 the day before does not.
    public function test_today_stats_counts_early_ist_morning_sale_as_today(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-11 00:15:00', 'Asia/Kolkata'));

        $this->makeOrder(now()); // 00:15 IST today
        $this->makeOrder(now()->subMinutes(30)); // 23:45 IST yesterday

        $stats = (new \ReflectionMethod(TodayStats::class, 'getStats'))->invoke(new TodayStats);

        $this->assertSame(1, $stats[0]->getValue());
    }

    // A category created in the panel must be visible on the storefront by default.
    public function test_creating_a_category_persists_is_active_true(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'owner']));

        Livewire::test(CreateCategory::class)
            ->fillForm(['name' => 'Starters'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('categories', ['name' => 'Starters', 'is_active' => true]);
    }

    // The same default for tables: a new table shows on the floor.
    public function test_creating_a_restaurant_table_persists_is_active_true(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'owner']));

        Livewire::test(CreateRestaurantTable::class)
            ->fillForm(['name' => 'T1'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('restaurant_tables', ['name' => 'T1', 'is_active' => true]);
    }
}
