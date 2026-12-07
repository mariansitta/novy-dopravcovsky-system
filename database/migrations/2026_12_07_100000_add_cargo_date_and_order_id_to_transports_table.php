<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Dátum výkonu a id objednávky z damaro (update-cargo) – radenie a zaradenie do týždňa ako v damaro cargo
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transports', function (Blueprint $table) {
            $table->unsignedBigInteger('order_id')->nullable()->after('transport_id');
            $table->date('cargo_date')->nullable()->after('cargo_week');
        });
    }

    public function down(): void
    {
        Schema::table('transports', function (Blueprint $table) {
            $table->dropColumn(['order_id', 'cargo_date']);
        });
    }
};
