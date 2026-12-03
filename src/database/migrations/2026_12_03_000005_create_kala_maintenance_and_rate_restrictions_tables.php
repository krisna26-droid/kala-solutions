<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('maintenance_tickets')) {
            Schema::create('maintenance_tickets', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('property_id')->constrained()->cascadeOnDelete();
                $table->foreignId('room_id')->constrained()->cascadeOnDelete();
                $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
                $table->string('title');
                $table->text('description')->nullable();
                $table->string('priority', 20)->default('medium'); // low, medium, high, urgent
                $table->string('status', 20)->default('open'); // open, in_progress, resolved, closed
                $table->boolean('blocks_room')->default(false);
                $table->date('ooo_start_date')->nullable();
                $table->date('ooo_end_date')->nullable();
                $table->timestamp('resolved_at')->nullable();
                $table->timestamps();

                $table->index(['tenant_id', 'property_id', 'status']);
                $table->index(['room_id', 'blocks_room', 'status']);
            });
        }

        if (! Schema::hasTable('rate_plans')) {
            Schema::create('rate_plans', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('property_id')->constrained()->cascadeOnDelete();
                $table->foreignId('room_type_id')->constrained()->cascadeOnDelete();
                $table->string('code', 50);
                $table->string('name');
                $table->string('meal_plan', 10)->default('RO'); // RO, BB, HB, FB, AI
                $table->unsignedBigInteger('base_rate_minor');
                $table->unsignedTinyInteger('base_occupancy')->default(2);
                $table->unsignedBigInteger('extra_person_rate_minor')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['property_id', 'code']);
            });
        }

        if (! Schema::hasTable('rate_restrictions')) {
            Schema::create('rate_restrictions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('property_id')->constrained()->cascadeOnDelete();
                $table->foreignId('rate_plan_id')->constrained()->cascadeOnDelete();
                $table->date('stay_date');
                $table->unsignedBigInteger('rate_override_minor')->nullable();
                $table->unsignedTinyInteger('min_los')->default(1);
                $table->unsignedTinyInteger('max_los')->nullable();
                $table->boolean('closed_to_arrival')->default(false);
                $table->boolean('closed_to_departure')->default(false);
                $table->boolean('stop_sell')->default(false);
                $table->timestamps();

                $table->unique(['rate_plan_id', 'stay_date']);
                $table->index(['property_id', 'stay_date']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('rate_restrictions');
        Schema::dropIfExists('rate_plans');
        Schema::dropIfExists('maintenance_tickets');
    }
};
