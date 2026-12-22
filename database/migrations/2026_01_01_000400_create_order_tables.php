<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('restaurant_tables', function (Blueprint $table) {
            $table->id();
            $table->string('name');             // T1, T2, "Patio 3"
            $table->string('area')->nullable(); // Ground, Rooftop
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('phone')->unique();
            $table->unsignedInteger('loyalty_points')->default(0);
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique(); // client-generated idempotency key
            $table->string('type')->default('dine_in');  // dine_in | takeaway
            $table->string('channel')->default('store')->index(); // store | online
            $table->string('status')->default('open')->index();   // open | paid | void
            $table->foreignId('table_id')->nullable()->index()->constrained('restaurant_tables')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('tax', 12, 2)->default(0);
            $table->decimal('discount', 12, 2)->default(0);
            $table->foreignId('discount_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('total', 12, 2)->default(0);
            $table->unsignedInteger('points_awarded')->default(0);

            $table->string('payment_mode')->nullable(); // cash | upi | card | nc (no charge)
            $table->timestamp('payment_reported_at')->nullable(); // customer says they paid; not a confirmation
            $table->timestamp('paid_at')->nullable()->index();

            $table->string('kitchen_status')->default('pending')->index(); // pending | ready
            $table->json('ready_stations')->nullable();

            // Online orders only.
            $table->string('service')->nullable(); // pickup | delivery
            $table->text('address')->nullable();
            $table->timestamp('pickup_at')->nullable();
            $table->text('notes')->nullable();
            $table->string('fulfillment_status')->nullable(); // pending | preparing | ready | delivered

            $table->string('void_reason')->nullable();
            $table->foreignId('void_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->timestamps();

            $table->index('created_at');
        });

        // Kitchen order ticket: one batch of lines sent to the kitchen.
        Schema::create('kots', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->nullable()->unique(); // client key, deduplicates a replayed round
            $table->foreignId('order_id')->index()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('seq');       // 1, 2, 3 per order
            $table->string('course')->nullable(); // Starter | Main | Dessert
            $table->string('status')->default('printed')->index(); // printed | cancelled
            $table->timestamps();
        });

        // Name, station, price and tax rate are snapshots taken at sale time, so a
        // later menu edit never rewrites an old bill.
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('kot_id')->nullable()->index()->constrained()->nullOnDelete();
            $table->foreignId('menu_item_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('item_variation_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('station')->nullable();
            $table->decimal('unit_price', 10, 2);
            $table->decimal('gst_rate', 5, 2)->default(0);
            $table->unsignedInteger('qty');
            $table->decimal('line_total', 12, 2);
            $table->jsonb('stock_usage')->nullable(); // ingredient id => quantity per unit
            // A removed line stays on record with who removed it.
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        foreach ([
            'orders' => [
                'type' => ['dine_in', 'takeaway'],
                'channel' => ['store', 'online'],
                'status' => ['open', 'paid', 'void'],
                'payment_mode' => ['cash', 'upi', 'card', 'nc'],
                'kitchen_status' => ['pending', 'ready'],
            ],
            'kots' => ['status' => ['printed', 'cancelled']],
        ] as $table => $columns) {
            foreach ($columns as $column => $values) {
                DB::statement("alter table {$table} add constraint {$table}_{$column}_check check ({$column} in ('".implode("', '", $values)."'))");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('kots');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('customers');
        Schema::dropIfExists('restaurant_tables');
    }
};
