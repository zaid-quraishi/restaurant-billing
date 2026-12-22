<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Order;
use App\Notifications\StaleBillAutoVoided;
use App\Services\OrderVoidService;
use App\Services\OwnerNotifier;
use Illuminate\Console\Command;

/**
 * Voids in-store bills left open for N hours. A dine-in table that is never cashed
 * out would otherwise stay open forever and absorb every later round fired on it.
 *
 * Store channel only: an online pre-order can legitimately stay open past the window.
 *
 * Goes through OrderVoidService because a stale tab is not stock-neutral: stock is
 * decremented when a round fires, whether or not the bill is ever paid.
 */
class CloseStaleOrders extends Command
{
    protected $signature = 'orders:close-stale {--hours=12}';

    protected $description = 'Void in-store open bills older than N hours (default 12)';

    public function handle(OrderVoidService $voidService, OwnerNotifier $notifier): int
    {
        $hours = (int) $this->option('hours');
        $voided = 0;

        $stale = Order::where('status', 'open')
            ->where('channel', 'store')
            ->where('created_at', '<', now()->subHours($hours))
            ->get();

        foreach ($stale as $order) {
            try {
                // actingAsOwner is false on purpose. void() re-reads the row under its
                // lock, so a bill settled since the query above comes back as paid;
                // false makes that case abort and land in the catch below instead of
                // voiding a bill that was just paid.
                // withoutNotifications(): this is not a manual void, so it raises its
                // own, quieter alert.
                $voidService->withoutNotifications()
                    ->void($order, "auto: stale open bill (>{$hours}h)", null, false);
                $voided++;

                $notifier->notifyOwners(new StaleBillAutoVoided((int) $order->getKey(), $hours));
            } catch (\Throwable $e) {
                $this->warn("Skipped order #{$order->id}: {$e->getMessage()}");
            }
        }

        $this->info("Voided {$voided} stale open bill(s).");

        return self::SUCCESS;
    }
}
