<?php

namespace App\Filament\Resources\Orders\Tables;

use App\Models\Order;
use App\Services\BillWriter;
use App\Services\OrderVoidService;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class OrdersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withCount('items')->with(['table', 'customer']))
            ->columns([
                TextColumn::make('id')
                    ->label('#')
                    ->sortable()
                    ->searchable(),
                TextColumn::make('created_at')
                    ->label('Time')
                    ->since()
                    ->dateTimeTooltip()
                    ->sortable(),
                TextColumn::make('type')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'dine_in' => 'Dine-in',
                        'takeaway' => 'Takeaway',
                        default => $state,
                    })
                    ->color(fn (string $state): string => $state === 'dine_in' ? 'info' : 'gray'),
                TextColumn::make('table.name')
                    ->label('Table / Customer')
                    ->state(fn (Model $record): string => $record->table?->name
                        ?? $record->customer?->name
                        ?? '—')
                    ->description(fn (Model $record): ?string => $record->table
                        ? $record->table->area
                        : $record->customer?->phone)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query
                        ->whereHas('customer', fn (Builder $q) => $q->where('name', 'like', "%{$search}%"))),
                TextColumn::make('items_count')
                    ->label('Items')
                    ->alignCenter()
                    ->badge()
                    ->color('gray'),
                TextColumn::make('total')
                    ->label('Total')
                    ->formatStateUsing(fn ($state): string => '₹'.number_format((float) $state, 2))
                    ->weight('bold')
                    ->sortable(),
                TextColumn::make('discount')
                    ->label('Discount')
                    // Display-layer cap, same as receipt.blade.php — never shrinks the
                    // stored value, only what's shown for a bill discounted past 100%.
                    ->formatStateUsing(function ($state, Model $record): ?string {
                        $shown = min((float) $state, (float) $record->subtotal);

                        return $shown > 0 ? '₹'.number_format($shown, 2) : null;
                    })
                    ->color('warning')
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'open' => 'warning',
                        'paid' => 'success',
                        'void' => 'danger',
                        default => 'gray',
                    })
                    ->sortable(),
                TextColumn::make('kitchen_status')
                    ->label('Kitchen')
                    ->badge()
                    ->color(fn (?string $state): string => $state === 'ready' ? 'success' : 'gray')
                    ->sortable(),
                TextColumn::make('channel')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => ucfirst($state ?? 'store'))
                    ->color(fn (?string $state): string => $state === 'online' ? 'info' : 'gray')
                    ->toggleable(),
                TextColumn::make('fulfillment_status')
                    ->label('Fulfilment')
                    ->badge()
                    ->placeholder('—')
                    ->formatStateUsing(fn (?string $state): ?string => $state ? ucfirst($state) : null)
                    ->color(fn (?string $state): string => match ($state) {
                        'delivered' => 'success',
                        'ready' => 'info',
                        'preparing' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('payment_state')
                    ->label('Payment')
                    ->badge()
                    ->state(fn (Model $record): string => match (true) {
                        $record->status === 'paid' => 'Paid',
                        $record->status === 'void' => '—',
                        // The customer tapped "I've paid" on the confirmation page but the
                        // owner hasn't confirmed via Mark paid yet — surface it distinctly
                        // from the plain "awaiting" state so it's easy to find and act on.
                        $record->channel === 'online' && $record->payment_mode === 'upi' && $record->payment_reported_at => 'Payment reported',
                        $record->channel === 'online' && $record->payment_mode === 'upi' => 'UPI · awaiting',
                        $record->channel === 'online' => 'On arrival',
                        $record->payment_mode !== null => strtoupper($record->payment_mode),
                        default => 'Unpaid',
                    })
                    ->color(fn (Model $record): string => match (true) {
                        $record->status === 'paid' => 'success',
                        $record->status === 'open' && $record->payment_mode === 'upi' && $record->payment_reported_at => 'danger',
                        $record->status === 'open' && $record->payment_mode === 'upi' => 'warning',
                        default => 'gray',
                    })
                    ->icon(fn (Model $record) => match (true) {
                        $record->status === 'paid' => Heroicon::OutlinedCheckCircle,
                        $record->status === 'open' && $record->payment_mode === 'upi' && $record->payment_reported_at => Heroicon::OutlinedExclamationCircle,
                        default => null,
                    }),
            ])
            ->defaultSort('created_at', 'desc')
            // Owner-only ways to get history OUT of the system. These build a URL
            // rather than streaming from a Livewire callback so print can open its
            // own tab; the route re-authorises with role:owner regardless.
            ->headerActions(self::exportHeaderActions())
            ->toolbarActions(self::exportBulkActions())
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        'open' => 'Open',
                        'paid' => 'Paid',
                        'void' => 'Void',
                    ]),
                SelectFilter::make('type')
                    ->options([
                        'dine_in' => 'Dine-in',
                        'takeaway' => 'Takeaway',
                    ]),
                SelectFilter::make('channel')
                    ->options([
                        'store' => 'In-store',
                        'online' => 'Online',
                    ]),
                Filter::make('awaiting_payment')
                    ->label('Awaiting payment')
                    ->query(fn (Builder $query): Builder => $query->where('channel', 'online')->where('status', 'open'))
                    ->toggle(),
                // The reconcile queue: the customer says they paid, owner hasn't confirmed.
                Filter::make('awaiting_confirmation')
                    ->label('Awaiting payment confirmation')
                    ->query(fn (Builder $query): Builder => $query->where('status', 'open')->where('payment_mode', 'upi')->whereNotNull('payment_reported_at'))
                    ->toggle(),
                SelectFilter::make('payment_mode')
                    ->label('Payment')
                    ->options([
                        'cash' => 'Cash',
                        'upi' => 'UPI',
                        'card' => 'Card',
                    ]),
                Filter::make('created_at')
                    ->schema([
                        // Explicitly "placed" — this filters created_at (when the
                        // bill was opened), while Reports/TodayStats reconcile on
                        // paid_at. Unlabeled, the owner reads it as "sales between"
                        // and the totals won't match the Reports page.
                        DatePicker::make('from')
                            ->label('Placed from'),
                        DatePicker::make('until')
                            ->label('Placed until'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '>=', $date))
                            ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '<=', $date));
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['from'] ?? null) {
                            $indicators[] = 'From '.Carbon::parse($data['from'])->toFormattedDateString();
                        }
                        if ($data['until'] ?? null) {
                            $indicators[] = 'Until '.Carbon::parse($data['until'])->toFormattedDateString();
                        }

                        return $indicators;
                    }),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('advance')
                    ->label(fn (Model $record): string => match ($record->fulfillment_status) {
                        null, 'pending' => 'Start preparing',
                        'preparing' => 'Mark ready',
                        'ready' => 'Mark delivered',
                        default => 'Done',
                    })
                    ->icon(Heroicon::OutlinedArrowRight)
                    ->color('primary')
                    ->visible(fn (Model $record): bool => $record->channel === 'online'
                        && $record->status !== 'void'
                        && $record->fulfillment_status !== 'delivered')
                    ->action(function (Model $record): void {
                        $next = match ($record->fulfillment_status) {
                            null, 'pending' => 'preparing',
                            'preparing' => 'ready',
                            'ready' => 'delivered',
                            default => $record->fulfillment_status,
                        };
                        // Only mark the kitchen done on ready/delivered — never push a
                        // finished ticket back onto the KDS. The KDS otherwise owns kitchen_status.
                        $record->update([
                            'fulfillment_status' => $next,
                            'kitchen_status' => in_array($next, ['ready', 'delivered']) ? 'ready' : $record->kitchen_status,
                        ]);
                    }),
                Action::make('markPaid')
                    ->label('Mark paid')
                    ->icon(Heroicon::OutlinedBanknotes)
                    ->color('success')
                    ->visible(fn (Model $record): bool => $record->channel === 'online' && $record->status === 'open')
                    ->requiresConfirmation()
                    ->modalDescription('Record this online order as paid so it counts in sales.')
                    // Re-read under a lock, so a bill voided meanwhile can never flip back to paid.
                    ->action(fn (Order $record) => DB::transaction(function () use ($record): void {
                        $open = Order::whereKey($record->getKey())->where('status', 'open')->lockForUpdate()->first();
                        if ($open) {
                            app(BillWriter::class)->markPaid($open, $open->payment_mode ?: 'cash');
                        }
                    })),
                Action::make('void')
                    ->label('Void')
                    ->icon(Heroicon::OutlinedNoSymbol)
                    ->color('danger')
                    ->visible(fn (Model $record): bool => $record->status !== 'void')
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
                    ->action(function (Model $record, array $data) {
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
            ]);
    }

    /**
     * Whole-history export. Deliberately NOT scoped to the table's active
     * filters: that filter keys on created_at (when a bill was opened) while
     * exports reconcile on paid_at, so a filter-inheriting export would quietly
     * disagree with the owner's sales reports. For a date range, Data & Printing
     * has explicit paid_at inputs; for specific bills, tick them and use the
     * bulk actions. Labels say "all" so the button cannot mislead.
     *
     * Owner only — the routes enforce it independently.
     */
    private static function exportHeaderActions(): array
    {
        return [
            Action::make('exportCsv')
                ->label('Export all (CSV)')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->visible(fn (): bool => auth()->user()?->role === 'owner')
                ->url(fn (): string => route('transactions.export', ['format' => 'csv']))
                ->openUrlInNewTab(),
            Action::make('printAll')
                ->label('Print all')
                ->icon(Heroicon::OutlinedPrinter)
                ->visible(fn (): bool => auth()->user()?->role === 'owner')
                ->url(fn (): string => route('transactions.print'))
                ->openUrlInNewTab(),
        ];
    }

    /** Same two exits, scoped to the rows the owner ticked. */
    private static function exportBulkActions(): array
    {
        $ids = fn (Collection $records): string => $records->pluck('id')->implode(',');

        return [
            BulkAction::make('exportSelectedCsv')
                ->label('Export selected (CSV)')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->visible(fn (): bool => auth()->user()?->role === 'owner')
                ->deselectRecordsAfterCompletion()
                ->action(fn (Collection $records) => redirect()->route('transactions.export', [
                    'format' => 'csv',
                    'ids' => $ids($records),
                ])),
            BulkAction::make('printSelected')
                ->label('Print selected')
                ->icon(Heroicon::OutlinedPrinter)
                ->visible(fn (): bool => auth()->user()?->role === 'owner')
                ->deselectRecordsAfterCompletion()
                // No paper param: the view composer resolves the shop's own
                // setting. Pinning 80mm here would re-clip every 58mm shop.
                ->action(fn (Collection $records) => redirect()->route('transactions.print', [
                    'ids' => $ids($records),
                ])),
        ];
    }
}
