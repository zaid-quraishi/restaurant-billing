<?php

namespace App\Filament\Widgets;

use App\Models\Order;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Carbon;

class SalesChart extends ChartWidget
{
    protected ?string $heading = 'Sales — last 14 days';

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = 2;

    // Rendered with the page: one request instead of one per widget.
    protected static bool $isLazy = false;

    protected function getData(): array
    {
        $tz = 'Asia/Kolkata';
        $days = collect(range(13, 0))->map(fn ($i) => now($tz)->subDays($i)->format('Y-m-d'));

        // paid_at stores IST wall-clock (app.timezone is Asia/Kolkata), so the cast
        // Carbon is already in the shop's timezone. Same basis as TodayStats.
        $totals = Order::query()
            ->where('status', 'paid')
            ->where('paid_at', '>=', now($tz)->subDays(13)->startOfDay())
            ->get(['paid_at', 'total'])
            ->groupBy(fn ($o) => $o->paid_at->format('Y-m-d'))
            ->map(fn ($g) => $g->sum('total'));

        return [
            'datasets' => [[
                'label' => 'Sales (₹)',
                'data' => $days->map(fn ($d) => (float) ($totals[$d] ?? 0))->all(),
                'borderColor' => '#ef6c1a',
                'backgroundColor' => 'rgba(239, 108, 26, 0.15)',
                'fill' => true,
                'tension' => 0.35,
            ]],
            'labels' => $days->map(fn ($d) => Carbon::parse($d)->format('d M'))->all(),
        ];
    }

    protected function getType(): string
    {
        return 'line';
    }
}
