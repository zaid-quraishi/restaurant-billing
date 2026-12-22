<?php

namespace Tests\Feature;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// The owner's accent colour is in the first HTML response, so the page never flashes the
// default colour.
class StorefrontAccentTest extends TestCase
{
    use RefreshDatabase;

    public function test_storefront_html_paints_the_accent_on_first_byte(): void
    {
        Setting::current()->update(['accent_color' => '#2563eb']);

        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('<style>:root{', $html);
        $this->assertStringContainsString('--color-brand-500:#2563eb', $html);
        $this->assertStringContainsString('--shop-accent:#2563eb', $html);

        // It must land inside <head>, so it's already applied before <body>/React
        // ever paints — not appended after the fact by client-side JS.
        $headEnd = strpos($html, '</head>');
        $this->assertNotFalse($headEnd);
        $this->assertLessThan($headEnd, strpos($html, '--color-brand-500:#2563eb'));

        // And it must come after the compiled app.css link, so it wins the cascade
        // on the equal-specificity `:root` rule (last declaration wins) instead of
        // being overridden back to the saffron default baked into app.css.
        $cssLinkPos = strpos($html, 'app-'); // hashed Vite filename, e.g. assets/app-XXXX.css
        $this->assertNotFalse($cssLinkPos, 'expected the compiled app.css link in the response');
        $this->assertLessThan(
            strpos($html, '--color-brand-500:#2563eb'),
            $cssLinkPos,
            'the accent style block must appear after the app.css link so it wins the cascade'
        );
    }

    public function test_storefront_html_keeps_the_saffron_default_when_no_accent_is_set(): void
    {
        $this->assertNull(Setting::current()->accent_color);

        $html = $this->get('/')->assertOk()->getContent();

        // No accent set → AccentTheme::styleTag() returns '' → no :root override
        // injected at all, so app.css's own saffron @theme values stand untouched.
        $this->assertStringNotContainsString('--color-brand-500:', $html);
    }
}
