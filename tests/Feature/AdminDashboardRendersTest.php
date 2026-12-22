<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// Builds the whole admin dashboard (navigation and widgets) end to end.
class AdminDashboardRendersTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_dashboard_renders(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner);

        $this->withoutExceptionHandling()
            ->get('/admin')
            ->assertSuccessful();
    }

    public function test_the_menu_list_shows_prices_in_rupees(): void
    {
        $category = Category::create(['name' => 'Mains']);
        MenuItem::create(['category_id' => $category->id, 'name' => 'Dal', 'price' => 240, 'gst_rate' => 5]);

        $this->actingAs(User::factory()->create(['role' => 'owner']))
            ->get('/admin/menu-items')
            ->assertSuccessful()
            ->assertSee('₹240.00');
    }

    // The notification bell queries data->>'format', which Postgres rejects on a text column. This
    // runs the same shape of query against the real engine.
    public function test_notifications_data_is_queryable_as_json(): void
    {
        $count = DB::table('notifications')
            ->whereNotNull('notifiable_id')
            ->whereRaw("data->>'format' is null or data->>'format' = ?", ['filament'])
            ->count();

        $this->assertIsInt($count, 'notifications data supports json operators');
    }
}
