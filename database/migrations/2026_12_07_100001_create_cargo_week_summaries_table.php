<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Súhrn trasy cargo vozidla za týždeň z damaro (km mimo AT / AT, prejazdy, mýto, sadzby)
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cargo_week_summaries', function (Blueprint $table) {
            $table->id();
            $table->string('vehicle_plate', 64);
            $table->unsignedInteger('cargo_week'); // YYYYWW
            $table->decimal('route_km', 10, 2)->nullable();
            $table->decimal('route_km_outside_at', 10, 2)->nullable();
            $table->decimal('route_km_at', 10, 2)->nullable();
            $table->decimal('route_empty_km', 10, 2)->nullable();
            $table->decimal('toll_eur', 10, 2)->nullable();
            $table->unsignedSmallInteger('route_missing')->default(0);
            $table->boolean('route_error')->default(false);
            $table->text('rates')->nullable(); // JSON [{valid_from, rate_km, rate_km_at}]
            $table->timestamps();

            $table->unique(['vehicle_plate', 'cargo_week']);
        });
    }

    public function down(): void
    {
        Schema::drop('cargo_week_summaries');
    }
};
