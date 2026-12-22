<?php

namespace Tests\Unit;

use App\Support\MenuImageLibrary;
use Tests\TestCase;

// A vegetarian dish must never get a meat photo, and a single generic word is not a match.
// Runs against the bundled public/lib/index.json.
class MenuImageLibraryVegSafetyTest extends TestCase
{
    public function test_veg_item_never_gets_a_non_veg_library_image(): void
    {
        // "Chicken Curry" strongly matches lib/chicken-curry.jpg (2/2 tokens),
        // but flagged veg the non-veg-tagged entry must be refused, not returned.
        $this->assertNull(MenuImageLibrary::match('Chicken Curry', true));

        // Flagged correctly as non-veg, the same name gets its real match.
        $this->assertSame('lib/chicken-curry.jpg', MenuImageLibrary::match('Chicken Curry', false));
    }

    public function test_weak_one_token_overlap_yields_no_image(): void
    {
        // Only "chicken" overlaps out of 3 significant name tokens (1/3) — too
        // weak to award a photo at all, regardless of veg status.
        $this->assertNull(MenuImageLibrary::match('Amazing Chicken Deluxe', true));
    }
}
