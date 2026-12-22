<?php

namespace App\Notifications\Channels;

// The in-app bell. Always available: it is a database row written inside the same request, with no network call and no infrastructure
// behind it. That is exactly why it is the channel critical alerts are pinned to.
class DatabaseChannel implements Channel
{
    public function key(): string
    {
        return 'database';
    }

    public function label(): string
    {
        return 'In-app';
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function unavailableReason(): string
    {
        return '';
    }
}
