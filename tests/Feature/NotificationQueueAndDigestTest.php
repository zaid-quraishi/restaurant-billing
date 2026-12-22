<?php

namespace Tests\Feature;

use App\Mail\NotificationDigest;
use App\Models\NotificationPreference;
use App\Models\Order;
use App\Models\User;
use App\Notifications\Channels\MailChannel;
use App\Notifications\LowStockReached;
use App\Notifications\NotificationCategory;
use App\Notifications\NotificationPolicy;
use App\Notifications\SettledBillVoided;
use App\Services\OrderVoidService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

// Outbound channels need a queue, the in-app bell never waits for one, and digests hold back
// only the categories an owner chose.
class NotificationQueueAndDigestTest extends TestCase
{
    use RefreshDatabase;

    private function makePaidOrder(): Order
    {
        return Order::create([
            'uuid' => (string) Str::uuid(), 'type' => 'dine_in', 'channel' => 'store',
            'status' => 'paid', 'payment_mode' => 'cash', 'paid_at' => now(),
            'subtotal' => 100, 'tax' => 5, 'total' => 105,
        ]);
    }

    // --- the gate ------------------------------------------------------------

    public function test_mail_channel_is_unavailable_while_the_queue_is_synchronous(): void
    {
        config(['queue.default' => 'sync']);

        $channel = new MailChannel;
        $this->assertFalse($channel->isAvailable(), 'sending mail inline would block the cashier settling a bill');
        $this->assertNotSame('', $channel->unavailableReason());

        config(['queue.default' => 'database']);
        $this->assertTrue($channel->isAvailable());
    }

    // Even an owner who has explicitly enabled mail gets no mail delivery while
    // the queue is synchronous — the gate is the channel, not the preference.
    public function test_enabled_mail_preference_is_ignored_while_the_queue_is_synchronous(): void
    {
        config(['queue.default' => 'sync']);

        $owner = User::factory()->create(['role' => 'owner']);
        NotificationPreference::create([
            'user_id' => $owner->id,
            'category' => NotificationCategory::LowStock->value,
            'channel' => 'mail',
            'enabled' => true,
        ]);

        $channels = NotificationPolicy::channelsFor($owner, NotificationCategory::LowStock);

        $this->assertContains('database', $channels);
        $this->assertNotContains('mail', $channels, 'no outbound without a queue');
    }

    // --- queueing

    public function test_mail_is_queued_and_not_sent_inline(): void
    {
        config(['queue.default' => 'database']);

        $owner = User::factory()->create(['role' => 'owner', 'email' => 'q@example.test']);
        NotificationPreference::create([
            'user_id' => $owner->id,
            'category' => NotificationCategory::LowStock->value,
            'channel' => 'mail',
            'enabled' => true,
        ]);

        $owner->notify(new LowStockReached(1, 'Cheese', 2.0, 'kg'));

        $job = DB::table('jobs')->first();
        $this->assertNotNull($job, 'the mail channel should have been queued, not sent inline');
    }

    // The bell must not depend on a worker: a critical alert has to land even if
    // the queue is down or backed up.
    public function test_the_in_app_bell_is_written_inline_even_with_a_queue_configured(): void
    {
        config(['queue.default' => 'database']);

        $order = $this->makePaidOrder();
        $owner = User::factory()->create(['role' => 'owner']);

        app(OrderVoidService::class)->void($order, 'inline', $owner->id, true);

        // No worker has run, yet the notification is already readable.
        $this->assertCount(1, $owner->notifications()->get(), 'bell never waits on a worker');
    }

    // --- digest --------------------------------------------------------------

    public function test_digest_summarises_normal_events_and_sends_nothing_when_empty(): void
    {
        config(['queue.default' => 'database']);
        Mail::fake();

        $owner = User::factory()->create(['role' => 'owner', 'email' => 'owner@example.test']);

        NotificationPreference::create([
            'user_id' => $owner->id,
            'category' => NotificationCategory::LowStock->value,
            'channel' => 'mail',
            'enabled' => true,
            'digest' => true,
        ]);

        // Nothing has happened yet — an empty window must not send an empty email.
        Artisan::call('notifications:digest');
        Mail::assertNothingQueued();

        // One digested event lands in the bell.
        $owner->notify(new LowStockReached(1, 'Cheese', 2.0, 'kg'));

        Artisan::call('notifications:digest');
        Mail::assertQueued(NotificationDigest::class, fn ($mail) => $mail->hasTo('owner@example.test'));
    }

    public function test_a_critical_category_is_never_held_for_a_digest(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);

        // Even explicitly marked for digest, a money reversal must go out now.
        NotificationPreference::create([
            'user_id' => $owner->id,
            'category' => NotificationCategory::SettledBillVoided->value,
            'channel' => 'mail',
            'enabled' => true,
            'digest' => true,
        ]);

        $this->assertFalse(
            NotificationPolicy::isDigested($owner, NotificationCategory::SettledBillVoided, 'mail'),
            'critical never digested'
        );
        $this->assertTrue(
            NotificationPolicy::isDigested($owner, NotificationCategory::LowStock, 'mail') === false,
            'low stock has no digest row here, so it is not digested'
        );
    }

    public function test_a_digested_category_skips_immediate_mail_but_still_hits_the_bell(): void
    {
        config(['queue.default' => 'database']);

        $owner = User::factory()->create(['role' => 'owner']);

        NotificationPreference::create([
            'user_id' => $owner->id,
            'category' => NotificationCategory::LowStock->value,
            'channel' => 'mail',
            'enabled' => true,
            'digest' => true,
        ]);

        $channels = NotificationPolicy::channelsFor($owner, NotificationCategory::LowStock);

        $this->assertContains('database', $channels, 'the bell still records it as it happens');
        $this->assertNotContains('mail', $channels, 'digested categories skip immediate mail');
    }

    public function test_settled_void_remains_critical_with_the_queue_enabled(): void
    {
        config(['queue.default' => 'database']);

        $this->assertTrue((new SettledBillVoided(1, 1.0, null, null))->category()->isCritical());
    }
}
