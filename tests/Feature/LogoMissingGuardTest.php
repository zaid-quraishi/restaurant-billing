<?php

namespace Tests\Feature;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// A logo_path whose file is gone must never reach a client as a URL that 404s.
class LogoMissingGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_shop_content_falls_back_to_null_logo_when_the_file_is_missing(): void
    {
        // logo_path points at a file that was never actually stored.
        Setting::current()->update(['logo_path' => 'logos/does-not-exist.png']);

        $json = $this->get('/shop/api/content')->assertOk()->json();

        $this->assertNull($json['logo']);
    }

    public function test_shop_content_returns_the_logo_url_when_the_file_exists(): void
    {
        Storage::disk('public')->put('logos/real.png', 'fake-bytes');
        Setting::current()->update(['logo_path' => 'logos/real.png']);

        $json = $this->get('/shop/api/content')->assertOk()->json();

        $this->assertNotNull($json['logo']);
        $this->assertStringContainsString('logos/real.png', $json['logo']);
    }

    public function test_manifest_never_references_the_logo_path_even_when_missing(): void
    {
        Setting::current()->update(['logo_path' => 'logos/does-not-exist.png']);

        $json = $this->get('/manifest/storefront.webmanifest')->assertOk()->json();

        $this->assertStringNotContainsString('does-not-exist', $json['icons'][0]['src']);
        $this->assertStringContainsString('/app-icon/storefront-192.png', $json['icons'][0]['src']);
    }
}
