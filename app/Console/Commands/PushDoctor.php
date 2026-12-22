<?php

namespace App\Console\Commands;

use App\Notifications\Channels\WebPushChannel;
use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;

// Health check for the web-push channel: are VAPID keys present, and can this
// machine's OpenSSL actually sign with them? A key that cannot sign would otherwise
// only show up as failed queue jobs.
class PushDoctor extends Command
{
    protected $signature = 'push:doctor';

    protected $description = 'Verify web-push availability and that the configured VAPID keys can sign';

    public function handle(): int
    {
        $channel = new WebPushChannel;
        $this->line('channel available: '.($channel->isAvailable() ? 'yes' : 'NO — '.$channel->unavailableReason()));

        if (! $channel->isAvailable()) {
            return self::FAILURE;
        }

        try {
            // validate() base64url-decodes the keys; getVapidHeaders() wants the raw bytes.
            $vapid = VAPID::validate([
                'subject' => (string) config('webpush.subject'),
                'publicKey' => (string) config('webpush.public_key'),
                'privateKey' => (string) config('webpush.private_key'),
            ]);

            $headers = VAPID::getVapidHeaders(
                'https://fcm.googleapis.com',
                (string) config('webpush.subject'),
                $vapid['publicKey'],
                $vapid['privateKey'],
                'aes128gcm',
            );

            $ok = str_starts_with($headers['Authorization'] ?? '', 'vapid t=');
            $this->line('vapid signing: '.($ok ? 'OK' : 'UNEXPECTED SHAPE '.json_encode(array_keys($headers))));

            return $ok ? self::SUCCESS : self::FAILURE;
        } catch (\Throwable $e) {
            $this->error('vapid signing FAILED: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
