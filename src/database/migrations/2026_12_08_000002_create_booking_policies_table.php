<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_policies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('property_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->text('description')->nullable();
            // null = non-refundable: the cancellation penalty always applies.
            $table->unsignedSmallInteger('free_cancellation_days')->nullable();
            $table->string('cancellation_penalty_type', 20)->default('first_night');
            $table->unsignedTinyInteger('cancellation_penalty_percent')->nullable();
            $table->string('no_show_penalty_type', 20)->default('first_night');
            $table->unsignedTinyInteger('no_show_penalty_percent')->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();

            $table->index(['property_id', 'is_default']);
        });

        Schema::table('reservations', function (Blueprint $table): void {
            $table->foreignId('booking_policy_id')->nullable()->after('notes')->constrained('booking_policies')->nullOnDelete();
            // Terms as sold. Later policy edits never change what an existing booking owes.
            $table->json('policy_snapshot')->nullable()->after('booking_policy_id');
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('booking_policy_id');
            $table->dropColumn('policy_snapshot');
        });

        Schema::dropIfExists('booking_policies');
    }
};
