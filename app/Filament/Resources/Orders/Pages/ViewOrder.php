<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\Order;
use App\Services\OrderVoidService;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('void')
                ->label('Void order')
                ->icon(Heroicon::OutlinedNoSymbol)
                ->color('danger')
                ->visible(fn (): bool => $this->record->status !== 'void')
                ->requiresConfirmation()
                ->modalHeading('Void this order')
                ->modalDescription('This marks the order as void. It cannot be undone.')
                ->schema([
                    Textarea::make('reason')
                        ->label('Reason')
                        ->placeholder('Why is this order being voided?')
                        ->rows(2),
                ])
                // Goes through OrderVoidService (same path as the till's void()) instead
                // of a bare status flip: a paid order voided from here must restore its
                // decremented stock and reverse any loyalty points earned on that now-void
                // revenue, exactly like voiding it from the till does.
                ->action(function (array $data): void {
                    /** @var Order $record */
                    $record = $this->record;
                    try {
                        app(OrderVoidService::class)->void(
                            $record,
                            $data['reason'] ?? 'Voided from admin',
                            auth()->id(),
                            auth()->user()?->role === 'owner',
                        );
                    } catch (HttpException $e) {
                        Notification::make()->title('Could not void order')->body($e->getMessage())->danger()->send();
                    }
                }),
        ];
    }
}
