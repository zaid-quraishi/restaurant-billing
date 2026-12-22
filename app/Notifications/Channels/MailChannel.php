<?php

namespace App\Notifications\Channels;

// Available only with a real queue: on the sync driver an SMTP round trip would run
// inside the request a cashier is waiting on.
class MailChannel implements Channel
{
    public function key(): string
    {
        return 'mail';
    }

    public function label(): string
    {
        return 'Email';
    }

    public function isAvailable(): bool
    {
        return config('queue.default') !== 'sync';
    }

    public function unavailableReason(): string
    {
        return $this->isAvailable() ? '' : 'Email needs a background queue, which is not set up here.';
    }
}
