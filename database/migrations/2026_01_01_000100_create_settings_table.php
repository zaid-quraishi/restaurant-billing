<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Exactly one row (id 1), read through Setting::current().
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('upi_id')->nullable();
            $table->string('upi_name')->nullable(); // payee name, doubles as the restaurant's name
            $table->string('gstin', 15)->nullable();
            $table->string('logo_path')->nullable();
            $table->string('accent_color')->nullable(); // hex, e.g. #ef6c1a
            $table->string('tagline')->nullable();
            $table->text('about_story')->nullable();
            $table->text('founder_message')->nullable();
            $table->string('phone')->nullable();
            $table->string('whatsapp')->nullable();
            $table->string('instagram')->nullable();
            $table->string('facebook')->nullable();
            $table->text('hours')->nullable();
            $table->text('address')->nullable();
            $table->text('map_embed')->nullable();
            $table->boolean('online_ordering')->default(true);
            $table->boolean('delivery_enabled')->default(true);
            $table->jsonb('onboarding')->nullable();
            $table->decimal('discount_alert_threshold', 10, 2)->default(0);
            // Null start/end = no quiet window. A window whose end is before its
            // start (23:00-07:00) spans midnight.
            $table->time('quiet_hours_start')->nullable();
            $table->time('quiet_hours_end')->nullable();
            $table->string('paper_size')->default('thermal80');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settings');
    }
};
