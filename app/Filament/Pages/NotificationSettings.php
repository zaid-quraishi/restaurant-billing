<?php

namespace App\Filament\Pages;

use App\Models\NotificationPreference;
use App\Models\Setting;
use App\Notifications\Channels\Channel;
use App\Notifications\NotificationCategory;
use App\Notifications\NotificationPolicy;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

class NotificationSettings extends Page
{
    protected string $view = 'filament.pages.notification-settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBell;

    protected static ?string $navigationLabel = 'Notifications';

    protected static ?string $title = 'Notifications';

    /** Matrix state, keyed "category|channel" to match NotificationPreference::key(). */
    public array $matrix = [];

    /** Digest state, keyed by category value. Normal categories only. */
    public array $digest = [];

    public string $discountThreshold = '0';

    public ?string $quietStart = null;

    public ?string $quietEnd = null;

    public function mount(): void
    {
        $user = auth()->user();
        $stored = NotificationPreference::mapFor($user);

        foreach (NotificationCategory::cases() as $category) {
            foreach (NotificationPolicy::channels() as $channel) {
                $key = NotificationPreference::key($category, $channel->key());

                // Critical + in-app is pinned on and not editable — the state is
                // shown so the owner can see it is covered, not so they can change it.
                $this->matrix[$key] = $this->isLocked($category, $channel)
                    ? true
                    : ($stored[$key] ?? $channel->key() === 'database');
            }
        }

        // Digest rides the mail preference row — it describes how that category is
        // emailed, and only outbound channels can be digested at all.
        $digested = NotificationPreference::digestedCategories($user);
        foreach (NotificationCategory::normal() as $category) {
            $this->digest[$category->value] = in_array($category->value, $digested, true);
        }

        $s = Setting::current();
        $this->discountThreshold = (string) ($s->discount_alert_threshold ?? 0);
        $this->quietStart = $s->quiet_hours_start ? substr((string) $s->quiet_hours_start, 0, 5) : null;
        $this->quietEnd = $s->quiet_hours_end ? substr((string) $s->quiet_hours_end, 0, 5) : null;
    }

    public function save(): void
    {
        $this->validate([
            'discountThreshold' => ['required', 'numeric', 'min:0'],
            'quietStart' => ['nullable', 'date_format:H:i'],
            'quietEnd' => ['nullable', 'date_format:H:i'],
        ]);

        $user = auth()->user();

        foreach (NotificationCategory::cases() as $category) {
            foreach (NotificationPolicy::channels() as $channel) {
                // Never persist a row the owner cannot control: a locked or
                // unavailable cell would freeze today's answer into the database
                // and keep applying it after the deployment gains the channel.
                if ($this->isLocked($category, $channel) || ! $channel->isAvailable()) {
                    continue;
                }

                $key = NotificationPreference::key($category, $channel->key());

                $attributes = ['enabled' => (bool) ($this->matrix[$key] ?? false)];

                // Digest lives on the mail row and never applies to a critical
                // category — those must arrive immediately or not at all.
                if ($channel->key() === 'mail') {
                    $attributes['digest'] = ! $category->isCritical() && (bool) ($this->digest[$category->value] ?? false);
                }

                NotificationPreference::updateOrCreate(
                    ['user_id' => $user->getKey(), 'category' => $category->value, 'channel' => $channel->key()],
                    $attributes,
                );
            }
        }

        Setting::current()->update([
            'discount_alert_threshold' => (float) $this->discountThreshold,
            'quiet_hours_start' => $this->quietStart ?: null,
            'quiet_hours_end' => $this->quietEnd ?: null,
        ]);

        Notification::make()->title('Saved')->body('Notification preferences updated.')->success()->send();
    }

    public function isLocked(NotificationCategory $category, Channel $channel): bool
    {
        return $category->isCritical() && $channel->key() === 'database';
    }

    /** @return array<int, NotificationCategory> */
    public function criticalCategories(): array
    {
        return NotificationCategory::critical();
    }

    /** @return array<int, NotificationCategory> */
    public function normalCategories(): array
    {
        return NotificationCategory::normal();
    }

    /** @return array<int, Channel> */
    public function channels(): array
    {
        return NotificationPolicy::channels();
    }

    // Digest only means anything once there is an outbound channel to batch.
    public function mailAvailable(): bool
    {
        return NotificationPolicy::channel('mail')?->isAvailable() ?? false;
    }

    public function pushAvailable(): bool
    {
        return NotificationPolicy::channel('webpush')?->isAvailable() ?? false;
    }

    public function vapidPublicKey(): string
    {
        return (string) config('webpush.public_key');
    }
}
