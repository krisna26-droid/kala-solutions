<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Allotments: rooms of one type held for a wholesaler, agent or company over a range of nights, each
 * night released back to general sale a number of days before it. Reservations booked for the
 * contract holder point at the allotment and pick its rooms up.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('allotments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('property_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name', 100);
            $table->foreignId('room_type_id')->constrained('room_types')->restrictOnDelete();
            $table->date('start_date');
            $table->date('end_date');
            $table->unsignedSmallInteger('rooms');
            $table->unsignedSmallInteger('release_days')->default(0);
            $table->string('notes', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['property_id', 'code']);
            $table->index(['property_id', 'room_type_id', 'is_active', 'start_date', 'end_date'], 'allotments_holds_index');
        });

        Schema::table('reservations', function (Blueprint $table): void {
            $table->foreignId('allotment_id')->nullable()->after('market_segment_id')
                ->constrained('allotments')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('allotment_id');
        });
        Schema::dropIfExists('allotments');
    }
};
