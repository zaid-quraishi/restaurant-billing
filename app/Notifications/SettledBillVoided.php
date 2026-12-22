<?php

namespace App\Notifications;

use App\Models\Order;

// Revenue that had already been booked has been reversed. Fired from
// OrderVoidService::void(), the single void path, so it covers the till API and
// the admin panel alike.
class SettledBillVoided extends OwnerNotification
{
    public function __construct(
        private readonly int $orderId,
        private readonly float $total,
        private readonly ?string $voidedBy,
        private readonly ?string $reason,
    ) {}

    public static function for(Order $order, ?string $voidedBy): self
    {
        return new self(
            (int) $order->getKey(),
            (float) $order->total,
            $voidedBy,
            $order->void_reason,
        );
    }

    public function category(): NotificationCategory
    {
        return NotificationCategory::SettledBillVoided;
    }

    public function title(): string
    {
        return 'Paid bill #'.$this->orderId.' was voided';
    }

    public function body(): string
    {
        $body = '₹'.number_format($this->total, 2).' of booked revenue was reversed';
        $body .= $this->voidedBy ? ' by '.$this->voidedBy : '';

        return $body.($this->reason ? '. Reason: '.$this->reason : '.');
    }

    public function url(): ?string
    {
        return route('filament.admin.resources.orders.view', ['record' => $this->orderId], false);
    }
}
