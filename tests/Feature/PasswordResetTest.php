<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// The password-reset flow is Filament's own; these only check that it is switched on and
// reachable.
class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_password_reset_request_page_renders(): void
    {
        Setting::current()->update(['upi_id' => 'na', 'upi_name' => 'Resettable Diner']);

        $this->get('/admin/password-reset/request')
            ->assertOk()
            ->assertSee('email');
    }

    public function test_the_pos_login_page_links_to_the_password_reset_flow(): void
    {
        Setting::current()->update(['upi_id' => 'na', 'upi_name' => 'Forgetful Diner']);

        $this->get('/login')
            ->assertOk()
            ->assertSee('Forgot password?')
            ->assertSee('/admin/password-reset/request');
    }
}
