<?php

namespace App\Notifications\Channels;

// Availability descriptor for the push channel (the preference-matrix half).
// Actual delivery lives in WebPushDelivery; this only answers "can this
// deployment push at all" — no VAPID keys, no channel, same gating pattern
// as MailChannel-without-a-queue.
class WebPushChannel implements Channel
{
    public function key(): string
    {
        return 'webpush';
    }

    public function label(): string
    {
        return 'Phone push';
    }

    public function isAvailable(): bool
    {
        return (bool) (config('webpush.public_key') && config('webpush.private_key'));
    }

    public function unavailableReason(): string
    {
        return $this->isAvailable() ? '' : 'Push notifications are not configured here.';
    }
}
