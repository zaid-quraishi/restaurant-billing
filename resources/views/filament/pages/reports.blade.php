<x-filament-panels::page>
    @php
        $stats = $this->stats;
        $byMode = $this->byMode;
        $byWaiter = $this->byWaiter;
        $itemSales = $this->itemSales;
        $rupee = fn ($v) => '₹' . number_format((float) $v, 2);
        $modeMeta = [
            'cash' => ['label' => 'Cash', 'icon' => 'heroicon-o-banknotes'],
            'upi' => ['label' => 'UPI', 'icon' => 'heroicon-o-device-phone-mobile'],
            'card' => ['label' => 'Card', 'icon' => 'heroicon-o-credit-card'],
            'nc' => ['label' => 'Complimentary', 'icon' => 'heroicon-o-gift'],
            // A paid order without a mode. Shown only when there are any.
            'other' => ['label' => 'Unspecified', 'icon' => 'heroicon-o-question-mark-circle'],
        ];
    @endphp

    {{-- Date range control --}}
    <x-filament::section>
        <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div class="flex flex-wrap items-end gap-3">
                <div>
                    <label for="from" class="block text-sm font-medium mb-1">From</label>
                    <input type="date" id="from" wire:model.live="from"
                        class="fi-input block rounded-lg border border-gray-300 p-2 shadow-sm dark:border-white/10 dark:bg-white/5" />
                </div>
                <div>
                    <label for="to" class="block text-sm font-medium mb-1">To</label>
                    <input type="date" id="to" wire:model.live="to"
                        class="fi-input block rounded-lg border border-gray-300 p-2 shadow-sm dark:border-white/10 dark:bg-white/5" />
                </div>
            </div>
            <div class="flex flex-wrap gap-2">
                <x-filament::button size="sm" color="warning" outlined wire:click="setRange(1)">Today</x-filament::button>
                <x-filament::button size="sm" color="warning" outlined wire:click="setRange(7)">7 days</x-filament::button>
                <x-filament::button size="sm" color="warning" outlined wire:click="setRange(30)">30 days</x-filament::button>
            </div>
        </div>
    </x-filament::section>

    {{-- KPI cards --}}
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
        @php
            $kpis = [
                ['Orders', number_format($stats['orders']), 'text-amber-600 dark:text-amber-400'],
                ['Net sales', $rupee($stats['net']), 'text-emerald-600 dark:text-emerald-400'],
                ['Gross sales', $rupee($stats['gross']), 'text-gray-900 dark:text-white'],
                ['GST collected', $rupee($stats['gst']), 'text-sky-600 dark:text-sky-400'],
                ['Discounts', $rupee($stats['discounts']), 'text-rose-600 dark:text-rose-400'],
                ['Avg bill', $rupee($stats['avg']), 'text-amber-600 dark:text-amber-400'],
            ];
        @endphp
        @foreach ($kpis as [$label, $value, $tone])
            <div class="rounded-xl border border-amber-200/60 bg-white p-5 shadow-sm dark:border-white/10 dark:bg-white/5">
                <div class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ $label }}</div>
                <div class="mt-2 text-2xl font-bold tabular-nums {{ $tone }}">{{ $value }}</div>
            </div>
        @endforeach
    </div>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-5">
        {{-- Payment mode breakdown --}}
        <x-filament::section class="lg:col-span-2">
            <x-slot name="heading">By payment mode</x-slot>
            <div class="overflow-x-auto"><table class="w-full min-w-[20rem] text-sm">
                <thead>
                    <tr class="text-left text-gray-500 dark:text-gray-400">
                        <th class="pb-2 font-medium">Mode</th>
                        <th class="pb-2 text-right font-medium">Orders</th>
                        <th class="pb-2 text-right font-medium">Total</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                    @foreach ($byMode as $mode => $data)
                        @continue($mode === 'other' && $data['count'] === 0)
                        <tr>
                            <td class="py-2.5">
                                <span class="inline-flex items-center gap-2">
                                    <x-filament::icon :icon="$modeMeta[$mode]['icon']" class="h-5 w-5 text-amber-500" />
                                    {{ $modeMeta[$mode]['label'] }}
                                </span>
                            </td>
                            <td class="py-2.5 text-right tabular-nums">{{ number_format($data['count']) }}</td>
                            <td class="py-2.5 text-right font-medium tabular-nums">{{ $rupee($data['total']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="border-t-2 border-amber-200/60 font-semibold dark:border-white/10">
                        <td class="pt-2.5">Total</td>
                        <td class="pt-2.5 text-right tabular-nums">
                            {{ number_format(collect($byMode)->sum('count')) }}
                        </td>
                        <td class="pt-2.5 text-right tabular-nums">
                            {{ $rupee(collect($byMode)->sum('total')) }}
                        </td>
                    </tr>
                </tfoot>
            </table></div>
        </x-filament::section>

        {{-- By waiter --}}
        <x-filament::section class="lg:col-span-3">
            <x-slot name="heading">By waiter</x-slot>
            @if (count($byWaiter) === 0)
                <p class="text-sm text-gray-500 dark:text-gray-400">No paid orders in this range.</p>
            @else
                <div class="overflow-x-auto"><table class="w-full min-w-[20rem] text-sm">
                    <thead>
                        <tr class="text-left text-gray-500 dark:text-gray-400">
                            <th class="pb-2 font-medium">Waiter</th>
                            <th class="pb-2 text-right font-medium">Orders</th>
                            <th class="pb-2 text-right font-medium">Net sales</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                        @foreach ($byWaiter as $w)
                            <tr>
                                <td class="py-2.5 font-medium">{{ $w['name'] }}</td>
                                <td class="py-2.5 text-right tabular-nums">{{ number_format($w['orders']) }}</td>
                                <td class="py-2.5 text-right font-medium tabular-nums">{{ $rupee($w['net']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table></div>
            @endif
        </x-filament::section>
    </div>

    {{-- Item-wise sales --}}
    <x-filament::section>
        <x-slot name="heading">Item-wise sales</x-slot>
        @if (count($itemSales) === 0)
            <p class="text-sm text-gray-500 dark:text-gray-400">No paid orders in this range.</p>
        @else
            <div class="overflow-x-auto"><table class="w-full min-w-[20rem] text-sm">
                <thead>
                    <tr class="text-left text-gray-500 dark:text-gray-400">
                        <th class="pb-2 font-medium">#</th>
                        <th class="pb-2 font-medium">Item</th>
                        <th class="pb-2 text-right font-medium">Qty sold</th>
                        <th class="pb-2 text-right font-medium">Revenue</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                    @foreach ($itemSales as $i => $item)
                        <tr>
                            <td class="py-2.5 text-gray-400 tabular-nums">{{ $i + 1 }}</td>
                            <td class="py-2.5 font-medium">{{ $item['name'] }}</td>
                            <td class="py-2.5 text-right tabular-nums">{{ number_format($item['qty']) }}</td>
                            <td class="py-2.5 text-right tabular-nums">{{ $rupee($item['revenue']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="border-t-2 border-amber-200/60 font-semibold dark:border-white/10">
                        <td class="pt-2.5" colspan="2">Total</td>
                        <td class="pt-2.5 text-right tabular-nums">{{ number_format(collect($itemSales)->sum('qty')) }}</td>
                        <td class="pt-2.5 text-right tabular-nums">{{ $rupee(collect($itemSales)->sum('revenue')) }}</td>
                    </tr>
                </tfoot>
            </table></div>
        @endif
    </x-filament::section>
</x-filament-panels::page>
