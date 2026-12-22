<?php

namespace App\Notifications;

use App\Models\Ingredient;

// Fires on the CROSSING of low_stock_threshold, not on being below it — see the
// caller in OrderController::addLines(). Notifying whenever stock <= threshold
// would alert on every subsequent order for the rest of service once an
// ingredient runs down, which is the difference between one useful alert and
// unusable noise.
class LowStockReached extends OwnerNotification
{
    public function __construct(
        private readonly int $ingredientId,
        private readonly string $name,
        private readonly float $remaining,
        private readonly string $unit,
    ) {}

    public static function for(Ingredient $ingredient): self
    {
        return new self(
            (int) $ingredient->getKey(),
            (string) $ingredient->name,
            (float) $ingredient->stock,
            (string) $ingredient->unit,
        );
    }

    public function category(): NotificationCategory
    {
        return NotificationCategory::LowStock;
    }

    public function title(): string
    {
        return $this->name.' is low on stock';
    }

    public function body(): string
    {
        return 'Only '.rtrim(rtrim(number_format($this->remaining, 3), '0'), '.')
            .' '.$this->unit.' left. Restock before it runs out.';
    }

    public function url(): ?string
    {
        return route('filament.admin.resources.ingredients.edit', ['record' => $this->ingredientId], false);
    }
}
