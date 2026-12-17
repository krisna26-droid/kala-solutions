<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * C8.2a: promo codes for the booking engine. A code takes a percentage or a fixed amount off the
 * stay and may be limited to a booking window, arrival dates, a minimum stay, a number of uses and
 * some rate plans (null means every plan).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promo_codes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('property_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name', 100);
            $table->string('discount_type', 10); // percent | amount
            $table->unsignedBigInteger('discount_value'); // whole percent, or minor units off the stay
            $table->date('bookable_from')->nullable();
            $table->date('bookable_until')->nullable();
            $table->date('stay_from')->nullable();
            $table->date('stay_until')->nullable();
            $table->unsignedSmallInteger('min_nights')->nullable();
            $table->unsignedInteger('max_uses')->nullable();
            $table->unsignedInteger('times_used')->default(0);
            $table->json('rate_plan_ids')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['property_id', 'code']);
            $table->index(['property_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promo_codes');
    }
};
