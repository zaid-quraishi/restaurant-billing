<?php

namespace App\Notifications;

// orders:close-stale voided an in-store bill left open past the cut-off. Normal
// severity: the bill's stock is restored and no revenue was booked.
class StaleBillAutoVoided extends OwnerNotification
{
    public function __construct(
        private readonly int $orderId,
        private readonly int $hours,
    ) {}

    public function category(): NotificationCategory
    {
        return NotificationCategory::StaleBillAutoVoided;
    }

    public function title(): string
    {
        return 'Abandoned bill #'.$this->orderId.' was closed';
    }

    public function body(): string
    {
        return 'It had been open for more than '.$this->hours
            .' hours, so it was voided automatically and its stock returned.';
    }

    public function url(): ?string
    {
        return route('filament.admin.resources.orders.view', ['record' => $this->orderId], false);
    }
}
