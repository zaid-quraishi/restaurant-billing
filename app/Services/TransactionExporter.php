<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Renders a selection of orders as CSV or JSON for the owner to keep.
 *
 * Takes a Builder rather than a collection so "everything matching the current
 * filter" and "the four rows I ticked" are the same call — Filament hands over
 * a query in both cases. That also keeps the full-history export off the heap:
 * rows are chunked into the output stream, never materialised at once.
 */
class TransactionExporter
{
    /** Rows pulled per database round trip while streaming. */
    private const CHUNK = 500;

    /** Injectable so a test can force the multi-chunk path without 500+ orders. */
    public function __construct(private readonly int $chunk = self::CHUNK) {}

    /**
     * Columns are fixed and explicit rather than derived from the model, so a
     * future column added to `orders` cannot silently change the shape of every
     * archive an owner has already downloaded.
     */
    private const COLUMNS = [
        'bill_no', 'uuid', 'placed_at', 'paid_at', 'type', 'channel', 'status',
        'table', 'customer_name', 'payment_mode',
        'subtotal', 'discount', 'tax', 'total',
        'item_name', 'item_qty', 'item_unit_price', 'item_gst_rate', 'item_line_total',
    ];

    public function stream(Builder $query, string $format, string $filename): StreamedResponse
    {
        return match ($format) {
            'csv' => $this->csv($query, $filename),
            'json' => $this->json($query, $filename),
            default => throw new \InvalidArgumentException("Unsupported export format [{$format}]."),
        };
    }

    /**
     * One row per LINE, not per bill: a bill with three items produces three
     * rows sharing a bill_no. That is what makes the file useful in a
     * spreadsheet — per-item sales analysis is the common reason an owner
     * exports at all, and bill-level totals repeat harmlessly.
     */
    private function csv(Builder $query, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');

            // Excel on a Windows machine — the overwhelmingly common consumer
            // here — reads a UTF-8 CSV as mojibake without a BOM, which mangles
            // ₹ and every non-ASCII dish name.
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, self::COLUMNS);

            $this->each($query, function (Order $order) use ($out) {
                foreach ($this->rows($order) as $row) {
                    fputcsv($out, array_map(self::csvSafe(...), $row));
                }
            });

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** JSON Lines — streamable on both write and read, unlike a single array. */
    private function json(Builder $query, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($query) {
            $this->each($query, function (Order $order) {
                echo json_encode($this->payload($order), JSON_UNESCAPED_UNICODE), "\n";
            });
        }, $filename, ['Content-Type' => 'application/x-ndjson']);
    }

    /**
     * chunkById, not chunk: a plain offset chunk walks a shifting result set if
     * anything is written mid-export (which, on a live till, it will be) and
     * silently skips rows.
     */
    private function each(Builder $query, callable $fn): void
    {
        (clone $query)
            ->with('items')
            ->orderBy('orders.id')
            ->chunkById($this->chunk, function ($orders) use ($fn) {
                foreach ($orders as $order) {
                    $fn($order);
                }
            }, 'orders.id', 'id');
    }

    /**
     * Line values come from the order_items snapshot (name, unit_price,
     * gst_rate captured at sale time), never from the live menu — so a bill
     * exported today still shows what was actually sold even though the menu
     * item may since have been renamed, repriced or deleted.
     */
    private function rows(Order $order): array
    {
        $base = [
            $order->id,
            $order->uuid,
            $order->created_at?->format('Y-m-d H:i:s'),
            $order->paid_at?->format('Y-m-d H:i:s'),
            $order->type,
            $order->channel,
            $order->status,
            $order->table?->name,
            $order->customer?->name,
            $order->payment_mode,
            $order->subtotal,
            $order->discount,
            $order->tax,
            $order->total,
        ];

        if ($order->items->isEmpty()) {
            return [[...$base, null, null, null, null, null]];
        }

        return $order->items
            ->map(fn ($i) => [...$base, $i->name, $i->qty, $i->unit_price, $i->gst_rate, $i->line_total])
            ->all();
    }

    /**
     * Customer names arrive from the public storefront; a cell starting with
     * = + - @ tab or CR runs as a formula when the owner opens the file in
     * Excel/Sheets. Prefix a quote (OWASP CSV-injection guidance). Numbers,
     * including negative ones, pass through untouched.
     */
    private static function csvSafe(mixed $cell): mixed
    {
        if (is_string($cell) && ! is_numeric($cell) && preg_match('/^[=+\-@\t\r]/', $cell)) {
            return "'".$cell;
        }

        return $cell;
    }

    private function payload(Order $order): array
    {
        return [
            'bill_no' => $order->id,
            'uuid' => $order->uuid,
            'placed_at' => $order->created_at?->toIso8601String(),
            'paid_at' => $order->paid_at?->toIso8601String(),
            'type' => $order->type,
            'channel' => $order->channel,
            'status' => $order->status,
            'table' => $order->table?->name,
            'customer_name' => $order->customer?->name,
            'payment_mode' => $order->payment_mode,
            'subtotal' => $order->subtotal,
            'discount' => $order->discount,
            'tax' => $order->tax,
            'total' => $order->total,
            'items' => $order->items->map(fn ($i) => [
                'name' => $i->name,
                'qty' => $i->qty,
                'unit_price' => $i->unit_price,
                'gst_rate' => $i->gst_rate,
                'line_total' => $i->line_total,
            ])->all(),
        ];
    }
}
