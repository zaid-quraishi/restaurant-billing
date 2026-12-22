<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\MenuItems\Pages\CreateMenuItem;
use App\Models\Category;
use App\Models\MenuItem;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

// Dish photos are served from the app's own origin, so an SVG (which can carry a script) would
// be stored XSS. Only raster formats are accepted.
class MenuItemPhotoUploadTest extends TestCase
{
    use RefreshDatabase;

    private function fill(UploadedFile $photo)
    {
        $cat = Category::create(['name' => 'Mains', 'is_active' => true]);
        $this->actingAs(User::factory()->create(['role' => 'owner']));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return Livewire::test(CreateMenuItem::class)
            ->fillForm([
                'category_id' => $cat->id,
                'name' => 'Dal',
                'price' => 100,
                'gst_rate' => 5,
                'image_path' => $photo,
                'variations' => [],
                'recipeItems' => [],
            ])
            ->call('create');
    }

    public function test_svg_dish_photo_is_rejected(): void
    {
        Storage::fake('public');
        $svg = UploadedFile::fake()->createWithContent('dish.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

        $this->fill($svg)->assertHasFormErrors(['image_path']);
        $this->assertSame(0, MenuItem::count(), 'no svg dish photos');
    }

    public function test_jpeg_dish_photo_is_accepted(): void
    {
        Storage::fake('public');

        $this->fill(UploadedFile::fake()->image('dish.jpg', 400, 300))->assertHasNoFormErrors();
        $this->assertSame(1, MenuItem::count());
    }
}
