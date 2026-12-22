<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The rate plan a room was sold on through the booking engine, so a later change of dates can be
 * priced on the same plan. Empty for bookings made by staff or channels, and for older bookings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservation_rooms', function (Blueprint $table): void {
            $table->foreignId('rate_plan_id')->nullable()->after('room_id')
                ->constrained('rate_plans')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('reservation_rooms', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('rate_plan_id');
        });
    }
};
