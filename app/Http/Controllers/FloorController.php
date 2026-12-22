<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\RestaurantTable;

class FloorController extends Controller
{
    // All tables, and whether each has an open bill.
    public function index()
    {
        // A table is occupied while it has an unsettled (open) bill — normally
        // exactly one, but the till's split-bill action (OrderController::split)
        // deliberately opens a second one on the same table so a group can pay
        // separately. Group (not keyBy) so a second open bill is surfaced via
        // open_bills instead of silently overwriting the first in the map.
        // Trimmed columns: this is polled every 5s. Not limited to today, because a bill left
        // open past midnight still occupies its table.
        $pending = Order::where('status', 'open')
            ->whereNotNull('table_id')
            ->with('items:id,order_id,qty')
            ->orderByDesc('id')
            ->get(['id', 'table_id', 'total', 'created_at', 'kitchen_status'])
            ->groupBy('table_id');

        return RestaurantTable::where('is_active', true)
            ->orderBy('area')->orderBy('name')
            ->get()
            ->map(function ($t) use ($pending) {
                $bills = $pending->get($t->id, collect());
                // Most-recently-opened bill is "primary" for order_id/order_total —
                // matches which open order OrderController::store()'s shared-append
                // picks (orderByDesc('id')->first()), so tapping through from here
                // and appending a new round land on the same bill.
                $o = $bills->first();

                return [
                    'id' => $t->id,
                    'name' => $t->name,
                    'area' => $t->area,
                    'occupied' => $bills->isNotEmpty(),
                    'open_bills' => $bills->count(),
                    'order_id' => $o?->id,
                    'order_total' => $o ? (float) $o->total : null,
                    'occupied_since' => $o?->created_at?->toIso8601String(),
                    'kitchen_status' => $o?->kitchen_status,          // pending | ready
                    'ready' => $bills->contains(fn ($b) => $b->kitchen_status === 'ready'),
                    'items' => $o ? (int) $o->items->sum('qty') : 0,
                ];
            });
    }
}
