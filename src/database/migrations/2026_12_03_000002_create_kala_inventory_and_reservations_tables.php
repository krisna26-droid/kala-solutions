<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('room_types', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('property_id')->constrained('properties')->cascadeOnDelete();
            $table->string('code', 24);
            $table->string('name', 120);
            $table->unsignedTinyInteger('max_occupancy')->default(2);
            $table->bigInteger('base_rate_minor');
            $table->char('currency_code', 3)->default('IDR');
            $table->timestamps();

            $table->unique(['property_id', 'code']);
            $table->index(['tenant_id', 'property_id']);
        });

        Schema::create('rooms', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('property_id')->constrained('properties')->cascadeOnDelete();
            $table->foreignId('room_type_id')->constrained('room_types')->cascadeOnDelete();
            $table->string('room_number', 24);
            $table->string('floor', 24)->nullable();
            $table->string('housekeeping_status', 20)->default('clean');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['property_id', 'room_number']);
            $table->index(['tenant_id', 'property_id', 'room_type_id']);
        });

        Schema::create('room_type_daily_inventory', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('property_id')->constrained('properties')->cascadeOnDelete();
            $table->foreignId('room_type_id')->constrained('room_types')->cascadeOnDelete();
            $table->date('stay_date');
            $table->unsignedSmallInteger('total_rooms')->default(0);
            $table->unsignedSmallInteger('ooo_rooms')->default(0);
            $table->unsignedSmallInteger('booked_count')->default(0);
            $table->timestamps();

            $table->unique(['property_id', 'room_type_id', 'stay_date'], 'uq_rt_daily_inv');
            $table->index(['tenant_id', 'property_id', 'stay_date']);
        });

        Schema::create('daily_rates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('property_id')->constrained('properties')->cascadeOnDelete();
            $table->foreignId('room_type_id')->constrained('room_types')->cascadeOnDelete();
            $table->date('stay_date');
            $table->bigInteger('rate_minor');
            $table->char('currency_code', 3)->default('IDR');
            $table->timestamps();

            $table->unique(['property_id', 'room_type_id', 'stay_date'], 'uq_daily_rates');
            $table->index(['tenant_id', 'property_id', 'stay_date']);
        });

        Schema::create('guests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('uuid')->unique();
            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->string('email', 160)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('doc_type', 32)->nullable();
            $table->char('issuing_country', 2)->nullable();
            $table->text('id_number_encrypted')->nullable();
            $table->char('id_number_hash', 64)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'id_number_hash']);
            $table->index(['tenant_id', 'email']);
        });

        Schema::create('reservations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('property_id')->constrained('properties')->cascadeOnDelete();
            $table->string('confirmation_code', 32);
            $table->foreignId('primary_guest_id')->constrained('guests')->restrictOnDelete();
            $table->string('status', 24)->default('confirmed');
            $table->date('check_in_date');
            $table->date('check_out_date');
            $table->char('currency_code', 3)->default('IDR');
            $table->bigInteger('estimated_total_minor')->default(0);
            $table->string('source', 40)->default('direct');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['property_id', 'confirmation_code']);
            $table->index(['tenant_id', 'property_id', 'check_in_date', 'check_out_date'], 'idx_res_dates');
        });

        Schema::create('reservation_rooms', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('property_id')->constrained('properties')->cascadeOnDelete();
            $table->foreignId('reservation_id')->constrained('reservations')->cascadeOnDelete();
            $table->foreignId('room_type_id')->constrained('room_types')->restrictOnDelete();
            $table->foreignId('room_id')->nullable()->constrained('rooms')->restrictOnDelete();
            $table->date('check_in_date');
            $table->date('check_out_date');
            $table->string('status', 20)->default('active');
            $table->timestamps();

            $table->index(['tenant_id', 'property_id', 'room_type_id']);
        });

        Schema::create('reservation_guests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('reservation_id')->constrained('reservations')->cascadeOnDelete();
            $table->foreignId('reservation_room_id')->nullable()->constrained('reservation_rooms')->cascadeOnDelete();
            $table->foreignId('guest_id')->constrained('guests')->restrictOnDelete();
            $table->boolean('is_primary')->default(false);
            $table->timestamps();

            $table->unique(['reservation_id', 'guest_id']);
        });

        Schema::create('room_nights', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('property_id')->constrained('properties')->cascadeOnDelete();
            $table->foreignId('room_id')->constrained('rooms')->cascadeOnDelete();
            $table->date('stay_date');
            $table->string('block_type', 20)->default('reservation'); // reservation | ooo
            $table->foreignId('reservation_room_id')->nullable()->constrained('reservation_rooms')->cascadeOnDelete();
            $table->unsignedBigInteger('maintenance_ticket_id')->nullable();
            $table->timestamps();

            // Hard database-level anti-double-booking & OOO assignment guard
            $table->unique(['property_id', 'room_id', 'stay_date'], 'uq_room_nights_guard');
            $table->index(['tenant_id', 'property_id', 'stay_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('room_nights');
        Schema::dropIfExists('reservation_guests');
        Schema::dropIfExists('reservation_rooms');
        Schema::dropIfExists('reservations');
        Schema::dropIfExists('guests');
        Schema::dropIfExists('daily_rates');
        Schema::dropIfExists('room_type_daily_inventory');
        Schema::dropIfExists('rooms');
        Schema::dropIfExists('room_types');
    }
};
