<?php

namespace App\Notifications;

// An online customer has pressed "I've paid" on a UPI order. The money is not
// confirmed — the owner has to check the UPI app and reconcile.
class UpiPaymentReported extends OwnerNotification
{
    public function __construct(
        private readonly int $orderId,
        private readonly float $total,
    ) {}

    public function category(): NotificationCategory
    {
        return NotificationCategory::UpiPaymentReported;
    }

    public function title(): string
    {
        return 'UPI payment reported on order #'.$this->orderId;
    }

    public function body(): string
    {
        return 'The customer says they have paid ₹'.number_format($this->total, 2)
            .'. Check your UPI app and reconcile the order.';
    }

    public function url(): ?string
    {
        return route('filament.admin.resources.orders.view', ['record' => $this->orderId], false);
    }
}
