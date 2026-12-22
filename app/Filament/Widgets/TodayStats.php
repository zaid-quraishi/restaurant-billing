<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\Reports;
use App\Filament\Resources\Ingredients\IngredientResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\Ingredient;
use App\Models\Order;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class TodayStats extends StatsOverviewWidget
{
    // Rendered with the page: one request instead of one per widget.
    protected static bool $isLazy = false;

    protected function getStats(): array
    {
        // Paid orders by paid_at, matching Reports' basis — so a voided or still-open
        // bill never inflates "today" on the dashboard while Reports shows something else.
        // "Today" is the shop's IST calendar day. paid_at stores IST wall-clock
        // (app.timezone is Asia/Kolkata), so the window must not be converted to UTC.
        $tz = 'Asia/Kolkata';
        $today = Order::query()
            ->where('status', 'paid')
            ->whereBetween('paid_at', [now($tz)->startOfDay(), now($tz)->endOfDay()]);

        $count = (clone $today)->count();
        $sales = (clone $today)->sum('total');
        $gst = (clone $today)->sum('tax');
        $lowStock = Ingredient::whereColumn('stock', '<=', 'low_stock_threshold')
            ->where('is_active', true)
            ->count();

        return [
            Stat::make("Today's orders", $count)
                ->description('View all orders')->descriptionIcon('heroicon-m-arrow-right')
                ->url(OrderResource::getUrl()),
            Stat::make("Today's sales", '₹'.number_format((float) $sales, 2))
                ->description('Open sales reports')->descriptionIcon('heroicon-m-arrow-right')
                ->url(Reports::getUrl()),
            Stat::make('GST collected', '₹'.number_format((float) $gst, 2))
                ->description('Tax breakdown')->descriptionIcon('heroicon-m-arrow-right')
                ->url(Reports::getUrl()),
            Stat::make('Low-stock items', $lowStock)
                ->description($lowStock > 0 ? 'Restock ingredients' : 'All stocked')->descriptionIcon('heroicon-m-arrow-right')
                ->color($lowStock > 0 ? 'danger' : 'success')
                ->url(IngredientResource::getUrl()),
        ];
    }
}
