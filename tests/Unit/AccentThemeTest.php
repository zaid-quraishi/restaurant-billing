<?php

namespace Tests\Unit;

use App\Support\AccentTheme;
use Tests\TestCase;

// AccentTheme is the PHP twin of accentStyle() in resources/js/accent.js.
class AccentThemeTest extends TestCase
{
    public function test_no_accent_returns_null_so_the_saffron_theme_default_stands(): void
    {
        $this->assertNull(AccentTheme::cssVars(null));
        $this->assertSame('', AccentTheme::styleTag(null));
    }

    public function test_invalid_hex_is_ignored(): void
    {
        $this->assertNull(AccentTheme::cssVars('not-a-colour'));
        $this->assertNull(AccentTheme::cssVars('#12345')); // 5 digits, not 6
    }

    public function test_a_normal_accent_drives_the_500_shade_directly(): void
    {
        // Mid-brightness blue: luminance well under the 0.62 lighten-avoidance
        // threshold, so --color-brand-500 is the accent verbatim (mirrors accent.js).
        $vars = AccentTheme::cssVars('#2563eb');

        $this->assertSame('#2563eb', $vars['--shop-accent']);
        $this->assertSame('#2563eb', $vars['--color-brand-500']);
        $this->assertArrayHasKey('--color-brand-50', $vars);
        $this->assertArrayHasKey('--color-brand-900', $vars);
        $this->assertStringContainsString('rgb(', $vars['--shadow-brand']);
    }

    public function test_a_very_light_accent_is_darkened_for_500_so_white_cta_text_stays_legible(): void
    {
        // Near-white/pastel accent — luminance over 0.62 — accent.js darkens the
        // base used for -500 (and everything derived from it) rather than using
        // the raw pastel, otherwise white button text would be unreadable.
        $vars = AccentTheme::cssVars('#fdf6e3');

        $this->assertSame('#fdf6e3', $vars['--shop-accent']); // the raw accent is preserved verbatim
        $this->assertNotSame('#fdf6e3', $vars['--color-brand-500']); // but the working base is darker
    }

    public function test_style_tag_wraps_vars_in_a_root_block(): void
    {
        $tag = AccentTheme::styleTag('#2563eb');

        $this->assertStringStartsWith('<style>:root{', $tag);
        $this->assertStringContainsString('--color-brand-500:#2563eb', $tag);
        $this->assertStringEndsWith('}</style>', $tag);
    }
}
