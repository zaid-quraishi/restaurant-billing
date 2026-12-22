<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Bill #{{ $order->id }} · {{ $settings->upi_name }}</title>
    @vite(['resources/css/app.css'])
    @fonts
    <style>
        /* Crisp dotted rules read well on thermal paper. */
        .rule { border: 0; border-top: 1px dashed currentColor; opacity: .45; margin: 10px 0; }
    </style>
    {{-- On-screen: warm page, receipt floats as a paper card. On paper: monochrome,
         sized to the shop's roll (58/80/A4). --}}
    <x-print-paper :paper="$paper" selector=".receipt" />
</head>
<body class="bg-cream text-ink antialiased">
    @php
        $isDineIn = $order->type === 'dine_in';
        $modeLabel = match ($order->payment_mode) {
            'cash' => 'Cash',
            'upi'  => 'UPI',
            'card' => 'Card',
            'nc'   => 'Complimentary',
            default => 'Unpaid',
        };
        $invoiceAt = $order->paid_at ?? $order->created_at;
        // A "Tax Invoice" may only be issued by a GST-registered business (GSTIN on
        // file) AND only when the bill actually carries tax. An unregistered shop
        // whose items still have default gst_rate values must never print a document
        // titled Tax Invoice — that's an illegal document, GSTIN or not. Zero-tax
        // bills from a registered shop are a Bill of Supply per GST law.
        $isTaxInvoice = (float) $order->tax > 0 && filled($settings->gstin);
        // Intra-state assumption (single-location restaurant) — split the GST amount
        // evenly into CGST + SGST. Halves are each rounded to 2dp independently, same as
        // real GST invoices, so they can be a paisa off the combined GST line by rounding.
        $cgst = round((float) $order->tax / 2, 2);
        $sgst = (float) $order->tax - $cgst;
        // Display-layer cap only — mirrors OrderController::recompute()'s
        // min(discount, subtotal) clamp (discount reduces the taxable goods value,
        // Sec 15(3)(a), so it can never exceed the subtotal). Never write this back
        // to $order->discount: the stored value must stay whatever the cashier
        // entered, or a KOT cancel/split that later shrinks the bill would
        // permanently shrink the discount with it.
        $shownDiscount = min((float) $order->discount, (float) $order->subtotal);
    @endphp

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
                Print bill
            </button>
        </div>

        {{-- The bill itself --}}
        <div class="receipt w-full max-w-[360px] rounded-2xl border border-stone-200/70 bg-white px-6 py-7 shadow-sm print:shadow-none tnum">

            {{-- Header --}}
            <header class="text-center">
                <h1 class="font-display text-[26px] font-bold leading-tight tracking-tight text-brand-600 print:text-black">
                    {{ $settings->upi_name }}
                </h1>
                @if ($settings->gstin)
                    <p class="mt-0.5 text-[11px] text-stone-500 print:text-black">GSTIN {{ $settings->gstin }}</p>
                    @if ($settings->address)
                        <p class="text-[11px] text-stone-500 print:text-black">{{ $settings->address }}</p>
                    @endif
                @endif
                <p class="mt-1.5 font-display text-[11px] font-semibold uppercase tracking-[0.28em] text-stone-400 print:text-black">
                    {{-- No GSTIN → neither GST document applies; a plain Receipt. --}}
                    {{ filled($settings->gstin) ? ($isTaxInvoice ? 'Tax Invoice' : 'Bill of Supply') : 'Receipt' }}
                </p>
                @if ($order->status === 'void')
                    {{-- A reprinted cancelled bill must never pass for a live invoice. --}}
                    <p class="mt-2 border-2 border-ink px-2 py-1 font-display text-[13px] font-black uppercase tracking-[0.3em] print:border-black">
                        Void — Cancelled
                    </p>
                @endif
            </header>

            <hr class="rule">

            {{-- Meta: bill no, date, table/type --}}
            <dl class="grid grid-cols-2 gap-y-1.5 text-[13px]">
                <dt class="text-stone-500 print:text-black">Bill No.</dt>
                <dd class="text-right font-semibold">#{{ $order->id }}</dd>

                <dt class="text-stone-500 print:text-black">Date</dt>
                <dd class="text-right">{{ $invoiceAt->format('d M Y') }}</dd>

                <dt class="text-stone-500 print:text-black">Time</dt>
                <dd class="text-right">{{ $invoiceAt->format('h:i A') }}</dd>

                <dt class="text-stone-500 print:text-black">{{ $isDineIn ? 'Table' : 'Order' }}</dt>
                <dd class="text-right font-semibold">
                    {{ $isDineIn ? ($order->table?->name ?? 'Dine-in') : 'Takeaway' }}
                </dd>
            </dl>

            <hr class="rule">

            {{-- Items --}}
            <table class="w-full text-[13px]">
                <thead>
                    <tr class="text-[10px] font-semibold uppercase tracking-wider text-stone-400 print:text-black">
                        <th class="pb-1 text-left font-semibold">Item</th>
                        <th class="pb-1 text-right font-semibold">Qty</th>
                        <th class="pb-1 text-right font-semibold">Rate</th>
                        <th class="pb-1 text-right font-semibold">Amount</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($order->items as $item)
                        <tr class="align-top">
                            <td class="py-[3px] pr-2 leading-tight">{{ $item->name }}</td>
                            <td class="py-[3px] text-right tabular-nums">{{ $item->qty }}</td>
                            <td class="py-[3px] text-right tabular-nums">{{ number_format($item->unit_price, 2) }}</td>
                            <td class="py-[3px] text-right font-medium tabular-nums">{{ number_format($item->line_total, 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            <hr class="rule">

            {{-- Totals --}}
            <div class="space-y-1.5 text-[13px]">
                <div class="flex justify-between">
                    <span class="text-stone-500 print:text-black">Subtotal</span>
                    <span class="tabular-nums">₹{{ number_format($order->subtotal, 2) }}</span>
                </div>
                @if ($shownDiscount > 0)
                    <div class="flex justify-between">
                        <span class="text-stone-500 print:text-black">Discount</span>
                        <span class="tabular-nums">−₹{{ number_format($shownDiscount, 2) }}</span>
                    </div>
                @endif
                {{-- Zero-tax bills (Bill of Supply / plain Receipt) print no tax
                     lines at all — "CGST ₹0.00" on a Bill of Supply is a GST-law
                     contradiction, and noise on an unregistered shop's receipt. --}}
                @if ((float) $order->tax > 0)
                    @if ($settings->gstin)
                        <div class="flex justify-between">
                            <span class="text-stone-500 print:text-black">CGST</span>
                            <span class="tabular-nums">₹{{ number_format($cgst, 2) }}</span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-stone-500 print:text-black">SGST</span>
                            <span class="tabular-nums">₹{{ number_format($sgst, 2) }}</span>
                        </div>
                    @else
                        <div class="flex justify-between">
                            <span class="text-stone-500 print:text-black">GST</span>
                            <span class="tabular-nums">₹{{ number_format($order->tax, 2) }}</span>
                        </div>
                    @endif
                @endif
            </div>

            <div class="mt-3 flex items-baseline justify-between border-t-2 border-ink/80 pt-3 print:border-black">
                <span class="text-base font-extrabold">Total</span>
                <span class="text-xl font-extrabold tabular-nums">₹{{ number_format($order->total, 2) }}</span>
            </div>

            <div class="mt-2 flex items-center justify-between text-[13px]">
                <span class="text-stone-500 print:text-black">Payment</span>
                <span class="font-semibold">{{ $modeLabel }}</span>
            </div>

            <hr class="rule">

            {{-- Footer --}}
            <footer class="text-center">
                <p class="text-[13px] font-semibold text-ink print:text-black">Thank you · Visit again</p>
                @if ($settings->upi_id)
                    <p class="mt-3 text-[10px] tracking-wide text-stone-400 print:text-black">
                        UPI · {{ $settings->upi_id }}
                    </p>
                @endif
            </footer>
        </div>
    </div>
</body>
</html>
