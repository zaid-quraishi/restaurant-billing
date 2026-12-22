<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\RestaurantTable;
use App\Models\Setting;
use App\Models\Testimonial;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A made-up restaurant with a menu, staff logins and two days of trade, so every
 * screen has something to show. Refuses to run in production or on a database that
 * already has users.
 *
 * The staff password comes from DEMO_PASSWORD, or is generated and printed once.
 */
class DemoSeeder extends Seeder
{
    /** name => [email, username, role]. Owners sign in by email, staff by username. */
    private const STAFF = [
        'Demo Owner' => ['owner@demo.test', null, 'owner'],
        'Demo Cashier' => [null, 'cashier', 'cashier'],
        'Demo Kitchen' => [null, 'kitchen', 'kitchen'],
        'Demo Waiter' => [null, 'waiter', 'waiter'],
    ];

    /** category => [station, items as [name, price, is_veg, variations]]. */
    private const MENU = [
        'Starters' => ['Kitchen', [
            ['Paneer Tikka', 250, true, ['Half' => 150, 'Full' => 250]],
            ['Veg Manchurian', 220, true, []],
            ['Chicken 65', 280, false, []],
        ]],
        'Main Course' => ['Kitchen', [
            ['Dal Makhani', 240, true, ['Half' => 180, 'Full' => 240]],
            ['Butter Chicken', 340, false, []],
            ['Veg Biryani', 260, true, []],
        ]],
        'Breads' => ['Tandoor', [
            ['Butter Naan', 60, true, []],
            ['Garlic Naan', 80, true, []],
            ['Tandoori Roti', 40, true, []],
        ]],
        'Beverages' => ['Bar', [
            ['Masala Chai', 40, true, []],
            ['Sweet Lassi', 90, true, []],
            ['Fresh Lime Soda', 70, true, []],
        ]],
    ];

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('The demo seeder does not run in production. Use app:create-owner.');
        }

        if (User::query()->exists()) {
            $this->command?->warn('This database already has users; demo data was not added.');

            return;
        }

        $configured = (string) config('app.demo_password');
        $password = $configured !== '' ? $configured : Str::password(16, symbols: false);

        DB::transaction(function () use ($password): void {
            $this->seedRestaurant();
            $this->seedMenu();
            $cashier = $this->seedStaff($password);
            $this->seedTrade($cashier);
        });

        $this->command?->info('Demo data ready. Sign in at /login as owner@demo.test, cashier, kitchen or waiter.');

        if ($configured === '') {
            $this->command?->warn("Generated password for all four (shown once): {$password}");
        }
    }

    private function seedRestaurant(): void
    {
        Setting::current()->update([
            // "@example" is not a real UPI handle, so nobody can pay the demo by accident.
            'upi_id' => 'demo-kitchen@example',
            'upi_name' => 'Demo Kitchen',
            'tagline' => 'Fresh, hot and made to order. Pickup or delivery.',
            'about_story' => 'Demo Kitchen is a made-up restaurant used to show this application.',
            'founder_message' => 'Every dish, order and customer here is sample data.',
            'hours' => "Mon-Sat: 9:00 AM - 10:00 PM\nSunday: 10:00 AM - 9:00 PM",
            'address' => '1 Example Street, Sampletown',
        ]);

        foreach ([['Guest One', 'Hot, fresh and quick.', 5], ['Guest Two', 'Generous portions.', 5], ['Guest Three', 'Ready right on time.', 4]] as [$name, $body, $rating]) {
            Testimonial::create(['name' => $name, 'body' => $body, 'rating' => $rating]);
        }

        foreach (['T1' => 'Ground', 'T2' => 'Ground', 'T3' => 'Ground', 'R1' => 'Rooftop', 'R2' => 'Rooftop'] as $name => $area) {
            RestaurantTable::create(['name' => $name, 'area' => $area]);
        }
    }

    private function seedMenu(): void
    {
        $position = 0;
        foreach (self::MENU as $name => [$station, $items]) {
            $category = Category::create(['name' => $name, 'station' => $station, 'position' => ++$position]);

            foreach ($items as $i => [$dish, $price, $isVeg, $variations]) {
                $item = MenuItem::create([
                    'category_id' => $category->id,
                    'name' => $dish,
                    'price' => $price,
                    'gst_rate' => 5,
                    'is_veg' => $isVeg,
                    'position' => $i + 1,
                    'shortcode' => strtoupper(substr($dish, 0, 2)),
                ]);

                $order = 0;
                foreach ($variations as $size => $sizePrice) {
                    $item->variations()->create(['name' => $size, 'price' => $sizePrice, 'position' => ++$order]);
                }
            }
        }

        $flour = Ingredient::create(['name' => 'Flour', 'unit' => 'g', 'stock' => 10000, 'low_stock_threshold' => 1000]);
        $butter = Ingredient::create(['name' => 'Butter', 'unit' => 'g', 'stock' => 2000, 'low_stock_threshold' => 500]);
        MenuItem::where('name', 'Butter Naan')->firstOrFail()->recipeItems()->createMany([
            ['ingredient_id' => $flour->id, 'qty' => 100],
            ['ingredient_id' => $butter->id, 'qty' => 20],
        ]);
    }

    /** Returns the cashier, who rings up the sample bills. */
    private function seedStaff(string $password): User
    {
        foreach (self::STAFF as $name => [$email, $username, $role]) {
            User::create(compact('name', 'email', 'username', 'role', 'password'));
        }

        return User::where('role', 'cashier')->firstOrFail();
    }

    /** Settled bills over two days, one voided bill, and three open tables still cooking. */
    private function seedTrade(User $cashier): void
    {
        $menu = MenuItem::with(['variations', 'category'])->get();
        $tables = RestaurantTable::orderBy('id')->get();
        $customers = collect(['A', 'B', 'C'])->map(fn (string $letter, int $i) => Customer::create([
            'name' => "Sample Customer {$letter}",
            'phone' => '900000000'.($i + 1),
        ]));
        $modes = ['upi', 'cash', 'upi', 'card', 'cash', 'upi'];

        for ($i = 0; $i < 20; $i++) {
            $this->makeOrder($menu, $cashier, $this->serviceTime(daysAgo: $i % 2), [
                'status' => 'paid',
                'payment_mode' => $modes[$i % count($modes)],
                'type' => $i % 4 === 0 ? 'takeaway' : 'dine_in',
                'table_id' => $i % 4 === 0 ? null : $tables->random()->id,
                'customer_id' => $i % 3 === 0 ? $customers[intdiv($i, 3) % 3]->id : null,
            ]);
        }

        $this->makeOrder($menu, $cashier, $this->serviceTime(daysAgo: 0), [
            'status' => 'void',
            'void_reason' => 'Customer changed their mind',
        ]);

        foreach ($tables->take(3) as $i => $table) {
            $this->makeOrder($menu, $cashier, now()->subMinutes(8 + $i * 14), [
                'status' => 'open',
                'table_id' => $table->id,
            ]);
        }
    }

    /** One bill with its kitchen ticket, using the same per-line rounding as OrderController. */
    private function makeOrder(Collection $menu, User $cashier, Carbon $at, array $attributes): void
    {
        $status = $attributes['status'];
        $order = Order::create([
            'uuid' => (string) Str::uuid(),
            'type' => 'dine_in',
            'channel' => 'store',
            'created_by' => $cashier->id,
            'kitchen_status' => $status === 'open' ? 'pending' : 'ready',
            ...$attributes,
        ]);
        $kot = $order->kots()->create(['seq' => 1, 'status' => 'printed']);
        $kot->forceFill(['created_at' => $at, 'updated_at' => $at])->save();

        $rows = $menu->random(random_int(1, 4))->map(function (MenuItem $item) use ($order, $kot, $at): array {
            $variation = $item->variations->isNotEmpty() ? $item->variations->random() : null;
            $price = (float) ($variation?->price ?? $item->price);
            $qty = random_int(1, 3);

            return [
                'order_id' => $order->id,
                'kot_id' => $kot->id,
                'menu_item_id' => $item->id,
                'item_variation_id' => $variation?->id,
                'name' => $item->name.($variation ? " ({$variation->name})" : ''),
                'station' => $item->category->station,
                'unit_price' => $price,
                'gst_rate' => (float) $item->gst_rate,
                'qty' => $qty,
                'line_total' => round($price * $qty, 2),
                'created_at' => $at,
                'updated_at' => $at,
            ];
        });
        OrderItem::insert($rows->all());

        $subtotal = $rows->sum('line_total');
        $tax = $rows->sum(fn (array $row): float => round($row['line_total'] * $row['gst_rate'] / 100, 2));
        $total = round($subtotal + $tax, 2);
        $closedAt = $at->copy()->addMinutes(random_int(8, 35))->min(now());

        $points = $status === 'paid' && $order->customer_id ? (int) floor($total / 100) : 0;
        if ($points > 0) {
            Customer::whereKey($order->customer_id)->increment('loyalty_points', $points);
        }

        $order->forceFill([
            'subtotal' => $subtotal,
            'tax' => $tax,
            'total' => $total,
            'points_awarded' => $points,
            'paid_at' => $status === 'paid' ? $closedAt : null,
            'voided_at' => $status === 'void' ? $closedAt : null,
            'created_at' => $at,
            'updated_at' => $status === 'open' ? $at : $closedAt,
        ])->save();
    }

    /** A random moment in service hours. Before today's opening, "today" means last evening. */
    private function serviceTime(int $daysAgo): Carbon
    {
        $day = now()->subDays($daysAgo);
        $open = $day->copy()->setTime(9, 0);
        $close = $daysAgo === 0 ? now()->subMinutes(5) : $day->copy()->setTime(22, 30);

        if ($close->lessThanOrEqualTo($open)) {
            $open = $day->copy()->subDay()->setTime(18, 0);
            $close = $day->copy()->subDay()->setTime(22, 30);
        }

        return Carbon::createFromTimestamp(
            random_int($open->getTimestamp(), $close->getTimestamp()),
            config('app.timezone'),
        );
    }
}
