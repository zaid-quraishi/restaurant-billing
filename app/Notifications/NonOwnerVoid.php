<?php

namespace App\Notifications;

// An OPEN bill voided by someone other than the owner. Distinct from
// SettledBillVoided, which covers the paid case: no revenue was booked here, so
// this is lower-stakes — but it is still the shape of a bill quietly
// disappearing, and the owner should be able to see a pattern of it.
class NonOwnerVoid extends OwnerNotification
{
    public function __construct(
        private readonly int $orderId,
        private readonly ?string $voidedBy,
        private readonly ?string $reason,
    ) {}

    public function category(): NotificationCategory
    {
        return NotificationCategory::NonOwnerVoid;
    }

    public function title(): string
    {
        return 'Bill #'.$this->orderId.' voided by staff';
    }

    public function body(): string
    {
        return 'An open bill was voided'
            .($this->voidedBy ? ' by '.$this->voidedBy : '')
            .($this->reason ? '. Reason: '.$this->reason : '.');
    }

    public function url(): ?string
    {
        return route('filament.admin.resources.orders.view', ['record' => $this->orderId], false);
    }
}
