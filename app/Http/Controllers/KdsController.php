<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class KdsController extends Controller
{
    // Orders still cooking, polled every few seconds. A bill can be paid before the food is
    // made (takeaway) or while it is still cooking, so paid ones stay until they are marked
    // ready, up to a limit so that nothing forgotten stays on the screen for good.
    public function index()
    {
        return Order::where('kitchen_status', 'pending')
            ->where(fn ($q) => $q->where('status', 'open')
                ->orWhere(fn ($paid) => $paid->where('status', 'paid')->where('updated_at', '>=', now()->subHours(6))))
            ->with([
                'items:id,order_id,kot_id,name,qty,station',
                // seq tells the client the latest round apart from earlier ones.
                'items.kot:id,course,seq',
                'table:id,name',
            ])
            ->orderBy('id')
            ->limit(200)
            ->get(['id', 'type', 'channel', 'table_id', 'notes', 'pickup_at', 'ready_stations', 'created_at']);
    }

    // Mark ready. With a station, only that station's items; the order is ready once every
    // station on it is. The row lock keeps two stations from overwriting each other.
    //
    // kot_ids are the tickets the screen was showing. A round that arrived after its last
    // poll is not among them, and the cook has not seen it, so it must not be marked ready.
    public function ready(Request $request, Order $order)
    {
        $data = $request->validate([
            'station' => ['nullable', 'string', 'max:50'],
            'kot_ids' => ['required', 'array', 'max:200'],
            'kot_ids.*' => ['integer'],
        ]);
        $station = $data['station'] ?? null;

        $fresh = DB::transaction(function () use ($order, $station, $data) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $locked->load('items');

            $unseen = $locked->items
                ->filter(fn ($i) => ! $station || ($i->station ?: 'Kitchen') === $station)
                ->contains(fn ($i) => $i->kot_id !== null && ! in_array($i->kot_id, $data['kot_ids'], false));
            abort_if($unseen, 409, 'A new round has arrived for this order.');

            $allStations = $locked->items->pluck('station')->map(fn ($s) => $s ?: 'Kitchen')->unique()->values();

            if ($station) {
                $ready = collect($locked->ready_stations ?? [])->push($station)->unique()->values();
                $done = $allStations->every(fn ($s) => $ready->contains($s));
            } else {
                $ready = $allStations;
                $done = true;
            }

            $update = ['ready_stations' => $ready->all(), 'kitchen_status' => $done ? 'ready' : 'pending'];

            // Customer-facing tracker for online orders: advance it on a real
            // kitchen signal (partial station ready => preparing, fully ready => ready).
            if ($locked->channel === 'online') {
                $update['fulfillment_status'] = $done ? 'ready' : 'preparing';
            }

            $locked->update($update);

            return $locked;
        });

        return response()->json($fresh->fresh());
    }
}
