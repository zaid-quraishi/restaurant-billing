<?php

// Writes one bill straight into the test database, without going through the till, so the
// expected amounts in the specs come from known input. Tables T1 and T2 exist and are free
// afterwards, so a retried test starts from the same state. Reads JSON on stdin, prints the id.

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\RestaurantTable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$bill = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$category = Category::firstOrCreate(['name' => 'E2E'], ['station' => 'Kitchen']);
$paid = $bill['status'] === 'paid';
foreach (['T1', 'T2'] as $name) {
    RestaurantTable::firstOrCreate(['name' => $name]);
}
Order::where('status', 'open')->whereNotNull('table_id')->update(['status' => 'void']);

$order = Order::create([
    'uuid' => (string) Str::uuid(),
    'type' => 'takeaway',
    'status' => $bill['status'],
    'subtotal' => $bill['sub'],
    'tax' => $bill['tax'],
    'discount' => $bill['discount'],
    'total' => $bill['total'],
    'payment_mode' => $paid ? 'cash' : null,
    'paid_at' => $paid ? now() : null,
]);

foreach ($bill['items'] as $line) {
    $item = MenuItem::create([
        'category_id' => $category->id,
        'name' => $line['name'],
        'price' => $line['price'],
        'gst_rate' => $line['gstRate'],
    ]);
    $order->items()->create([
        'menu_item_id' => $item->id,
        'name' => $line['name'],
        'unit_price' => $line['price'],
        'gst_rate' => $line['gstRate'],
        'qty' => $line['qty'],
        'line_total' => round($line['price'] * $line['qty'], 2),
    ]);
}

echo $order->id;
