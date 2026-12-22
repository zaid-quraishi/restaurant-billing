<?php

namespace App\Console\Commands;

use App\Mail\NotificationDigest;
use App\Models\NotificationPreference;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\NotificationCategory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * Sends one summary email per owner for the categories they've marked as
 * digested, covering the last N hours.
 *
 * Deliberately STATELESS: the window is "since now minus N hours" and the run is
 * scheduled daily, so nothing tracks which notifications have already been
 * digested. A skipped run leaves a gap instead of double-sending on the next one;
 * everything in the summary is still visible in the bell.
 *
 * Only `normal` categories are ever included; critical alerts were delivered
 * immediately and must never be held (NotificationPolicy::isDigested).
 */
class SendNotificationDigests extends Command
{
    protected $signature = 'notifications:digest {--hours=24 : Window to summarise}';

    protected $description = 'Email each owner a summary of their digested notification categories';

    public function handle(): int
    {
        $hours = (int) $this->option('hours');
        $sent = 0;

        $restaurant = Setting::current()->upi_name ?: config('app.name');

        foreach (User::where('role', 'owner')->whereNotNull('email')->get() as $owner) {
            $categories = array_values(array_filter(
                NotificationPreference::digestedCategories($owner),
                fn (string $c): bool => ! (NotificationCategory::tryFrom($c)?->isCritical() ?? true),
            ));

            if (! $categories) {
                continue;
            }

            $notifications = $owner->notifications()
                ->where('created_at', '>=', now()->subHours($hours))
                ->get()
                ->filter(fn ($n): bool => in_array($n->data['category'] ?? null, $categories, true))
                ->sortBy('created_at')
                ->values();

            // A quiet window sends nothing rather than an empty summary.
            if ($notifications->isEmpty()) {
                continue;
            }

            try {
                Mail::to($owner->email)->send(new NotificationDigest($restaurant, $notifications));
                $sent++;
            } catch (\Throwable $e) {
                report($e);
                $this->warn("Digest failed for owner #{$owner->id}: {$e->getMessage()}");
            }
        }

        $this->info("{$sent} digest(s) sent.");

        return self::SUCCESS;
    }
}
