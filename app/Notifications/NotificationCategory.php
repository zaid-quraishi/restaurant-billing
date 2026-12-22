<?php

namespace App\Notifications;

// The catalogue of things an owner can be told about, and — crucially — which of
// them are money reversals.
//
// The critical tier exists for a threat-model reason, not a UX one: a settled
// bill being voided or an oversized discount are exactly the events an insider
// would want silenced, and the person operating the admin panel is not always
// the owner. Critical categories therefore always deliver in-app (see
// NotificationPolicy); preferences may only ADD channels to them.
enum NotificationCategory: string
{
    // --- critical: revenue already booked is being reversed or discounted ---
    case SettledBillVoided = 'settled_bill_voided';
    case LargeDiscount = 'large_discount';
    case NonOwnerVoid = 'non_owner_void';

    // --- normal: operational, fully togglable ---
    case UpiPaymentReported = 'upi_payment_reported';
    case LowStock = 'low_stock';
    case StaleBillAutoVoided = 'stale_bill_auto_voided';

    public function isCritical(): bool
    {
        return in_array($this, [
            self::SettledBillVoided,
            self::LargeDiscount,
            self::NonOwnerVoid,
        ], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::SettledBillVoided => 'Settled bill voided',
            self::LargeDiscount => 'Discount applied',
            self::NonOwnerVoid => 'Bill or items voided by staff',
            self::UpiPaymentReported => 'Online UPI payment reported',
            self::LowStock => 'Ingredient low on stock',
            self::StaleBillAutoVoided => 'Abandoned bill auto-voided',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::SettledBillVoided => 'A bill that had already been paid was voided, reversing booked revenue.',
            self::LargeDiscount => 'A discount was applied to a bill. Below your threshold it is only recorded in-app.',
            self::NonOwnerVoid => 'A member of staff other than you voided a bill, or removed items already sent to the kitchen.',
            self::UpiPaymentReported => 'An online customer says they have paid by UPI and is waiting to be reconciled.',
            self::LowStock => 'An ingredient has dropped to or below its low-stock threshold.',
            self::StaleBillAutoVoided => 'A table left open past the cut-off was voided automatically.',
        };
    }

    /** @return array<int, self> */
    public static function critical(): array
    {
        return array_values(array_filter(self::cases(), fn (self $c): bool => $c->isCritical()));
    }

    /** @return array<int, self> */
    public static function normal(): array
    {
        return array_values(array_filter(self::cases(), fn (self $c): bool => ! $c->isCritical()));
    }
}
