<?php

namespace App\Models;

use App\Support\PaperSize;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class Setting extends Model
{
    protected $fillable = [
        'upi_id', 'upi_name', 'gstin', 'logo_path', 'accent_color', 'tagline', 'about_story', 'founder_message',
        'phone', 'whatsapp', 'instagram', 'facebook', 'hours', 'address', 'map_embed',
        'online_ordering', 'delivery_enabled', 'onboarding',
        'discount_alert_threshold', 'quiet_hours_start', 'quiet_hours_end',
        'paper_size',
    ];

    /**
     * Model-level default as well as a column default: firstOrCreate returns the
     * attributes it built instead of re-reading the row, so on the very first call
     * a database default alone would leave paper_size null in memory.
     */
    protected $attributes = [
        'paper_size' => 'thermal80',
    ];

    protected $casts = [
        'online_ordering' => 'boolean',
        'delivery_enabled' => 'boolean',
        'onboarding' => 'array',
        'discount_alert_threshold' => 'decimal:2',
        'paper_size' => PaperSize::class,
    ];

    // The single settings row, created from the .env defaults on first use. Unguarded
    // because id is not fillable: a guarded firstOrCreate would silently drop it and
    // insert a second row under the next sequence value.
    public static function current(): self
    {
        return static::unguarded(fn (): self => static::firstOrCreate(
            ['id' => 1],
            ['upi_id' => config('upi.id'), 'upi_name' => config('upi.name')],
        ));
    }

    // Null when the file is missing on disk, so no page ever links a broken image.
    public function logoUrl(): ?string
    {
        $disk = Storage::disk('public');

        return $this->logo_path && $disk->exists($this->logo_path) ? $disk->url($this->logo_path) : null;
    }

    protected static function booted(): void
    {
        // IconController caches generated icons by role and size only, so a new
        // accent colour has to drop them.
        static::saved(function (Setting $s) {
            if ($s->wasChanged('accent_color')) {
                Storage::disk('public')->deleteDirectory('app-icons');
            }
        });
    }
}
