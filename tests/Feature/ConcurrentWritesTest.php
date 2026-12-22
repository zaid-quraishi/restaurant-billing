<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Ingredient;
use App\Models\Kot;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\RestaurantTable;
use App\Models\Setting;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

// Real races, one per lock in the code. Another process changes a row and holds its
// transaction open. The request under test starts, runs into that lock, and only then does
// the other process commit.
//
// So the request has to notice a change that was invisible when it started. Without the lock
// it would act on what it read before, and the final state would be wrong: that is what each
// test asserts. (Merely blocking proves nothing: a plain UPDATE blocks as well.)
class ConcurrentWritesTest extends TestCase
{
    use DatabaseTruncation;

    private MenuItem $dish;

    private Ingredient $rice;

    private RestaurantTable $table;

    private Order $bill;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::current()->update(['online_ordering' => true]);
        $this->rice = Ingredient::create(['name' => 'Rice', 'unit' => 'g', 'stock' => 1000]);
        $category = Category::create(['name' => 'Mains', 'station' => 'Kitchen']);
        $this->dish = MenuItem::create(['category_id' => $category->id, 'name' => 'Thali', 'price' => 100, 'gst_rate' => 0]);
        $this->dish->recipeItems()->create(['ingredient_id' => $this->rice->id, 'qty' => 10]);
        $this->table = RestaurantTable::create(['name' => 'T1']);

