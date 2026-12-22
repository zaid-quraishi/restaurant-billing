<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Widgets\GettingStartedWidget;
use App\Models\Setting;
use App\Models\User;
use App\Services\OnboardingState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

// The /welcome wizard endpoints and the dashboard checklist.
class OnboardingTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsOwner(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'owner']));
    }

    /**
     * A small multi-hue PNG built with real GD (three saturated, equal-sized
     * colour blocks) so ColorExtractor::palette() has real distinct hue
     * buckets to rank — a plain UploadedFile::fake()->image() is a solid
     * black square and would yield zero candidates.
     */
    private function multiHueLogo(): UploadedFile
    {
        $img = imagecreatetruecolor(30, 30);
        imagefilledrectangle($img, 0, 0, 9, 29, imagecolorallocate($img, 220, 20, 20));    // red
        imagefilledrectangle($img, 10, 0, 19, 29, imagecolorallocate($img, 20, 130, 220)); // blue
        imagefilledrectangle($img, 20, 0, 29, 29, imagecolorallocate($img, 20, 200, 60));  // green

        ob_start();
        imagepng($img);
        $bytes = ob_get_clean();
        imagedestroy($img);

        $path = tempnam(sys_get_temp_dir(), 'onb_logo_').'.png';
        file_put_contents($path, $bytes);

        return new UploadedFile($path, 'logo.png', 'image/png', null, true);
    }

    // Uploading a logo returns ranked accent candidates and stores only the logo.
    public function test_logo_upload_returns_ranked_candidates_and_never_writes_accent_color(): void
    {
        $this->actingAsOwner();

        $response = $this->post('/welcome/logo', [
            'logo' => $this->multiHueLogo(),
        ]);

        $response->assertOk()->assertJsonStructure(['logo_url', 'accent', 'candidates']);

        $candidates = $response->json('candidates');
        $this->assertIsArray($candidates);
        $this->assertNotEmpty($candidates, 'a multi-hue logo must yield at least one ranked accent candidate');
        $this->assertSame($candidates[0], $response->json('accent'), 'accent must be candidates[0]');

        $this->assertNull(Setting::current()->accent_color, '/welcome/logo must persist logo_path only, never accent_color');
    }

    // Only the theme endpoint writes the accent colour.
    public function test_theme_endpoint_persists_accent_color(): void
    {
        $this->actingAsOwner();

        $this->post('/welcome/theme', ['accent' => '#3355ff'])->assertOk();

        $this->assertSame('#3355ff', Setting::current()->accent_color);
    }

    // The checklist stays while steps are still missing, even after "Done".
    public function test_getting_started_widget_stays_visible_with_partial_progress_after_finish(): void
    {
        User::factory()->create(['role' => 'owner']);

        $onboarding = app(OnboardingState::class);
        $onboarding->start();
        $onboarding->complete(); // owner hit "Done" despite skipping every step

        $this->assertFalse($onboarding->isComplete(), 'sanity: no menu/logo/business/staff was actually set up');
        $this->assertTrue(GettingStartedWidget::canView(), 'a completed-but-incomplete setup must keep seeing the checklist');
    }

    // The checklist always links back into the wizard.
    public function test_getting_started_widget_shows_a_resume_link_to_welcome_while_incomplete(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'owner']));

        Livewire::test(GettingStartedWidget::class)
            ->assertSee('Continue setup')
            ->assertSee('/welcome', false);
    }

    // UPI fields count as business details.
    public function test_progress_business_is_true_when_only_upi_id_is_set(): void
    {
        Setting::current()->update(['upi_id' => 'restaurant@okhdfcbank']);

        $this->assertTrue(app(OnboardingState::class)->progress()['business']);
    }

    // A validation failure must be a 422 JSON response, not a redirect the wizard would read as
    // success.
    public function test_welcome_validation_failure_returns_422_json_when_client_expects_json(): void
    {
        $this->actingAsOwner();

        $response = $this->postJson('/welcome/theme', ['accent' => 'not-a-hex-colour']);

        $response->assertStatus(422)->assertJsonStructure(['message', 'errors' => ['accent']]);
    }
}
