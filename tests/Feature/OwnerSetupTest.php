<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\ManageUpi;
use App\Filament\Resources\Users\UserResource;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

// First-run setup: creating the owner from the command line, then what an owner manages.
class OwnerSetupTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_owner_uses_the_configured_password_and_does_not_print_it(): void
    {
        config(['app.owner_password' => 'from-the-environment']);

        $this->artisan('app:create-owner', ['email' => 'boss@example.test', '--name' => 'Boss', '--restaurant' => 'Test Diner'])
            ->doesntExpectOutputToContain('from-the-environment')
            ->assertSuccessful();

        $owner = User::where('email', 'boss@example.test')->firstOrFail();
        $this->assertSame('owner', $owner->role);
        $this->assertTrue(Hash::check('from-the-environment', $owner->password));
        $this->assertSame('Test Diner', Setting::current()->upi_name);
    }

    public function test_create_owner_generates_and_prints_a_password_when_none_is_configured(): void
    {
        $this->assertSame(0, Artisan::call('app:create-owner', ['email' => 'boss@example.test']));

        $this->assertSame(1, preg_match('/shown once\): (\S+)/', Artisan::output(), $m));
        $this->assertTrue(Hash::check($m[1], User::firstOrFail()->password));
    }

    public function test_create_owner_rejects_an_email_that_is_already_used(): void
    {
        User::factory()->create(['email' => 'boss@example.test']);

        $this->artisan('app:create-owner', ['email' => 'boss@example.test'])->assertFailed();
        $this->assertSame(1, User::count());
    }

    public function test_the_owner_can_change_the_upi_id(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'owner']));
        Setting::current()->update(['upi_id' => 'old@example']);

        Livewire::test(ManageUpi::class)->set('f.upi_id', 'new@example')->call('save');

        $this->assertSame('new@example', Setting::current()->upi_id);
    }

    public function test_the_owner_manages_staff(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs(User::factory()->create(['role' => 'owner']));

        $this->assertTrue(UserResource::canCreate());
        $this->assertTrue(UserResource::canEdit($cashier));
        $this->assertTrue(UserResource::canDelete($cashier));
    }

    public function test_the_setup_wizard_creates_a_working_staff_login(): void
    {
        $login = $this->actingAs(User::factory()->create(['role' => 'owner']))
            ->postJson('/welcome/staff', ['name' => 'New Cashier', 'role' => 'cashier'])
            ->assertOk()
            ->json();

        $this->post('/logout');
        $this->post('/login', ['login' => $login['username'], 'password' => $login['password']])->assertRedirect('/pos');
    }

    public function test_staff_cannot_open_the_panel_or_the_setup_wizard(): void
    {
        foreach (['cashier', 'kitchen', 'waiter'] as $role) {
            $user = User::factory()->create(['role' => $role]);

            $this->actingAs($user)->get('/admin')->assertForbidden();
            $this->actingAs($user)->get('/welcome')->assertRedirect($user->homeRoute());
        }
    }
}
