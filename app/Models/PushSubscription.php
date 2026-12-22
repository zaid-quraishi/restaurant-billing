<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PushSubscription extends Model
{
    protected $fillable = ['user_id', 'endpoint', 'endpoint_hash', 'p256dh', 'auth'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    // The browser push services: Chrome, Edge and Opera (FCM), Firefox, Safari and
    // Windows (WNS). The server POSTs to every stored endpoint on each
    // owner alert, so anything else would be a blind SSRF into the internal
    // network. Exact host or a true subdomain of one of these.
    private const PUSH_HOSTS = [
        'fcm.googleapis.com',
        'push.services.mozilla.com',
        'push.apple.com',
        'notify.windows.com',
    ];

    public static function isAllowedEndpoint(string $endpoint): bool
    {
        $parts = parse_url($endpoint);
        if (($parts['scheme'] ?? null) !== 'https' || isset($parts['port']) || isset($parts['user'])) {
            return false;
        }

        $host = strtolower($parts['host'] ?? '');
        foreach (self::PUSH_HOSTS as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.'.$allowed)) {
                return true;
            }
        }

        return false;
    }

    // Idempotent by device: re-subscribing the same browser refreshes keys in
    // place instead of stacking duplicate rows that would each get a push.
    public static function register(User $user, string $endpoint, string $p256dh, string $auth): self
    {
        return static::updateOrCreate(
            ['endpoint_hash' => hash('sha256', $endpoint)],
            ['user_id' => $user->getKey(), 'endpoint' => $endpoint, 'p256dh' => $p256dh, 'auth' => $auth],
        );
    }
}
