<?php

namespace App\Http\Controllers;

use App\Models\Kot;
use App\Models\Order;

class KotController extends Controller
{
    // Whole open order as one ticket (fallback / full re-fire).
    public function show(Order $order)
    {
        $order->load(['items', 'table']);

        return view('kot', ['order' => $order]);
    }

    // A single KOT batch — reprint, or a cancellation slip once voided.
    public function showKot(Kot $kot)
    {
        $kot->load(['order.table', 'items']);
        $cancelled = $kot->status === 'cancelled';

        return view('kot', [
            'order' => $kot->order,
            // A reprint shows what is still wanted; a cancellation slip shows everything.
            'items' => $cancelled ? $kot->items : $kot->items->whereNull('cancelled_at'),
            'seq' => $kot->seq,
            'course' => $kot->course,
            'cancelled' => $cancelled,
        ]);
    }
}
