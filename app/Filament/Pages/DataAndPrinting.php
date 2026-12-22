<?php

namespace App\Filament\Pages;

use App\Models\Setting;
use App\Support\PaperSize;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/** Paper size for printed documents, and export of the transaction history. */
class DataAndPrinting extends Page
{
    protected string $view = 'filament.pages.data-and-printing';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPrinter;

    protected static ?string $navigationLabel = 'Data & Printing';

    protected static ?string $title = 'Data & Printing';

    public string $paperSize = '';

    /** Date-range export. Empty means "everything". */
    public ?string $from = null;

    public ?string $to = null;

    /** Only the owner sees or reaches this page; the export routes re-check independently. */
    public static function canAccess(): bool
    {
        return auth()->user()?->role === 'owner';
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->paperSize = (Setting::current()->paper_size ?? PaperSize::Thermal80)->value;
    }

    /** @return array<string, string> */
    public function paperOptions(): array
    {
        return PaperSize::options();
    }

    /**
     * Query params for the export/print routes, carrying the chosen range.
     *
     * Deliberately NOT the Orders table's own filter state: that filter keys on
     * created_at (when a bill was opened) while exports and reports reconcile on
     * paid_at, so inheriting it would produce a file that disagrees with the
     * owner's own sales figures.
     */
    public function rangeParams(array $extra = []): array
    {
        return array_filter([
            'from' => $this->validDate($this->from),
            'to' => $this->validDate($this->to),
            ...$extra,
        ]);
    }

    private function validDate(?string $value): ?string
    {
        return $value !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->validate([
            'paperSize' => ['required', 'string', 'in:'.implode(',', array_keys(PaperSize::options()))],
        ]);

        Setting::current()->update(['paper_size' => $this->paperSize]);

        Notification::make()
            ->title('Printing settings saved')
            ->body('Receipts and kitchen tickets will print at '.PaperSize::from($this->paperSize)->label().'.')
            ->success()
            ->send();
    }
}
