<?php

namespace App\Models;

use App\Support\MenuImageLibrary;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

class MenuItem extends Model
{
    protected $fillable = [
        'category_id', 'name', 'shortcode', 'price', 'gst_rate',
        'is_veg', 'is_active', 'description', 'image_path', 'position',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'gst_rate' => 'decimal:2',
        'is_veg' => 'boolean',
        'is_active' => 'boolean',
    ];

    // /api/menu serialises the model as it is.
    protected $appends = ['image_url'];

    protected static function booted(): void
    {
        // New items with no photo get a best-effort match from the bundled
        // stock library so the menu never shows a blank tile.
        static::created(function (MenuItem $item) {
            if ($item->image_path) {
                return;
            }

            $path = MenuImageLibrary::match($item->name, (bool) $item->is_veg);
            if (! $path) {
                return;
            }

            $item->image_path = $path;
            $item->saveQuietly();
        });
    }

    // Library refs (lib/...) are static files in public/; uploads live on the public disk.
    public function getImageUrlAttribute(): ?string
    {
        if (! $this->image_path) {
            return null;
        }

        if (str_starts_with($this->image_path, 'lib/')) {
            return asset($this->image_path);
        }

        return Storage::disk('public')->url($this->image_path);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function variations(): HasMany
    {
        return $this->hasMany(ItemVariation::class);
    }

    public function recipeItems(): HasMany
    {
        return $this->hasMany(RecipeItem::class);
    }
}
