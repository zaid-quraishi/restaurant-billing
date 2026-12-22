<?php

namespace App\Filament\Pages;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;

class Reports extends Page
{
    protected string $view = 'filament.pages.reports';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?string $navigationLabel = 'Reports';

    protected static ?string $title = 'Sales Reports';

    public string $from = '';

    public string $to = '';

    public function mount(): void
    {
        $this->from = today()->toDateString();
        $this->to = today()->toDateString();
    }

    public function setRange(int $days): void
    {
        $this->to = today()->toDateString();
        $this->from = today()->subDays($days - 1)->toDateString();
    }

    /**
     * Base query: paid orders whose paid_at falls inside the selected range.
     */
    protected function baseQuery()
    {
        // $from/$to are IST calendar dates (from the date picker). paid_at is
        // written via bare now() — with config('app.timezone') = 'Asia/Kolkata',
        // that stores the IST wall-clock literal, not a UTC instant — so the
        // boundaries are anchored to IST explicitly but NOT converted to UTC
        // (that would drift 5:30 off the stored literal). Same basis as TodayStats.
        $tz = 'Asia/Kolkata';
        $from = Carbon::parse($this->from, $tz)->startOfDay();
        $to = Carbon::parse($this->to, $tz)->endOfDay();

        return Order::query()
            ->where('status', 'paid')
            ->whereBetween('paid_at', [$from, $to]);
    }

    public function getStatsProperty(): array
    {
        $q = $this->baseQuery();

        $orders = (clone $q)->count();
        $gross = (float) (clone $q)->sum('subtotal') + (float) (clone $q)->sum('tax');
        $net = (float) (clone $q)->sum('total');
        $gst = (float) (clone $q)->sum('tax');
        // Derived, not summed from the raw `discount` column: OrderController::recompute()
        // never shrinks `discount` after entry (a KOT cancel/split shouldn't erase what the
        // cashier typed), so it can exceed subtotal+tax on an over-discounted bill while
        // `total` clamps to max(0, ...) that basis. gross - net is exactly the discount
        // actually reflected in net, so "cash+upi+card+nc+other" and "gross - discounts"
        // always reconcile to the same net.
        $discounts = round($gross - $net, 2);

        return [
            'orders' => $orders,
            'gross' => $gross,
            'discounts' => $discounts,
            'net' => $net,
            'gst' => $gst,
            'avg' => $orders > 0 ? $net / $orders : 0.0,
        ];
    }

    // Every paid order counted once, however it was settled — including complimentary
    // (nc) and the rare null-mode paid order (e.g. an online order marked paid without
    // a mode) — bucketed under "other" so this always sums to the same order set (and
    // the same total) as getStatsProperty()'s net.
    public function getByModeProperty(): array
    {
        $known = ['cash', 'upi', 'card', 'nc'];

        $rows = (clone $this->baseQuery())
            ->selectRaw('payment_mode, COUNT(*) as cnt, COALESCE(SUM(total), 0) as amount')
            ->groupBy('payment_mode')
            ->get();

        $modes = [];
        foreach ([...$known, 'other'] as $mode) {
            $modes[$mode] = ['count' => 0, 'total' => 0.0];
        }

        foreach ($rows as $row) {
            $key = in_array($row->payment_mode, $known, true) ? $row->payment_mode : 'other';
            $modes[$key]['count'] += (int) $row->cnt;
            $modes[$key]['total'] += (float) $row->amount;
        }

        return $modes;
    }

    // Item-wise sales — every menu item sold in the range, biggest earner first.
    public function getItemSalesProperty(): array
    {
        return OrderItem::query()
            ->whereIn('order_id', $this->baseQuery()->select('id'))
            ->whereNull('cancelled_at')
            ->selectRaw('name, SUM(qty) as qty, SUM(line_total) as revenue')
            ->groupBy('name')
            ->orderByDesc('revenue')
            ->get()
            ->map(fn ($r) => [
                'name' => $r->name,
                'qty' => (int) $r->qty,
                'revenue' => (float) $r->revenue,
            ])
            ->all();
    }

    // Waiter-wise sales — who rang up how much.
    public function getByWaiterProperty(): array
    {
        $rows = (clone $this->baseQuery())
            ->selectRaw('created_by, COUNT(*) as orders, COALESCE(SUM(total), 0) as net')
            ->groupBy('created_by')
            ->get();

        $names = User::whereIn('id', $rows->pluck('created_by')->filter())->pluck('name', 'id');

        return $rows
            ->map(fn ($r) => [
                'name' => $r->created_by ? ($names[$r->created_by] ?? 'Unknown') : 'Unassigned',
                'orders' => (int) $r->orders,
                'net' => (float) $r->net,
            ])
            ->sortByDesc('net')
            ->values()
            ->all();
    }
}
