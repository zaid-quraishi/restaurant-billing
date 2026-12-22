<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Transactions{{ $from || $to ? ' · '.($from ?? 'start').' to '.($to ?? 'today') : '' }}</title>
    @vite(['resources/css/app.css'])
    <style>
        .rule { border: 0; border-top: 1px dashed currentColor; opacity: .45; margin: 8px 0; }
        /* Thermal rolls are narrow: stack each bill instead of a wide table.
           A4 gets the same markup — repetition beats a second template. */
        .bill + .bill { margin-top: 10px; padding-top: 10px; border-top: 1px dashed currentColor; }
    </style>
    {{-- Sized from the shop's paper setting (58/80/A4) via the shared component,
         so this view can never drift back to a hardcoded width. --}}
    <x-print-paper :paper="$paper" selector=".txns" />
</head>
<body class="bg-cream text-ink antialiased">
    @php
        $count = $orders->count();
        $gross = $orders->sum('total');
        $tax   = $orders->sum('tax');
        $byMode = $orders->groupBy(fn ($o) => $o->payment_mode ?: 'unpaid')
                         ->map(fn ($g) => ['n' => $g->count(), 'sum' => $g->sum('total')]);
    @endphp

    <div class="min-h-[100dvh] w-full flex flex-col items-center px-4 py-6 sm:py-10 print:p-0">

        {{-- Controls — never printed. --}}
        <div class="no-print mb-5 w-full max-w-[420px] flex items-center justify-between gap-3">
            <button type="button" onclick="history.length > 1 ? history.back() : window.close()"
                    class="inline-flex h-11 items-center justify-center rounded-xl border border-stone-200 bg-white px-4 text-sm font-semibold text-stone-600 transition-transform active:scale-[.97] hover:bg-stone-50">
                Back
            </button>
            <button type="button" onclick="window.print()"
                    class="inline-flex h-11 items-center justify-center rounded-xl bg-brand-500 px-5 text-sm font-bold text-white shadow-brand transition-transform active:scale-[.97] hover:bg-brand-600">
                Print / Save as PDF
            </button>
        </div>

        {{-- Paper-size switcher: a one-off override, it does not change the shop default. --}}
        <div class="no-print mb-5 flex flex-wrap items-center justify-center gap-2 text-xs">
            <span class="text-stone-400">Paper:</span>
            @foreach (\App\Support\PaperSize::cases() as $size)
                <a href="{{ request()->fullUrlWithQuery(['paper' => $size->value]) }}"
                   class="rounded-lg border px-3 py-1.5 font-semibold transition
                          {{ $paper === $size ? 'border-brand-500 bg-brand-500 text-white' : 'border-stone-200 bg-white text-stone-600 hover:border-brand-300' }}">
                    {{ $size->label() }}
                </a>
            @endforeach
        </div>

        <div class="txns w-full max-w-[420px] rounded-2xl border border-line bg-white p-5 shadow-sm print:max-w-none print:rounded-none print:border-0 print:shadow-none">

            <div class="text-center">
                <div class="font-display text-lg font-bold">{{ \App\Models\Setting::current()->upi_name ?: 'Transactions' }}</div>
                <div class="mt-0.5 text-[11px] uppercase tracking-widest text-stone-500">Transaction report</div>
                @if ($from || $to)
                    <div class="mt-1 text-xs text-stone-500">{{ $from ?? 'start' }} &rarr; {{ $to ?? 'today' }}</div>
                @endif
                <div class="mt-1 text-[10px] text-stone-400">Printed {{ now(config('app.timezone'))->format('d M Y, H:i') }}</div>
            </div>

            <hr class="rule">

            {{-- Totals first: on a long roll the owner tears off the top and keeps it. --}}
            <div class="space-y-1 text-sm">
                <div class="flex justify-between"><span>Bills</span><span class="font-semibold">{{ $count }}</span></div>
                <div class="flex justify-between"><span>Gross</span><span class="font-semibold">&#8377;{{ number_format((float) $gross, 2) }}</span></div>
                <div class="flex justify-between"><span>Tax</span><span class="font-semibold">&#8377;{{ number_format((float) $tax, 2) }}</span></div>
            </div>

            @if ($byMode->isNotEmpty())
                <hr class="rule">
                <div class="space-y-1 text-xs">
                    @foreach ($byMode as $mode => $agg)
                        <div class="flex justify-between">
                            <span class="capitalize">{{ $mode }} &times;{{ $agg['n'] }}</span>
                            <span>&#8377;{{ number_format((float) $agg['sum'], 2) }}</span>
                        </div>
                    @endforeach
                </div>
            @endif

            <hr class="rule">

            @forelse ($orders as $order)
                <div class="bill text-xs">
                    <div class="flex justify-between font-semibold">
                        <span>#{{ $order->id }}</span>
                        <span>&#8377;{{ number_format((float) $order->total, 2) }}</span>
                    </div>
                    <div class="mt-0.5 flex justify-between text-[10px] text-stone-500">
                        <span>{{ $order->paid_at?->format('d M H:i') ?? $order->created_at?->format('d M H:i') }}</span>
                        <span>{{ $order->table?->name ?? ucfirst(str_replace('_', ' ', (string) $order->type)) }} &middot; {{ $order->payment_mode ?: 'unpaid' }}</span>
                    </div>
                    {{-- Line values are the sale-time snapshot on order_items, so a bill
                         still prints what was actually sold even if the menu item is gone. --}}
                    @foreach ($order->items as $item)
                        <div class="mt-0.5 flex justify-between text-[10px] text-stone-600">
                            <span>{{ $item->qty }} &times; {{ $item->name }}</span>
                            <span>&#8377;{{ number_format((float) $item->line_total, 2) }}</span>
                        </div>
                    @endforeach
                </div>
            @empty
                <div class="py-6 text-center text-xs text-stone-400">No transactions in this selection.</div>
            @endforelse

            @if ($truncated)
                <hr class="rule">
                <div class="text-center text-[10px] text-stone-500">
                    Showing the first {{ number_format($maxRows) }} bills. Export as CSV for the full set.
                </div>
            @endif
        </div>
    </div>
</body>
</html>
