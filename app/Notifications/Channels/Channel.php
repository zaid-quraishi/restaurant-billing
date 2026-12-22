<?php

namespace App\Notifications\Channels;

// One contract so that adding WhatsApp, SMS or push later is a new class plus a
// toggle — no event class, hook point or controller changes.
//
// isAvailable() is the important half. A channel that needs infrastructure the
// deployment does not have (mail without a queue worker, push without VAPID
// keys) reports false, and the preferences page renders it disabled with the
// reason instead of hiding it. That is what stops an owner enabling a channel
// which would then send inside a request a cashier is waiting on.
interface Channel
{
    /** Laravel notification channel name, as returned from a notification's via(). */
    public function key(): string;

    public function label(): string;

    public function isAvailable(): bool;

    /** Why it is unavailable, shown to the owner. Empty when available. */
    public function unavailableReason(): string;
}
