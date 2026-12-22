<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\Order;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;

    // No create action — orders are placed at the till, not in admin.
    protected function getHeaderActions(): array
    {
        return [
            Action::make('clearKitchen')
                ->label('Clear kitchen queue')
                ->icon('heroicon-o-check-circle')
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription('Mark every still-cooking order as ready, clearing the Kitchen (KDS) screen. Bills stay open for settling.')
                ->action(function () {
                    $n = Order::where('kitchen_status', 'pending')->update(['kitchen_status' => 'ready']);
                    Notification::make()->title("Cleared {$n} order(s) from the kitchen screen")->success()->send();
                }),
        ];
    }
}
