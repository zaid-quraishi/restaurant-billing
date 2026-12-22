<?php

namespace App\Notifications;

// Staff took items off an open bill after they were sent to the kitchen. Same category as
// voiding the whole bill: either way, food that was made is no longer being paid for.
class ItemsRemoved extends OwnerNotification
{
    public function __construct(
        private readonly int $orderId,
        private readonly string $what,
        private readonly float $value,
        private readonly string $removedBy,
    ) {}

    public function category(): NotificationCategory
    {
        return NotificationCategory::NonOwnerVoid;
    }

    public function title(): string
    {
        return '₹'.number_format($this->value, 2).' removed from bill #'.$this->orderId;
    }

    public function body(): string
    {
        return $this->what.' was removed by '.$this->removedBy.'.';
    }

    public function url(): ?string
    {
        return route('filament.admin.resources.orders.view', ['record' => $this->orderId], false);
    }
}
