<?php

namespace App\Services;

use App\Models\NotificationPreference;
use App\Models\User;
use App\Notifications\OwnerNotification;
use Illuminate\Support\Facades\Notification as NotificationFacade;

// The single entry point for "tell the owners about this".
//
// It never throws. A notification is advisory; the settle/void/discount that
// triggered it is the real work, so a failure here is reported and swallowed.
class OwnerNotifier
{
    public function notifyOwners(OwnerNotification $notification): void
    {
        try {
            $owners = User::query()->where('role', 'owner')->get();

            if ($owners->isEmpty()) {
                return;
            }

            foreach ($owners as $owner) {
                // Resolve each owner's stored preferences once, then hand them to
                // the notification so via() doesn't re-query per channel.
                $notification->preferences = NotificationPreference::mapFor($owner);
                NotificationFacade::send([$owner], $notification);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
