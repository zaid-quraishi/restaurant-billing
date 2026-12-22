<?php

namespace App\Notifications\Channels;

use App\Models\PushSubscription;
use App\Notifications\OwnerNotification;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/**
 * The sending half of the push channel: fans an OwnerNotification out to every
 * push subscription the owner has registered, via the Web Push protocol
 * (minishlink/web-push — VAPID ES256 + RFC 8291 payload encryption).
 *
 * Runs on the queue worker (OwnerNotification::viaConnections routes this
 * channel through the database queue), so the push services' HTTP round trips
 * never happen inside a request.
 *
 * Expired/revoked subscriptions (404/410 from the push service — the user
 * cleared site data, uninstalled the PWA, or the browser rotated the endpoint)
 * are pruned inline: they are permanent failures, and keeping them means every
 * future notification pays a doomed HTTP call per dead device.
 */
class WebPushDelivery
{
    public function send(object $notifiable, OwnerNotification $notification): void
    {
        // Checked again at send time: a row that did not come through the subscribe
        // endpoint's allowlist is dropped, never called.
        [$subscriptions, $disallowed] = PushSubscription::where('user_id', $notifiable->getKey())->get()
            ->partition(fn (PushSubscription $s) => PushSubscription::isAllowedEndpoint($s->endpoint));
        if ($disallowed->isNotEmpty()) {
            PushSubscription::whereKey($disallowed->modelKeys())->delete();
        }

        if ($subscriptions->isEmpty()) {
            return;
        }

        $payload = json_encode([
            'title' => $notification->title(),
            'body' => $notification->body(),
            'url' => $notification->url() ?? '/admin',
            'critical' => $notification->category()->isCritical(),
            // Collapse key: a re-send of the same category+context replaces the
            // previous shade entry instead of stacking duplicates.
            'tag' => $notification->category()->value,
        ]);

        $push = new WebPush([
            'VAPID' => [
                'subject' => (string) config('webpush.subject'),
                'publicKey' => (string) config('webpush.public_key'),
                'privateKey' => (string) config('webpush.private_key'),
            ],
        ]);

        foreach ($subscriptions as $subscription) {
            try {
                $push->queueNotification(Subscription::create([
                    'endpoint' => $subscription->endpoint,
                    'keys' => ['p256dh' => $subscription->p256dh, 'auth' => $subscription->auth],
                ]), $payload);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        try {
            foreach ($push->flush() as $report) {
                if ($report->isSubscriptionExpired()) {
                    PushSubscription::where('endpoint_hash', hash('sha256', $report->getEndpoint()))->delete();
                } elseif (! $report->isSuccess()) {
                    report(new \RuntimeException('Web push failed: '.$report->getReason()));
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
