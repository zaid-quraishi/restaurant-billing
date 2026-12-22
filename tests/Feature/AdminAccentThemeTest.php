<?php

namespace Tests\Feature;

use App\Models\Setting;
use Filament\Support\Colors\Color;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// AdminPanelProvider overrides Filament's primary colour with the owner's accent when the page
// renders.
class AdminAccentThemeTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_login_page_uses_the_owners_accent_when_set(): void
    {
        Setting::current()->update(['upi_id' => 'na', 'upi_name' => 'Accented Diner', 'accent_color' => '#2563eb']);

        $expected500 = Color::hex('#2563eb')[500];

        $this->get('/admin/login')
            ->assertOk()
            ->assertSee("--primary-500:{$expected500}", false);
    }

    public function test_admin_login_page_keeps_the_default_saffron_when_no_accent_is_set(): void
    {
        Setting::current()->update(['upi_id' => 'na', 'upi_name' => 'Unbranded Diner']);

        $defaultPrimary500 = Color::hex('#ef6c1a')[500];

        $this->get('/admin/login')
            ->assertOk()
            ->assertSee("--primary-500:{$defaultPrimary500}", false);
    }

    public function test_admin_login_page_ignores_a_malformed_accent_value(): void
    {
        Setting::current()->update(['upi_id' => 'na', 'upi_name' => 'Bad Accent Diner', 'accent_color' => 'not-a-color']);

        $defaultPrimary500 = Color::hex('#ef6c1a')[500];

        $this->get('/admin/login')
            ->assertOk()
            ->assertSee("--primary-500:{$defaultPrimary500}", false);
    }
}
