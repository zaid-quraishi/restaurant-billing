<?php

namespace Tests\Feature;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

// IconController draws a branded icon per role, independent of the uploaded logo.
class AppIconTest extends TestCase
{
    use RefreshDatabase;

    public static function roleSizeProvider(): array
    {
        $cases = [];
        foreach (['owner', 'cashier', 'kitchen', 'waiter', 'floor', 'storefront'] as $role) {
            foreach ([32, 192, 512] as $size) {
                $cases["{$role}-{$size}"] = [$role, $size];
            }
        }

        return $cases;
    }

    #[DataProvider('roleSizeProvider')]
    public function test_icon_route_returns_a_real_png_for_every_role_and_size(string $role, int $size): void
    {
        $res = $this->get("/app-icon/{$role}-{$size}.png")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');

        $bytes = $res->getContent();
        // A flat-colour 32px PNG compresses very well — assert against the PNG
        // signature + a real decodable image instead of a fixed byte count.
        $this->assertSame("\x89PNG\r\n\x1a\n", substr($bytes, 0, 8), 'expected a valid PNG signature');
        $img = imagecreatefromstring($bytes);
        $this->assertNotFalse($img, 'expected a decodable PNG body');
        $this->assertSame($size, imagesx($img));
        $this->assertSame($size, imagesy($img));
        imagedestroy($img);
    }

    public function test_unknown_role_404s(): void
    {
        $this->get('/app-icon/bogus-192.png')->assertNotFound();
    }

    public function test_unsupported_size_404s(): void
    {
        $this->get('/app-icon/owner-999.png')->assertNotFound();
    }

    public function test_icon_carries_the_accent_colour(): void
    {
        Setting::current()->update(['accent_color' => '#2563eb']);

        $bytes = $this->get('/app-icon/owner-32.png')->assertOk()->getContent();

        $img = imagecreatefromstring($bytes);
        // Sample a corner pixel, away from the centered glyph — should be the flat
        // accent background fill.
        $rgb = imagecolorat($img, 1, 1);
        $r = ($rgb >> 16) & 0xFF;
        $g = ($rgb >> 8) & 0xFF;
        $b = $rgb & 0xFF;
        imagedestroy($img);

        $this->assertSame([0x25, 0x63, 0xEB], [$r, $g, $b]);
    }

    public function test_changing_the_accent_invalidates_the_cached_icon(): void
    {
        Setting::current()->update(['accent_color' => '#2563eb']);

        $first = $this->get('/app-icon/owner-32.png')->assertOk()->getContent();

        Setting::current()->update(['accent_color' => '#16a34a']);
        $this->assertFalse(Storage::disk('public')->exists('app-icons/owner-32.png'), 'saving a new accent_color must purge the icon cache');

        $second = $this->get('/app-icon/owner-32.png')->assertOk()->getContent();

        $this->assertNotSame($first, $second, 'the icon must be regenerated (not served stale) after a rebrand');
    }
}
