<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

// Generates a branded app icon per role: a square in the owner's accent colour with
// the role's letter on it. Independent of the uploaded logo, so a missing logo file
// can never break an installed app's icon.
//
// The six letters are drawn as thick rounded strokes instead of with imagettftext:
// that stays crisp at every size and avoids shipping a font for six characters.
class IconController extends Controller
{
    // Each letter: a list of polylines, each polyline a list of [x, y] points in
    // a 0..1 unit square. Kept inside a 0.20–0.80 box so the glyph sits within the
    // maskable-icon safe zone (centered ~80%-diameter circle) regardless of size.
    private const GLYPHS = [
        'A' => [
            [[0.20, 0.82], [0.50, 0.20], [0.80, 0.82]],
            [[0.32, 0.58], [0.68, 0.58]],
        ],
        'T' => [
            [[0.20, 0.22], [0.80, 0.22]],
            [[0.50, 0.22], [0.50, 0.82]],
        ],
        'K' => [
            [[0.24, 0.20], [0.24, 0.82]],
            [[0.24, 0.53], [0.78, 0.20]],
            [[0.24, 0.53], [0.78, 0.82]],
        ],
        'C' => [
            [[0.78, 0.24], [0.26, 0.24], [0.26, 0.80], [0.78, 0.80]],
        ],
        'F' => [
            [[0.26, 0.82], [0.26, 0.20], [0.76, 0.20]],
            [[0.26, 0.52], [0.62, 0.52]],
        ],
        'S' => [
            [[0.76, 0.26], [0.26, 0.26], [0.26, 0.52], [0.76, 0.52], [0.76, 0.80], [0.26, 0.80]],
        ],
    ];

    public function show(string $role, string $size): Response
    {
        $app = config("apps.{$role}");
        abort_unless($app, 404);

        $px = (int) $size;
        $path = "app-icons/{$role}-{$size}.png";
        $disk = Storage::disk('public');

        if (! $disk->exists($path)) {
            $disk->put($path, $this->render($app['letter'], $px));
        }

        return response($disk->get($path), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    private function render(string $letter, int $px): string
    {
        [$r, $g, $b] = $this->rgb(Setting::current()->accent_color);

        $img = imagecreatetruecolor($px, $px);
        $bg = imagecolorallocate($img, $r, $g, $b);
        imagefilledrectangle($img, 0, 0, $px, $px, $bg);

        // Legible contrast: dark ink on a light accent, white on a dark one.
        $luma = (0.299 * $r + 0.587 * $g + 0.114 * $b) / 255;
        $fg = $luma > 0.6
            ? imagecolorallocate($img, 0x1A, 0x1A, 0x1A)
            : imagecolorallocate($img, 0xFF, 0xFF, 0xFF);

        // No imageantialias(): GD only antialiases 1px lines, so it would override
        // imagesetthickness(). The round joints already read as smooth.
        $this->drawGlyph($img, $letter, $px, $fg);

        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return $bytes;
    }

    private function drawGlyph($img, string $letter, int $px, int $fg): void
    {
        $glyph = self::GLYPHS[strtoupper($letter)] ?? self::GLYPHS['A'];
        $stroke = max(2, (int) round($px * 0.09));
        imagesetthickness($img, $stroke);

        foreach ($glyph as $polyline) {
            $points = array_map(
                fn (array $p) => [(int) round($p[0] * $px), (int) round($p[1] * $px)],
                $polyline,
            );

            for ($i = 0; $i < count($points) - 1; $i++) {
                imageline($img, $points[$i][0], $points[$i][1], $points[$i + 1][0], $points[$i + 1][1], $fg);
            }
            // Round the joints/caps so connected segments read as one continuous
            // bold stroke instead of showing GD's square line ends.
            foreach ($points as $p) {
                imagefilledellipse($img, $p[0], $p[1], $stroke, $stroke, $fg);
            }
        }
    }

    /** @return array{0:int,1:int,2:int} */
    private function rgb(?string $hex): array
    {
        $hex ??= '#F97316'; // saffron default, mirrors ManifestController/pwa-meta
        if (! preg_match('/^#([0-9a-f]{6})$/i', $hex, $m)) {
            $m = [1 => 'F97316'];
        }

        return array_map('hexdec', str_split($m[1], 2));
    }
}
