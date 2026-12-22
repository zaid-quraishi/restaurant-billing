<?php

namespace App\Filament\Pages;

use App\Models\Setting;
use App\Support\ColorExtractor;
use App\Support\LogoProcessor;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\WithFileUploads;

class ManageUpi extends Page
{
    use WithFileUploads;

    protected string $view = 'filament.pages.manage-upi';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static ?string $navigationLabel = 'Website & Payments';

    protected static ?string $title = 'Website & Payments';

    public array $f = [];

    protected array $fields = [
        'upi_id', 'upi_name', 'gstin', 'tagline', 'about_story', 'founder_message',
        'phone', 'whatsapp', 'instagram', 'facebook', 'hours', 'address', 'map_embed',
    ];

    public bool $online_ordering = true;

    public bool $delivery_enabled = true;

    public $logo = null;            // freshly picked upload (temporary)

    public ?string $currentLogo = null;   // public URL of the saved logo, for preview

    public ?string $accentColor = null;   // extracted hex, for the swatch

    public function mount(): void
    {
        $s = Setting::current();
        foreach ($this->fields as $key) {
            $this->f[$key] = $s->{$key} ?? '';
        }
        $this->online_ordering = (bool) $s->online_ordering;
        $this->delivery_enabled = (bool) $s->delivery_enabled;
        $this->currentLogo = $s->logoUrl();
        $this->accentColor = $s->accent_color;
    }

    public function save(): void
    {
        // 20MB is a generous ceiling on the raw upload, not the stored size — it's
        // downscaled to ≤512px and re-encoded via LogoProcessor below, so even a
        // big phone photo lands on disk as a lean PNG (tens of KB).
        $this->validate(['logo' => 'nullable|image|max:20480']);

        $data = [];
        foreach ($this->fields as $key) {
            $data[$key] = trim((string) ($this->f[$key] ?? '')) ?: null;
        }
        $data['online_ordering'] = $this->online_ordering;
        $data['delivery_enabled'] = $this->delivery_enabled;

        // New logo → resize, store on the public disk, and derive the accent colour from it.
        if ($this->logo) {
            $resized = LogoProcessor::resize($this->logo);
            $path = 'logos/'.Str::random(40).'.png';
            Storage::disk('public')->put($path, $resized);
            $data['logo_path'] = $path;
            $data['accent_color'] = ColorExtractor::dominant(Storage::disk('public')->path($path));
            $this->currentLogo = Storage::disk('public')->url($path);
            $this->accentColor = $data['accent_color'];
            $this->logo = null;
        }

        Setting::current()->update($data);

        Notification::make()->title('Saved')->body('Website content and payment settings updated.')->success()->send();
    }
}
