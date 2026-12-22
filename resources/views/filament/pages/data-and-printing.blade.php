<x-filament-panels::page>
    <form wire:submit="save" class="max-w-3xl space-y-8">

        <x-filament::section>
            <x-slot name="heading">Receipt &amp; ticket paper</x-slot>
            <x-slot name="description">
                Pick the roll your printer actually takes. Choosing the wrong width is why
                the right-hand edge of a bill gets cut off.
            </x-slot>

            <div class="space-y-3">
                @foreach ($this->paperOptions() as $value => $label)
                    <label class="flex cursor-pointer items-start gap-3 rounded-xl border p-4 transition
                                  {{ $paperSize === $value ? 'border-amber-500 bg-amber-50 dark:bg-amber-500/10' : 'border-gray-200 hover:border-amber-300 dark:border-gray-700' }}">
                        <input type="radio" wire:model.live="paperSize" value="{{ $value }}"
                               class="mt-1 text-amber-500 focus:ring-amber-500">
                        <span>
                            <span class="block text-sm font-medium">{{ $label }}</span>
                            <span class="block text-xs text-gray-500">
                                @switch($value)
                                    @case('thermal58')
                                        Small handheld and counter-top printers. Prints ~48mm wide.
                                        @break
                                    @case('thermal80')
                                        The most common counter printer. Prints ~72mm wide.
                                        @break
                                    @default
                                        Ordinary office paper, for filing or emailing a report.
                                @endswitch
                            </span>
                        </span>
                    </label>
                @endforeach
            </div>

            <p class="mt-4 text-xs text-gray-500">
                This is your shop's default. You can still pick a different size for a single
                printout without changing it here.
            </p>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">Your transaction history</x-slot>
            <x-slot name="description">
                Take a copy of your bills out of the system at any time — to keep, to file,
                or to hand to your accountant.
            </x-slot>

            <div class="grid gap-4 sm:grid-cols-2">
                <label class="block">
                    <span class="mb-1 block text-sm font-medium">From</span>
                    <input type="date" wire:model.live="from"
                           class="fi-input block w-full rounded-lg border border-gray-300 p-2.5 text-sm shadow-sm focus:border-amber-500 focus:ring-1 focus:ring-amber-500">
                </label>
                <label class="block">
                    <span class="mb-1 block text-sm font-medium">To</span>
                    <input type="date" wire:model.live="to"
                           class="fi-input block w-full rounded-lg border border-gray-300 p-2.5 text-sm shadow-sm focus:border-amber-500 focus:ring-1 focus:ring-amber-500">
                </label>
            </div>

            <p class="mt-2 text-xs text-gray-500">
                Leave both empty to take your whole history. Dates match when a bill was
                <strong>paid</strong>, so an export lines up with your sales reports.
            </p>

            <div class="mt-4 flex flex-wrap gap-3">
                <x-filament::button tag="a" href="{{ route('transactions.export', $this->rangeParams(['format' => 'csv'])) }}"
                                    target="_blank" icon="heroicon-o-arrow-down-tray" color="gray">
                    Download CSV
                </x-filament::button>
                <x-filament::button tag="a" href="{{ route('transactions.export', $this->rangeParams(['format' => 'json'])) }}"
                                    target="_blank" icon="heroicon-o-arrow-down-tray" color="gray">
                    Download JSON
                </x-filament::button>
                <x-filament::button tag="a" href="{{ route('transactions.print', $this->rangeParams()) }}"
                                    target="_blank" icon="heroicon-o-printer" color="gray">
                    Print / Save as PDF
                </x-filament::button>
            </div>

            <p class="mt-4 text-xs text-gray-500">
                To export a handful of specific bills, tick them on the
                <a href="{{ \App\Filament\Resources\Orders\OrderResource::getUrl() }}" class="underline">Orders</a>
                page and use the export buttons there.
            </p>
        </x-filament::section>

        <div>
            <x-filament::button type="submit">Save</x-filament::button>
        </div>
    </form>
</x-filament-panels::page>
