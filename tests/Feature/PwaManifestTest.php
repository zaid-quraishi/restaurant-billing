<?php

namespace Tests\Feature;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// The "install as app" manifest: defaults without branding, the restaurant's own name and
// accent with it, and one manifest per role in config/apps.php.
class PwaManifestTest extends TestCase
{
    use RefreshDatabase;

    public function test_manifest_falls_back_to_defaults_without_branding(): void
    {
        $expectedName = Setting::current()->upi_name ?: 'Our Kitchen';

        // Without a role the manifest is the storefront's.
        $res = $this->get('/manifest.webmanifest')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/manifest+json');

        $json = $res->json();
        $this->assertSame("{$expectedName} · Shop", $json['name']);
        $this->assertSame('Shop', $json['short_name']);
        $this->assertSame('standalone', $json['display']);
        $this->assertSame('/', $json['start_url']);
        $this->assertSame('#ef6c1a', $json['theme_color']); // no accent_color seeded → saffron default
        $this->assertSame('#ef6c1a', $json['background_color']);
        $this->assertCount(2, $json['icons']);
        $this->assertStringContainsString('/app-icon/storefront-192.png', $json['icons'][0]['src']);
        $this->assertSame('image/png', $json['icons'][0]['type']);
        $this->assertSame('any maskable', $json['icons'][0]['purpose']);
        $this->assertStringContainsString('/app-icon/storefront-512.png', $json['icons'][1]['src']);
    }

    public function test_manifest_reflects_the_branding(): void
    {
        Setting::current()->update([
            'upi_name' => 'Spice Route Diner',
            'accent_color' => '#2563eb',
            'logo_path' => 'logos/spice-route.png',
        ]);

        $json = $this->get('/manifest.webmanifest')->assertOk()->json();

        $this->assertSame('Spice Route Diner · Shop', $json['name']);
        $this->assertSame('Shop', $json['short_name']);
        $this->assertSame('#2563eb', $json['theme_color']);
        $this->assertSame('#2563eb', $json['background_color']);
        // Icons are always generated PNGs — never the raw (possibly missing) uploaded
        // logo file, so a dangling logo_path can never leak a 404 URL into the manifest.
        $this->assertSame('image/png', $json['icons'][0]['type']);
        $this->assertStringContainsString('/app-icon/storefront-192.png', $json['icons'][0]['src']);
        $this->assertStringNotContainsString('spice-route', $json['icons'][0]['src']);
    }

    public function test_each_role_gets_its_own_manifest(): void
    {
        $cases = [
            'owner' => ['Admin', '/admin'],
            'cashier' => ['Till', '/pos'],
            'kitchen' => ['Kitchen', '/kds'],
            'waiter' => ['Captain', '/captain'],
            'floor' => ['Floor', '/floor'],
            'storefront' => ['Shop', '/'],
        ];

        foreach ($cases as $role => [$appName, $startUrl]) {
            $json = $this->get("/manifest/{$role}.webmanifest")->assertOk()->json();

            $this->assertSame($appName, $json['short_name'], "role={$role}");
            $this->assertSame($startUrl, $json['start_url'], "role={$role}");
            $this->assertStringContainsString("/app-icon/{$role}-192.png", $json['icons'][0]['src'], "role={$role}");
        }
    }

    public function test_unknown_role_manifest_404s(): void
    {
        $this->get('/manifest/bogus.webmanifest')->assertNotFound();
    }
}
