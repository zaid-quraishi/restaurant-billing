<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Setting;

class ReceiptController extends Controller
{
    public function show(Order $order)
    {
        $order->load(['items', 'table']);

        return view('receipt', [
            'order' => $order,
            'settings' => Setting::current(),
        ]);
    }
}