        // An open bill of 4 x 100 on T1, with a customer.
        $this->actingAsRole('cashier');
        $this->bill = $this->openBill($this->table, [2, 2]);
        $this->bill->update(['customer_id' => Customer::create(['phone' => '9000000001', 'name' => 'Asha'])->id]);
    }

    protected function tearDown(): void
    {
        // These rows were really committed; the other test classes expect empty tables.
        $this->truncateDatabaseTables();

        parent::tearDown();
    }

    // ---- a bill that is being paid elsewhere

    public function test_settle_books_one_payment(): void
    {
        $this->whilePaidElsewhere(fn () => $this->postJson("/api/orders/{$this->bill->id}/settle", ['payment_mode' => 'cash'])
            ->assertStatus(422));

        $this->assertPaidOnceAndUntouched();
        $this->assertSame(0, Customer::first()->loyalty_points, 'the losing request awards nothing');
    }

    public function test_a_round_sent_for_the_table_opens_a_new_bill(): void
    {
        $this->actingAsRole('waiter');

        $this->whilePaidElsewhere(fn () => $this->postJson('/api/orders', $this->round($this->table))->assertCreated());

        $this->assertPaidOnceAndUntouched();
        $this->assertSame(1, Order::where('status', 'open')->where('table_id', $this->table->id)->count());
    }

    public function test_a_round_added_to_the_bill_is_refused(): void
    {
        $this->whilePaidElsewhere(fn () => $this->postJson("/api/orders/{$this->bill->id}/items", [
            'items' => [['menu_item_id' => $this->dish->id, 'qty' => 1]],
        ])->assertStatus(422));

        $this->assertPaidOnceAndUntouched();
    }

    public function test_a_discount_is_refused(): void
    {
        $this->whilePaidElsewhere(fn () => $this->postJson("/api/orders/{$this->bill->id}/discount", ['discount' => 50])
            ->assertStatus(422));

        $this->assertPaidOnceAndUntouched();
    }

    public function test_removing_a_line_is_refused(): void
    {
        $line = $this->bill->items()->first();

        $this->whilePaidElsewhere(fn () => $this->deleteJson("/api/orders/{$this->bill->id}/items/{$line->id}")
            ->assertStatus(422));

        $this->assertPaidOnceAndUntouched();
    }

    public function test_cancelling_a_kitchen_ticket_is_refused(): void
    {
        $kot = Kot::first();

        $this->whilePaidElsewhere(fn () => $this->postJson("/api/kots/{$kot->id}/cancel")->assertStatus(422));

        $this->assertPaidOnceAndUntouched();
    }

    public function test_a_transfer_is_refused(): void
    {
        $free = RestaurantTable::create(['name' => 'T2']);

        $this->whilePaidElsewhere(fn () => $this->postJson("/api/orders/{$this->bill->id}/transfer", ['table_id' => $free->id])
            ->assertStatus(422));

        $this->assertPaidOnceAndUntouched();
        $this->assertSame($this->table->id, $this->bill->fresh()->table_id);
    }

    public function test_a_split_is_refused(): void
    {
        $line = $this->bill->items()->first();

        $this->whilePaidElsewhere(fn () => $this->postJson("/api/orders/{$this->bill->id}/split", ['item_ids' => [$line->id]])
            ->assertStatus(422));

        $this->assertPaidOnceAndUntouched();
        $this->assertSame(1, Order::count());
    }

    public function test_a_merge_is_refused(): void
    {
        $other = $this->openBill(RestaurantTable::create(['name' => 'T2']), [1]);

        $this->whilePaidElsewhere(fn () => $this->postJson("/api/orders/{$this->bill->id}/merge", ['into' => $other->id])
            ->assertStatus(422));

        $this->assertPaidOnceAndUntouched();
        $this->assertSame('open', $other->fresh()->status);
    }

    public function test_a_cashier_cannot_void_it(): void
    {
        $this->whilePaidElsewhere(fn () => $this->postJson("/api/orders/{$this->bill->id}/void", ['reason' => 'oops'])
            ->assertForbidden());

        $this->assertPaidOnceAndUntouched();
    }

    // ---- other rows

    public function test_mark_paid_does_not_revive_a_bill_voided_elsewhere(): void
    {
        $this->bill->update(['channel' => 'online']);
        $this->actingAsRole('owner');
        $page = Livewire::test(ListOrders::class);

        $this->whileOtherDevice(
            [['update orders set status = ? where id = ?', ['void', $this->bill->id]]],
            fn () => $page->callTableAction('markPaid', $this->bill),
        );

        $this->assertSame('void', $this->bill->fresh()->status);
    }

    public function test_two_stations_marking_ready_together_both_count(): void
    {
        $this->bill->items()->first()->update(['station' => 'Bar']);
        $this->actingAsRole('kitchen');

        $this->whileOtherDevice(
            [['update orders set ready_stations = ? where id = ?', ['["Bar"]', $this->bill->id]]],
            fn () => $this->postJson("/api/orders/{$this->bill->id}/ready", ['station' => 'Kitchen', 'kot_ids' => Kot::pluck('id')])->assertOk(),
        );

        $this->assertEqualsCanonicalizing(['Bar', 'Kitchen'], $this->bill->fresh()->ready_stations);
        $this->assertSame('ready', $this->bill->fresh()->kitchen_status);
    }

    // ---- "is there a bill on this table?", where there is no row to lock

    public function test_two_first_rounds_on_a_table_share_one_bill(): void
    {
        $table = RestaurantTable::create(['name' => 'T2']);
        $this->actingAsRole('waiter');

        $this->whileOtherDevice(
            $this->billOn($table),
            fn () => $this->postJson('/api/orders', $this->round($table))->assertOk(),
        );

        $this->assertSame(1, Order::where('table_id', $table->id)->count());
    }

    public function test_a_transfer_cannot_land_on_a_table_that_is_being_taken(): void
    {
        $table = RestaurantTable::create(['name' => 'T2']);

        $this->whileOtherDevice(
            $this->billOn($table),
            fn () => $this->postJson("/api/orders/{$this->bill->id}/transfer", ['table_id' => $table->id])->assertStatus(422),
        );

        $this->assertSame(1, Order::where('table_id', $table->id)->count());
    }

    public function test_a_split_cannot_land_on_a_table_that_is_being_taken(): void
    {
        $table = RestaurantTable::create(['name' => 'T2']);
        $line = $this->bill->items()->first();

        $this->whileOtherDevice($this->billOn($table), fn () => $this->postJson("/api/orders/{$this->bill->id}/split", [
            'item_ids' => [$line->id], 'table_id' => $table->id,
        ])->assertStatus(422));

        $this->assertSame(1, Order::where('table_id', $table->id)->count());
    }

    public function test_parallel_online_orders_are_counted_one_at_a_time(): void
    {
        $orders = array_map(fn () => [
            "insert into orders (uuid, type, channel, status, customer_id, created_at, updated_at) values (?, 'takeaway', 'online', 'open', ?, now(), now())",
            [(string) Str::uuid(), $this->bill->customer_id],
        ], range(1, 3));

        $this->whileOtherDevice(
            [['select pg_advisory_xact_lock(1, 0)', []], ...$orders],
            fn () => $this->postJson('/shop/api/orders', [
                'uuid' => (string) Str::uuid(),
                'items' => [['menu_item_id' => $this->dish->id, 'qty' => 1]],
                'customer' => ['name' => 'Asha', 'phone' => '9000000001'],
                'service' => 'pickup', 'payment' => 'cod',
            ])->assertStatus(429),
        );

        $this->assertSame(3, Order::where('channel', 'online')->count());
    }

    // ---- helpers

    private function whilePaidElsewhere(Closure $request): void
    {
        $this->whileOtherDevice([[
            "update orders set status = 'paid', payment_mode = 'upi', paid_at = now() where id = ? and status = 'open'",
            [$this->bill->id],
        ]], $request);
    }

    private function assertPaidOnceAndUntouched(): void
    {
        $bill = $this->bill->fresh();

        $this->assertSame(['paid', 'upi', '400.00', '0.00'], [$bill->status, $bill->payment_mode, $bill->total, $bill->discount]);
        $this->assertSame(4, (int) $bill->items()->sum('qty'), 'the lines are the ones that were paid for');
        $this->assertEqualsWithDelta(
            1000 - 10 * (int) Order::with('items')->get()->flatMap->items->sum('qty'),
            (float) $this->rice->fresh()->stock,
            0.001,
            'stock matches the lines on the bills',
        );
    }

    /** @param array<int, array{0: string, 1: array}> $statements */
    private function whileOtherDevice(array $statements, Closure $request): void
    {
        $db = config('database.connections.pgsql');
        $process = proc_open([PHP_BINARY, __DIR__.'/../Support/other-device.php'], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
        fwrite($pipes[0], json_encode([
            'dsn' => "pgsql:host={$db['host']};port={$db['port']};dbname={$db['database']}",
            'username' => $db['username'],
            'password' => $db['password'],
            'statements' => $statements,
        ])."\n");
        $this->assertSame("ready\n", fgets($pipes[1]));

        $request();

        $this->assertSame("somebody waited\n", fgets($pipes[1]), 'the request never ran into the other device');
        proc_close($process);
    }

    /** What another device does when it opens a bill on a table. */
    private function billOn(RestaurantTable $table): array
    {
        return [
            ['select pg_advisory_xact_lock(?::bigint)', [$table->id]],
            [
                "insert into orders (uuid, type, channel, status, table_id, created_at, updated_at) values (?, 'dine_in', 'store', 'open', ?, now(), now())",
                [(string) Str::uuid(), $table->id],
            ],
        ];
    }

    private function openBill(RestaurantTable $table, array $quantities): Order
    {
        $body = $this->round($table);
        $body['items'] = array_map(fn (int $qty) => ['menu_item_id' => $this->dish->id, 'qty' => $qty], $quantities);

        return Order::findOrFail($this->postJson('/api/orders', $body)->assertCreated()->json('id'));
    }

    private function round(RestaurantTable $table): array
    {
        return [
            'uuid' => (string) Str::uuid(), 'type' => 'dine_in', 'table_id' => $table->id,
            'items' => [['menu_item_id' => $this->dish->id, 'qty' => 1]],
        ];
    }

    private function actingAsRole(string $role): void
    {
        $this->actingAs(User::factory()->create(['role' => $role]));
    }
}
