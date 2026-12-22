<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Customer;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Query;
use App\Models\Setting;
use App\Models\Testimonial;
use App\Notifications\UpiPaymentReported;
use App\Services\BillWriter;
use App\Services\OwnerNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

// Public customer-facing storefront: menu, content, ordering, contact.
class ShopController extends Controller
{
    // Flood caps for the unauthenticated order endpoint, on top of the per-IP throttle
    // on the route. Generous for a small restaurant, small enough that a distributed
    // script cannot bury the kitchen screen or drain stock. The price of a restaurant-wide cap
    // is that enough attackers can fill it and turn guests away for ten minutes; the per-IP
    // limit is set so that one address cannot do that alone.
    private const MAX_ONLINE_ORDERS_PER_10_MIN = 30;

    private const MAX_OPEN_ORDERS_PER_PHONE = 3;

    /** Two-int advisory lock namespace; the per-table bill lock uses the bigint form. */
    private const ONLINE_ORDER_LOCK = 1;

    public function __construct(
        private readonly BillWriter $bills,
        private readonly OwnerNotifier $notifier,
    ) {}

    public function menu()
    {
        return Category::where('is_active', true)
            ->orderBy('position')->orderBy('name')
            ->with(['menuItems' => fn ($q) => $q->where('is_active', true)->orderBy('position')->orderBy('name')->with('variations')])
            ->get()
            ->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'items' => $c->menuItems->map(fn ($i) => [
                    'id' => $i->id,
                    'name' => $i->name,
                    'description' => $i->description,
                    'price' => (float) $i->price,
                    // Exact per-item rate, so the storefront's checkout total matches what
                    // recompute() charges on a mixed-rate menu.
                    'gst_rate' => (float) $i->gst_rate,
                    'is_veg' => (bool) $i->is_veg,
                    'image' => $i->image_url,
                    'variations' => $i->variations->map(fn ($v) => [
                        'id' => $v->id, 'name' => $v->name, 'price' => (float) $v->price,
                    ])->values(),
                ])->values(),
            ])
            ->filter(fn ($c) => count($c['items']))
            ->values();
    }

    public function content()
    {
        $s = Setting::current();

        return [
            'name' => $s->upi_name ?: 'Our Kitchen',
            'logo' => $s->logoUrl(),
            'accent' => $s->accent_color,
            'tagline' => $s->tagline,
            'about_story' => $s->about_story,
            'founder_message' => $s->founder_message,
            'phone' => $s->phone,
            'whatsapp' => $s->whatsapp,
            'instagram' => $this->safeUrl($s->instagram),
            'facebook' => $this->safeUrl($s->facebook),
            'hours' => $s->hours,
            'address' => $s->address,
            'map_embed' => $this->safeUrl($s->map_embed, true),
            'online_ordering' => (bool) $s->online_ordering,
            'delivery_enabled' => (bool) $s->delivery_enabled,
            'upi_id' => $s->upi_id,
            'gst_rate' => $this->defaultGstRate(),
            'testimonials' => Testimonial::where('is_active', true)->orderBy('position')->get(['name', 'body', 'rating']),
        ];
    }

    // Place an online order — opens it (unpaid, pending). Payment reconciles via UPI QR
    // on the confirmation page, or on pickup/delivery.
    public function placeOrder(Request $request)
    {
        $s = Setting::current();
        abort_unless($s->online_ordering, 422, 'Online ordering is currently closed.');

        $data = $request->validate([
            'uuid' => ['required', 'uuid'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.menu_item_id' => ['required', 'integer', Rule::exists('menu_items', 'id')->where('is_active', true)],
            'items.*.item_variation_id' => ['nullable', 'integer', 'exists:item_variations,id'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:50'],
            'customer' => ['required', 'array'],
            'customer.name' => ['required', 'string', 'max:120'],
            'customer.phone' => ['required', 'string', 'regex:/^[6-9]\d{9}$/'],
            'service' => ['required', 'in:pickup,delivery'],
            'address' => ['nullable', 'string', 'max:500', 'required_if:service,delivery'],
            'pickup_at' => ['nullable', 'date', 'after_or_equal:now', 'before:'.now()->addDays(7)],
            'notes' => ['nullable', 'string', 'max:500'],
            'payment' => ['required', 'in:upi,cod'],
        ]);

        // Idempotent: a retried submission with the same uuid returns the first order.
        // Scoped to channel=online — an online uuid must never resolve an in-store bill.
        if ($existing = Order::where('uuid', $data['uuid'])->where('channel', 'online')->first()) {
            return response()->json($this->orderPayload($existing->load('items')));
        }

        if ($data['service'] === 'delivery') {
            abort_unless($s->delivery_enabled, 422, 'Delivery is currently unavailable.');
        }

        $order = DB::transaction(function () use ($data) {
            // Serialises online orders, so parallel requests cannot all count the same
            // total and slip past the caps together.
            DB::select('select pg_advisory_xact_lock(?, 0)', [self::ONLINE_ORDER_LOCK]);

            if ($existing = Order::where('uuid', $data['uuid'])->where('channel', 'online')->first()) {
                return $existing;
            }

            $openForPhone = Order::where('channel', 'online')->where('status', 'open')
                ->whereHas('customer', fn ($q) => $q->where('phone', $data['customer']['phone']))
                ->count();
            abort_if($openForPhone >= self::MAX_OPEN_ORDERS_PER_PHONE, 429,
                'You already have orders in progress — please wait for them, or call the restaurant.');

            $recent = Order::where('channel', 'online')->where('created_at', '>=', now()->subMinutes(10))->count();
            abort_if($recent >= self::MAX_ONLINE_ORDERS_PER_10_MIN, 429,
                'We are receiving a lot of orders right now — please try again in a few minutes or call the restaurant.');

            $order = Order::create([
                'uuid' => $data['uuid'],
                'type' => 'takeaway',
                'channel' => 'online',
                'service' => $data['service'],
                'address' => $data['address'] ?? null,
                'pickup_at' => $data['pickup_at'] ?? null,
                'notes' => $data['notes'] ?? null,
                'payment_mode' => $data['payment'] === 'upi' ? 'upi' : null,
                'status' => 'open',
                'kitchen_status' => 'pending',
                'fulfillment_status' => 'pending',
                'subtotal' => 0, 'tax' => 0, 'total' => 0,
            ]);
            $this->bills->fireRound($order, $data['items']);

            // Public endpoint — never rename an existing customer (unverified phone).
            $customer = Customer::firstOrCreate(
                ['phone' => $data['customer']['phone']],
                ['name' => $data['customer']['name']],
            );
            $order->update(['customer_id' => $customer->id]);
            $this->bills->recompute($order);

            return $order;
        });

        return response()->json(
            $this->orderPayload($order->fresh()->load('items')),
            $order->wasRecentlyCreated ? 201 : 200,
        );
    }

    public function orderStatus(string $uuid)
    {
        // Only storefront orders are exposed publicly (never in-store bills).
        $order = Order::where('uuid', $uuid)->where('channel', 'online')->with('items')->firstOrFail();

        return $this->orderPayload($order);
    }

    // Customer taps "I've paid" on the confirmation page. This only timestamps the
    // claim — it never marks the order paid. The owner still confirms via the
    // existing Filament "Mark paid" action; this just surfaces the claim to them
    // and stops re-showing a QR the customer already says they used.
    public function reportPaid(string $uuid)
    {
        $order = Order::where('uuid', $uuid)->where('channel', 'online')->with('items')->firstOrFail();

        // Only on the transition — the storefront polls this endpoint, so notifying
        // on every call would alert the owner repeatedly for one claimed payment.
        if ($order->status === 'open' && $order->payment_mode === 'upi' && ! $order->payment_reported_at) {
            $order->update(['payment_reported_at' => now()]);

            $this->notifier->notifyOwners(new UpiPaymentReported(
                (int) $order->getKey(),
                (float) $order->total,
            ));
        }

        return $this->orderPayload($order);
    }

    public function contact(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:20'],
            'message' => ['required', 'string', 'max:2000'],
        ]);

        Query::create($data);

        return response()->json(['ok' => true], 201);
    }

    // ---- helpers ----

    // Owner-supplied fields are free-text in Filament; a `javascript:`/`data:` value
    // would execute when the storefront renders it as an <a href> or <iframe src>.
    // Scheme-allowlist on every read so bad data already in the DB is neutralized too
    // (not just blocked at input time). https-only for map_embed since it's an iframe src.
    private function safeUrl(?string $url, bool $httpsOnly = false): ?string
    {
        if (! $url) {
            return null;
        }
        $pattern = $httpsOnly ? '#^https://#i' : '#^https?://#i';

        return preg_match($pattern, trim($url)) === 1 ? $url : null;
    }

    // The most common GST rate across the active menu: a ballpark figure for display.
    // Checkout uses the exact per-item rate from menu().
    private function defaultGstRate(): ?float
    {
        $rate = MenuItem::where('is_active', true)
            ->whereNotNull('gst_rate')
            ->select('gst_rate', DB::raw('COUNT(*) as c'))
            ->groupBy('gst_rate')
            ->orderByDesc('c')
            ->value('gst_rate');

        return $rate !== null ? (float) $rate : null;
    }

    private function orderPayload(Order $order): array
    {
        $s = Setting::current();
        // A live payment QR only makes sense for an order still awaiting payment —
        // paid/void orders must never re-expose a scannable "pay us again" QR. Once
        // the customer taps "I've paid" (payment_reported_at set), stop showing it
        // too: re-showing it invites a double payment.
        $isOpen = $order->status === 'open';
        $showUpi = $isOpen && ! $order->payment_reported_at;
        $upiUri = ($showUpi && $order->payment_mode === 'upi' && $s->upi_id)
            ? 'upi://pay?'.http_build_query([
                'pa' => $s->upi_id,
                'pn' => $s->upi_name ?: 'Merchant',
                'am' => number_format((float) $order->total, 2, '.', ''),
                'cu' => 'INR',
                'tn' => 'Order '.$order->id,
            ])
            : null;

        return [
            'id' => $order->id,
            'uuid' => $order->uuid,
            'status' => $order->status,
            'fulfillment_status' => $order->fulfillment_status,
            'service' => $order->service,
            'address' => $order->address,
            'pickup_at' => $order->pickup_at,
            'notes' => $order->notes,
            'payment_mode' => $order->payment_mode,
            'payment_reported_at' => $order->payment_reported_at,
            'subtotal' => (float) $order->subtotal,
            'tax' => (float) $order->tax,
            'total' => (float) $order->total,
            'items' => $order->items->map(fn ($i) => [
                'name' => $i->name, 'qty' => $i->qty, 'line_total' => (float) $i->line_total,
            ])->values(),
            'upi_uri' => $upiUri,
            'upi_id' => $showUpi ? $s->upi_id : null,
        ];
    }
}
