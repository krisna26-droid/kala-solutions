<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The price each booked night was sold at. Night Audit posts this instead of the current daily rate.
        Schema::create('reservation_room_rates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('property_id')->constrained('properties')->cascadeOnDelete();
            $table->foreignId('reservation_room_id')->constrained('reservation_rooms')->cascadeOnDelete();
            $table->date('stay_date');
            $table->unsignedBigInteger('rate_minor');
            $table->timestamps();

            $table->unique(['reservation_room_id', 'stay_date'], 'uq_reservation_room_rate_night');
            $table->index(['tenant_id', 'property_id', 'stay_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservation_room_rates');
    }
};
