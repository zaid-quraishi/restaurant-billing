<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Ingredient;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Notifications\NonOwnerVoid;
use App\Notifications\SettledBillVoided;
use Illuminate\Support\Facades\DB;

// Voids a bill: gives its stock back, takes back the loyalty points it earned and flips the
// status, together or not at all. The till, the panel and the clean-up command all void
// through here. Merging is the one exception: the lines move to another bill, so there is
// nothing to give back.
class OrderVoidService
{
    // Cleared by withoutNotifications() for the stale-order cron, which raises its
    // own StaleBillAutoVoided rather than the manual-void alerts.
    private bool $notify = true;

    public function __construct(private readonly OwnerNotifier $notifier) {}

    /**
     * Gives back exactly what these lines took, from the usage stored when they were sent.
     *
     * @param  iterable<OrderItem>  $lines
     */
    public function restoreStock(iterable $lines): void
    {
        $back = [];
        foreach ($lines as $line) {
            foreach ($line->stock_usage ?? [] as $id => $perUnit) {
                $back[$id] = ($back[$id] ?? 0) + (float) $perUnit * (int) $line->qty;
            }
        }

        ksort($back); // same lock order as BillWriter::takeFromStock()
        foreach ($back as $id => $qty) {
            Ingredient::whereKey($id)->increment('stock', $qty);
        }
    }

    private function reverseLoyalty(Order $order): void
    {
        if ($order->customer_id && $order->points_awarded > 0) {
            Customer::whereKey($order->customer_id)->update([
                'loyalty_points' => DB::raw('greatest(0, loyalty_points - '.(int) $order->points_awarded.')'),
            ]);
        }
    }

    // Locks the row, re-asserts the owner-only-for-paid rule against the row's
    // REAL (post-lock) status, restores stock, reverses loyalty, and flips the
    // order to void — exactly once, no matter which caller (API, admin panel)
    // raced another mutation against the same order.
    public function void(Order $order, ?string $reason, ?int $voidedBy, bool $actingAsOwner): Order
    {
        // Captured inside the transaction, notified after it commits — see below.
        $wasPaid = false;

        $voided = DB::transaction(function () use ($order, $reason, $voidedBy, $actingAsOwner, &$wasPaid) {
            $locked = Order::whereKey($order->getKey())->where('status', '!=', 'void')->lockForUpdate()->first();
            abort_if($locked === null, 422, 'Already void.');
            abort_if($locked->status === 'paid' && ! $actingAsOwner, 403, 'Only the owner can void a settled bill.');

            // The post-lock status is the real one; a bill settled between the
            // caller's read and this lock counts as paid.
            $wasPaid = $locked->status === 'paid';

            $this->restoreStock($locked->items);
            $this->reverseLoyalty($locked);

            $locked->update([
                'status' => 'void',
                'void_reason' => $reason,
                'void_by' => $voidedBy,
                'voided_at' => now(),
                'points_awarded' => 0,
            ]);

            return $locked;
        });

        // AFTER commit, never inside: a notification about a void that then rolled
        // back would be a lie, and OwnerNotifier must not be able to abort work
        // that has already restored stock and reversed loyalty.
        $this->notifyVoid($voided, $wasPaid, $voidedBy);

        return $voided;
    }

    // Suppresses owner notifications for this call — used by the stale-order cron,
    // which raises its own StaleBillAutoVoided instead of the manual-void alerts.
    public function withoutNotifications(): self
    {
        $clone = clone $this;
        $clone->notify = false;

        return $clone;
    }

    private function notifyVoid(Order $voided, bool $wasPaid, ?int $voidedBy): void
    {
        if (! $this->notify) {
            return;
        }

        $actor = $voidedBy ? User::find($voidedBy) : null;
        $actorName = $actor?->name;

        // A settled bill reverses booked revenue — that is the critical case, and
        // it stands on its own. An open bill voided by a non-owner is the weaker
        // signal, so it only fires when the paid alert did not.
        if ($wasPaid) {
            $this->notifier->notifyOwners(SettledBillVoided::for($voided, $actorName));

            return;
        }

        if ($actor && $actor->role !== 'owner') {
            $this->notifier->notifyOwners(new NonOwnerVoid(
                (int) $voided->getKey(),
                $actorName,
                $voided->void_reason,
            ));
        }
    }
}
