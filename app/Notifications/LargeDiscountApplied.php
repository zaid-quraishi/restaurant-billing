<?php

namespace App\Notifications;

// Setting::discount_alert_threshold decides how loud this is, never whether it is recorded:
// below it the alert goes to the in-app bell only. A threshold that could silence the record
// would let whoever sets it hide discounts from the other owners.
class LargeDiscountApplied extends OwnerNotification
{
    public function __construct(
        private readonly int $orderId,
        private readonly float $discount,
        private readonly ?string $appliedBy,
        private readonly bool $noCharge = false,
        private readonly bool $belowThreshold = false,
    ) {}

    public function via(object $notifiable): array
    {
        return $this->belowThreshold ? ['database'] : parent::via($notifiable);
    }

    public function category(): NotificationCategory
    {
        return NotificationCategory::LargeDiscount;
    }

    public function title(): string
    {
        return $this->noCharge
            ? 'No-charge bill #'.$this->orderId.' (₹'.number_format($this->discount, 2).' waived)'
            : '₹'.number_format($this->discount, 2).' discount on bill #'.$this->orderId;
    }

    public function body(): string
    {
        return ($this->noCharge ? 'A bill was settled as no charge' : 'A discount was applied')
            .($this->appliedBy ? ' by '.$this->appliedBy : '').'.';
    }

    public function url(): ?string
    {
        return route('filament.admin.resources.orders.view', ['record' => $this->orderId], false);
    }
}
