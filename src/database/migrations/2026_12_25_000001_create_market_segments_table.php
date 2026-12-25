<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Market segments: why a guest stays (leisure, corporate, group, ...), kept per property and apart from
 * the booking source. A reservation may carry one; switching a segment off never clears it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_segments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('property_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name', 100);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['property_id', 'code']);
            $table->index(['property_id', 'is_active']);
        });

        Schema::table('reservations', function (Blueprint $table): void {
            $table->foreignId('market_segment_id')->nullable()->after('source')
                ->constrained('market_segments')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('market_segment_id');
        });
        Schema::dropIfExists('market_segments');
    }
};
