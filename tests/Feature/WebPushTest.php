<?php

namespace Tests\Feature;

use App\Models\NotificationPreference;
use App\Models\PushSubscription;
use App\Models\User;
use App\Notifications\Channels\WebPushChannel;
use App\Notifications\Channels\WebPushDelivery;
use App\Notifications\NotificationCategory;
use App\Notifications\NotificationPolicy;
use App\Notifications\SettledBillVoided;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// The phone-push channel: registering devices, availability depending on VAPID keys, and
// mapping the stored preference to the delivery class.
class WebPushTest extends TestCase
{
    use RefreshDatabase;

    private function withVapid(): void
    {
        config(['webpush.public_key' => 'BFakePublicKeyForTests', 'webpush.private_key' => 'FakePrivateKeyForTests']);
    }

    // --- availability gate ---------------------------------------------------

    public function test_channel_is_unavailable_without_vapid_keys(): void
    {
        config(['webpush.public_key' => null, 'webpush.private_key' => null]);

        $channel = new WebPushChannel;
        $this->assertFalse($channel->isAvailable());
        $this->assertNotSame('', $channel->unavailableReason());

        $this->withVapid();
        $this->assertTrue($channel->isAvailable());
    }

    public function test_policy_never_offers_webpush_without_keys(): void
    {
        config(['webpush.public_key' => null, 'webpush.private_key' => null]);

        $owner = User::factory()->create(['role' => 'owner']);
        NotificationPreference::create([
            'user_id' => $owner->id,
            'category' => NotificationCategory::LowStock->value,
            'channel' => 'webpush',
            'enabled' => true,
        ]);

        $this->assertNotContains('webpush', NotificationPolicy::channelsFor($owner, NotificationCategory::LowStock), 'no push without keys');
    }

    // --- via() mapping -------------------------------------------------------

    public function test_enabled_webpush_preference_maps_to_the_delivery_class(): void
    {
        $this->withVapid();

        $owner = User::factory()->create(['role' => 'owner']);
        NotificationPreference::create([
            'user_id' => $owner->id,
            'category' => NotificationCategory::SettledBillVoided->value,
            'channel' => 'webpush',
            'enabled' => true,
        ]);

        $via = (new SettledBillVoided(1, 100.0, null, null))->via($owner);

        $this->assertContains('database', $via, 'the bell is always there for critical');
        $this->assertContains(WebPushDelivery::class, $via, 'the stored webpush preference resolves to the delivery class');
    }

    // --- subscription lifecycle over HTTP ------------------------------------

    public function test_owner_can_subscribe_idempotently_and_unsubscribe(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner);

        $payload = [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/abc123',
            'keys' => ['p256dh' => 'p256dh-key', 'auth' => 'auth-key'],
        ];

        $this->postJson('/api/push/subscribe', $payload)->assertOk();
        // Same device re-subscribing (browser refreshed its registration) must
        // refresh the row, not add a second device.
        $this->postJson('/api/push/subscribe', $payload)->assertOk();

        $this->assertSame(1, PushSubscription::where('user_id', $owner->id)->count(), 'subscription idempotent per endpoint');

        $this->deleteJson('/api/push/subscribe', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc123'])->assertOk();
        $this->assertSame(0, PushSubscription::count());
    }

    public function test_staff_cannot_register_a_push_device(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($cashier);

        // Pushes carry money alerts — a staff device must never become a recipient.
        // EnsureRole's convention is a redirect to the user's home, not a 403;
        // what matters is that no subscription row ever exists.
        $this->postJson('/api/push/subscribe', [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/staff',
            'keys' => ['p256dh' => 'x', 'auth' => 'y'],
        ])->assertRedirect();

        $this->assertSame(0, PushSubscription::count(), 'staff cannot register push');
    }

    public function test_unsubscribe_only_touches_the_callers_own_device(): void
    {
        [$ownerA, $ownerB] = [
            User::factory()->create(['role' => 'owner']),
            User::factory()->create(['role' => 'owner']),
        ];

        PushSubscription::register($ownerA, 'https://fcm.googleapis.com/fcm/send/shared', 'k', 'a');

        // Owner B tries to delete owner A's endpoint — must be a no-op.
        $this->actingAs($ownerB);
        $this->deleteJson('/api/push/subscribe', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/shared'])->assertOk();

        $this->assertSame(1, PushSubscription::count(), 'unsubscribe scoped to caller');
    }

    // --- the server POSTs to every stored endpoint, so it must be a real push service

    public function test_subscribe_rejects_endpoints_that_are_not_known_push_services(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner);

        foreach ([
            'http://fcm.googleapis.com/fcm/send/x',          // plain http
            'http://10.0.0.5:6379/x',                         // internal host
            'https://169.254.169.254/latest/meta-data',       // metadata service
            'https://evil.example/push',                      // arbitrary host
            'https://fcm.googleapis.com.evil.example/x',      // suffix trick
            'https://notfcm.googleapis.com/x',                // lookalike subdomain
        ] as $endpoint) {
            $this->postJson('/api/push/subscribe', [
                'endpoint' => $endpoint,
                'keys' => ['p256dh' => 'k', 'auth' => 'a'],
            ])->assertStatus(422);
        }

        $this->assertSame(0, PushSubscription::count(), 'only push services stored');
    }

    public function test_subscribe_accepts_the_browser_push_services(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner);

        foreach ([
            'https://fcm.googleapis.com/fcm/send/abc',
            'https://updates.push.services.mozilla.com/wpush/v2/abc',
            'https://web.push.apple.com/abc',
            'https://wns2-par02p.notify.windows.com/w/?token=abc',
        ] as $endpoint) {
            $this->postJson('/api/push/subscribe', [
                'endpoint' => $endpoint,
                'keys' => ['p256dh' => 'k', 'auth' => 'a'],
            ])->assertOk();
        }

        $this->assertSame(4, PushSubscription::count());
    }

    public function test_delivery_drops_stored_non_push_endpoints_without_calling_them(): void
    {
        $this->withVapid();

        $owner = User::factory()->create(['role' => 'owner']);
        // A row that did not come through the subscribe endpoint.
        PushSubscription::register($owner, 'http://10.0.0.5:8080/internal', 'k', 'a');

        (new WebPushDelivery)->send($owner, new SettledBillVoided(1, 100.0, 'x', null));

        $this->assertSame(0, PushSubscription::count(), 'ssrf rows pruned');
    }
}
