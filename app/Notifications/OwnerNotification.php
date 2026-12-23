<?php

namespace App\Notifications;

use App\Models\User;
use Filament\Actions\Action;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// Base for everything an owner gets told. Subclasses supply the category and the
// human-facing payload; channel selection is entirely the policy's job, so no
// subclass can accidentally opt itself out of a critical alert.
//
// ShouldQueue keeps the mail channel off the request thread: a cashier settling a
// bill must never wait on SMTP. With QUEUE_CONNECTION=sync Laravel would run it
// inline, which is why MailChannel reports itself unavailable there.
abstract class OwnerNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Pre-loaded preference map, injected by OwnerNotifier so notifying several
     * owners does not re-query preferences per owner per channel.
     *
     * @var array<string, bool>|null
     */
    public ?array $preferences = null;

    // The bell is pinned to 'sync': it is a local insert with no network call, and
    // a critical money alert must land there even if the queue worker is down or
    // backed up. Mail rides the real queue so SMTP never runs
    // inside the request a cashier is waiting on.
    /** @return array<string, string|null> */
    public function viaConnections(): array
    {
        return [
            'database' => 'sync',
            'mail' => config('queue.default'),
            // Push = one HTTP round trip per registered device — worker's job,
            // same reasoning as mail.
            Channels\WebPushDelivery::class => config('queue.default'),
        ];
    }

    abstract public function category(): NotificationCategory;

    abstract public function title(): string;

    abstract public function body(): string;

    /** Where the bell should take the owner. Null when there is nothing to open. */
    public function url(): ?string
    {
        return null;
    }

    /**
     * @param  User  $notifiable  (untyped in the signature to match the parent)
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        // The policy speaks in stable channel KEYS; Laravel's channel manager
        // knows 'database'/'mail' natively but resolves custom channels by class
        // name — map here so the policy (and the stored preferences) never have
        // to know a delivery class exists.
        return array_map(
            fn (string $key): string => $key === 'webpush' ? Channels\WebPushDelivery::class : $key,
            NotificationPolicy::channelsFor($notifiable, $this->category(), $this->preferences),
        );
    }

    // Deliberately plain: an owner reads this on a phone, mid-service. Subject
    // carries the whole message where it can, so the alert is legible from the
    // notification shade without opening anything.
    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject($this->title())
            ->greeting($this->category()->isCritical() ? 'Heads up' : 'For your records')
            ->line($this->body());

        if ($url = $this->url()) {
            $mail->action('Open in your dashboard', url($url));
        }

        return $mail;
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'category' => $this->category()->value,
            'critical' => $this->category()->isCritical(),
            'title' => $this->title(),
            'body' => $this->body(),
            'url' => $this->url(),
            // Filament's bell lists only rows marked as its own, and reads the keys below.
            'format' => 'filament',
            'duration' => 'persistent',
            'actions' => $this->url() ? [Action::make('open')->label('Open')->url($this->url())->toArray()] : [],
            'icon' => $this->category()->isCritical() ? 'heroicon-o-exclamation-triangle' : 'heroicon-o-bell',
            'color' => $this->category()->isCritical() ? 'danger' : 'info',
        ];
    }
}
