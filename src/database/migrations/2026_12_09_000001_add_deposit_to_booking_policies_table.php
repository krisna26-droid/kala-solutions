<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('booking_policies', function (Blueprint $table): void {
            // full_stay keeps today's behaviour: the booking engine collects the whole stay up front.
            $table->string('deposit_type', 20)->default('full_stay')->after('no_show_penalty_percent');
            $table->unsignedTinyInteger('deposit_percent')->nullable()->after('deposit_type');
        });
    }

    public function down(): void
    {
        Schema::table('booking_policies', function (Blueprint $table): void {
            $table->dropColumn(['deposit_type', 'deposit_percent']);
        });
    }
};
