<?php

namespace App\Support;

// PHP twin of resources/js/accent.js's accentStyle() — same ramp math, so the
// storefront blade can paint the owner's accent inline on the very first byte
// instead of waiting for shop/main.jsx to fetch /shop/api/content and apply it
// client-side (which otherwise flashes the saffron default first). Keep the two
// in sync if the ramp/shade math ever changes.
class AccentTheme
{
    /**
     * @return array<string,string>|null CSS custom-property name => value, or
     *                                   null when no accent is set (caller keeps
     *                                   app.css's saffron @theme defaults).
     */
    public static function cssVars(?string $hex): ?array
    {
        $raw = self::hexToRgb($hex);
        if (! $raw) {
            return null;
        }

        $white = [255, 255, 255];
        $black = [0, 0, 0];
        $lum = (0.299 * $raw[0] + 0.587 * $raw[1] + 0.114 * $raw[2]) / 255;
        // Darken very light accents so white CTA text stays legible — mirrors accent.js.
        $base = $lum > 0.62 ? self::mix($raw, $black, ($lum - 0.5) * 0.9) : $raw;

        $vars = [
            '--shop-accent' => self::toHex($raw),
            '--color-brand-500' => self::toHex($base),
        ];

        foreach (['50' => 0.92, '100' => 0.84, '200' => 0.70, '300' => 0.50, '400' => 0.24] as $shade => $t) {
            $vars["--color-brand-{$shade}"] = self::toHex(self::mix($base, $white, $t));
        }
        foreach (['600' => 0.14, '700' => 0.30, '800' => 0.44, '900' => 0.56] as $shade => $t) {
            $vars["--color-brand-{$shade}"] = self::toHex(self::mix($base, $black, $t));
        }

        $c = array_map(fn ($x) => self::clamp($x), $base);
        $vars['--shadow-brand'] = sprintf('0 4px 14px -3px rgb(%d %d %d / 0.40)', $c[0], $c[1], $c[2]);

        return $vars;
    }

    /**
     * Inline `<style>` block for the storefront `<head>`, placed AFTER the Vite
     * app.css link so it wins the cascade on the equal-specificity `:root` rule
     * (last declaration wins). Empty string when no accent is set.
     */
    public static function styleTag(?string $hex): string
    {
        $vars = self::cssVars($hex);
        if (! $vars) {
            return '';
        }

        $decls = [];
        foreach ($vars as $name => $value) {
            $decls[] = $name.':'.$value;
        }

        return '<style>:root{'.implode(';', $decls).'}</style>';
    }

    /** @return array{0:int,1:int,2:int}|null */
    private static function hexToRgb(?string $hex): ?array
    {
        if (! $hex || ! preg_match('/^#?([0-9a-f]{6})$/i', trim($hex), $m)) {
            return null;
        }
        $n = hexdec($m[1]);

        return [($n >> 16) & 255, ($n >> 8) & 255, $n & 255];
    }

    private static function clamp(float $x): int
    {
        return max(0, min(255, (int) round($x)));
    }

    /** @param array{0:float,1:float,2:float} $rgb */
    private static function toHex(array $rgb): string
    {
        return '#'.sprintf('%02x%02x%02x', self::clamp($rgb[0]), self::clamp($rgb[1]), self::clamp($rgb[2]));
    }

    /**
     * @param  array{0:float,1:float,2:float}  $a
     * @param  array{0:float,1:float,2:float}  $b
     * @return array{0:float,1:float,2:float}
     */
    private static function mix(array $a, array $b, float $t): array
    {
        return [
            $a[0] * (1 - $t) + $b[0] * $t,
            $a[1] * (1 - $t) + $b[1] * $t,
            $a[2] * (1 - $t) + $b[2] * $t,
        ];
    }
}
