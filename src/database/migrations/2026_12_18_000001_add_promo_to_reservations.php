<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * C8.2b: the promo code a booking was made with, and a copy of it (code, name, discount and the
 * amount taken off the room price) so later edits to the code never change the booking.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $table): void {
            $table->foreignId('promo_code_id')->nullable()->after('policy_snapshot')
                ->constrained('promo_codes')->nullOnDelete();
            $table->json('promo_snapshot')->nullable()->after('promo_code_id');
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('promo_code_id');
            $table->dropColumn('promo_snapshot');
        });
    }
};
