<?php

namespace App\Notifications;

use App\Models\NotificationPreference;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\Channels\Channel;
use App\Notifications\Channels\DatabaseChannel;
use App\Notifications\Channels\MailChannel;
use App\Notifications\Channels\WebPushChannel;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

// Resolves "which channels should this notification actually go out on, for this
// owner, right now". The single place the severity rules live.
class NotificationPolicy
{
    // Registration order is display order on the preferences page.
    /** @return array<int, Channel> */
    public static function channels(): array
    {
        return [new DatabaseChannel, new MailChannel, new WebPushChannel];
    }

    public static function channel(string $key): ?Channel
    {
        foreach (self::channels() as $channel) {
            if ($channel->key() === $key) {
                return $channel;
            }
        }

        return null;
    }

    /**
     * The channels a notification in $category should deliver on for $user.
     *
     * @param  array<string, bool>|null  $preferences  Pre-loaded map from NotificationPreference::mapFor(),
     *                                                 so notifying several owners does not re-query per owner.
     * @return array<int, string>
     */
    public static function channelsFor(
        User $user,
        NotificationCategory $category,
        ?array $preferences = null,
        ?CarbonInterface $now = null,
    ): array {
        $preferences ??= NotificationPreference::mapFor($user);
        $critical = $category->isCritical();
        $quiet = ! $critical && self::inQuietHours($now);

        $keys = [];

        foreach (self::channels() as $channel) {
            $key = $channel->key();
            $isDatabase = $channel instanceof DatabaseChannel;

            // The rule the whole tier split exists for: a critical alert always
            // lands in the bell, whatever the owner has stored. Preferences can
            // only ADD channels to a critical category, never remove this one.
            if ($critical && $isDatabase) {
                $keys[] = $key;

                continue;
            }

            if (! $channel->isAvailable()) {
                continue;
            }

            // Quiet hours mute outbound channels for normal events only. The
            // in-app bell is passive — nothing buzzes — so it is never muted by
            // the window, otherwise an overnight event would vanish entirely.
            if ($quiet && ! $isDatabase) {
                continue;
            }

            // Digested categories skip immediate outbound delivery; the scheduled
            // notifications:digest command sends one summary instead. The bell
            // still records each event as it happens.
            if (! $isDatabase && self::isDigested($user, $category, $key)) {
                continue;
            }

            if (self::enabled($preferences, $category, $key)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    // A missing row means "never configured", NOT "disabled" — otherwise a
    // fresh install would silently notify about nothing.
    // Default: in-app on, every outbound channel off until explicitly opted in.
    private static function enabled(array $preferences, NotificationCategory $category, string $channelKey): bool
    {
        return $preferences[NotificationPreference::key($category, $channelKey)]
            ?? $channelKey === 'database';
    }

    // A critical alert is never held for a digest — finding out tomorrow morning
    // that a settled bill was voided defeats the point of the alert.
    public static function isDigested(User $user, NotificationCategory $category, string $channelKey): bool
    {
        if ($category->isCritical()) {
            return false;
        }

        return in_array($category->value, NotificationPreference::digestedCategories($user, $channelKey), true);
    }

    public static function inQuietHours(?CarbonInterface $now = null): bool
    {
        $settings = Setting::current();
        $start = $settings->quiet_hours_start;
        $end = $settings->quiet_hours_end;

        if (! $start || ! $end) {
            return false;
        }

        $tz = config('app.timezone');
        $now = $now ? $now->copy()->setTimezone($tz) : Carbon::now($tz);
        $minutes = $now->hour * 60 + $now->minute;

        $from = self::minutes($start);
        $to = self::minutes($end);

        if ($from === $to) {
            return false;
        }

        // A window whose end is before its start spans midnight (23:00–07:00),
        // so the test flips from "between" to "outside".
        return $from < $to
            ? $minutes >= $from && $minutes < $to
            : $minutes >= $from || $minutes < $to;
    }

    private static function minutes(string $time): int
    {
        [$h, $m] = array_pad(explode(':', $time), 2, '0');

        return ((int) $h) * 60 + (int) $m;
    }
}
