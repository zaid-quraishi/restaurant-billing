<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @php
        $items = $items ?? $order->items;
        $seq = $seq ?? null;
        $course = $course ?? null;
        $cancelled = $cancelled ?? false;
        $ref = '#' . $order->id . ($seq ? '-' . $seq : '');
    @endphp
    <title>KOT {{ $ref }}</title>
    @fonts
    @vite(['resources/css/app.css'])
    <style>
        /* Bold black rule reads clearly on thermal paper. */
        .kot-rule { border: 0; border-top: 2px solid currentColor; margin: 10px 0; }
    </style>
    {{-- Screen: warm page, ticket floats as paper. Paper: pure black-on-white,
         sized to the shop's roll (58/80/A4). --}}
    <x-print-paper :paper="$paper" selector=".kot" />
</head>
<body class="bg-cream text-ink antialiased">
    @php
        $isDineIn = $order->type === 'dine_in';
        $where = $isDineIn
            ? ($order->table?->name ?? 'Dine-in')
            : 'Takeaway';
        $area = $isDineIn ? $order->table?->area : null;
    @endphp

    @if ($cancelled)
        <style>@media print { .kot { border-width: 3px !important; } }</style>
    @endif

    <div class="min-h-[100dvh] w-full flex flex-col items-center px-4 py-6 sm:py-10 print:p-0">

        {{-- Print action — hidden on paper --}}
        <div class="no-print mb-5 w-full max-w-[360px] flex items-center justify-between gap-3">
            <button type="button"
               onclick="window.close(); window.setTimeout(function(){ if (history.length > 1) { history.back(); } else if (document.referrer) { location.href = document.referrer; } }, 150);"
               class="inline-flex h-11 items-center justify-center rounded-xl border border-stone-200 bg-white px-4 text-sm font-semibold text-stone-600 transition-transform active:scale-[.97] hover:bg-stone-50">
                Close
            </button>
            <button type="button" onclick="window.print()"
                    class="inline-flex h-11 items-center justify-center gap-2 rounded-xl bg-brand-500 px-5 text-[15px] font-semibold text-white shadow-sm shadow-brand-500/25 transition-transform active:scale-[.97] hover:bg-brand-600">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <polyline points="6 9 6 2 18 2 18 9"></polyline>
                    <path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"></path>
                    <rect x="6" y="14" width="12" height="8"></rect>
                </svg>
                Print KOT
            </button>
        </div>

        {{-- The kitchen ticket. High contrast, no prices. --}}
        <div class="kot w-full max-w-[360px] rounded-2xl border-2 border-ink bg-white px-6 py-6 shadow-sm print:shadow-none tnum">

            {{-- Header: big KOT wordmark + order/table/time --}}
            @if ($cancelled)
                <div class="mb-3 border-2 border-ink py-1.5 text-center text-2xl font-black uppercase tracking-widest">✗ Cancelled</div>
            @endif

            <header>
                <div class="flex items-baseline justify-between">
                    <h1 class="text-4xl font-black uppercase tracking-tight leading-none">KOT</h1>
                    <span class="text-2xl font-black tabular-nums leading-none">{{ $ref }}</span>
                </div>

                <div class="mt-3 flex items-end justify-between gap-3">
                    <div class="min-w-0">
                        <div class="text-2xl font-extrabold uppercase leading-tight break-words">{{ $where }}</div>
                        @if ($area)
                            <div class="text-sm font-semibold uppercase tracking-wide text-stone-500 print:text-black">{{ $area }}</div>
                        @endif
                        @if ($course)
                            <div class="mt-1 inline-block border-2 border-ink px-2 py-0.5 text-sm font-black uppercase tracking-wide">{{ $course }}</div>
                        @endif
                    </div>
                    <div class="text-right shrink-0">
                        <div class="text-lg font-bold tabular-nums leading-tight">{{ $order->created_at->format('h:i A') }}</div>
                        <div class="text-xs font-semibold uppercase tracking-wide text-stone-500 print:text-black">{{ $order->created_at->format('d M') }}</div>
                    </div>
                </div>
            </header>

            <hr class="kot-rule">

            {{-- Items: big "qty × NAME" lines, no money --}}
            @php $byStation = $items->groupBy(fn ($i) => $i->station ?: 'Kitchen'); @endphp
            @foreach ($byStation as $station => $items)
                @if ($byStation->count() > 1)
                    <div class="mb-2 mt-1 text-lg font-black uppercase tracking-wide">» {{ $station }}</div>
                @endif
                <ul class="mb-4 space-y-3">
                    @foreach ($items as $item)
                        <li class="flex items-start gap-3">
                            <span class="text-2xl font-black tabular-nums leading-tight shrink-0 min-w-[2.5ch] text-right">{{ $item->qty }}&times;</span>
                            <span class="text-2xl font-extrabold uppercase leading-tight break-words">{{ $item->name }}</span>
                        </li>
                    @endforeach
                </ul>
            @endforeach

            <hr class="kot-rule">

            <footer class="flex items-center justify-between">
                <span class="text-sm font-bold uppercase tracking-wide text-stone-500 print:text-black">
                    {{ $items->sum('qty') }} item{{ $items->sum('qty') == 1 ? '' : 's' }}
                </span>
                <span class="text-sm font-bold uppercase tracking-wide text-stone-500 print:text-black">
                    {{ $isDineIn ? 'Dine-in' : 'Takeaway' }}
                </span>
            </footer>
        </div>
    </div>
</body>
</html>
