<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;

// One summary instead of N separate emails, for the categories an owner has
// marked as digested. Only ever carries `normal` events — critical alerts are
// excluded upstream by NotificationPolicy::isDigested().
class NotificationDigest extends Mailable implements ShouldQueue
{
    use Queueable;

    /** @param  Collection<int, object>  $notifications */
    public function __construct(
        public readonly string $restaurant,
        public readonly Collection $notifications,
    ) {}

    public function envelope(): Envelope
    {
        $count = $this->notifications->count();

        return new Envelope(
            subject: $this->restaurant.': '.$count.' '.($count === 1 ? 'update' : 'updates').' from the last day',
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.notification-digest');
    }
}
