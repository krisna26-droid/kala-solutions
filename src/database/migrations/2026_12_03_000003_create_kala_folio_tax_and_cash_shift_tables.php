<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('tax_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('property_id')->constrained('properties')->cascadeOnDelete();
            $table->string('code', 24);
            $table->string('name', 100);
            $table->unsignedInteger('rate_bps'); // Basis points: 1000 = 10.00%
            $table->unsignedTinyInteger('calculation_order')->default(1);
            $table->boolean('is_compound')->default(false); // true = tax-on-previous-charge (e.g. Bali PB1 on Service)
            $table->boolean('is_inclusive')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['property_id', 'code']);
            $table->index(['tenant_id', 'property_id', 'calculation_order'], 'idx_tax_order');
        });

        Schema::create('cash_shifts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('property_id')->constrained('properties')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->date('business_date');
            $table->string('status', 16)->default('open'); // open | closed
            $table->bigInteger('opening_cash_minor')->default(0);
            $table->bigInteger('expected_cash_minor')->nullable();
            $table->bigInteger('actual_cash_minor')->nullable();
            $table->bigInteger('variance_minor')->nullable();
            $table->timestamp('opened_at')->useCurrent();
            $table->timestamp('closed_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'property_id', 'status']);
        });

        Schema::create('folios', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('property_id')->constrained('properties')->cascadeOnDelete();
            $table->foreignId('reservation_id')->constrained('reservations')->cascadeOnDelete();
            $table->string('folio_number', 40);
            $table->char('currency_code', 3)->default('IDR');
            $table->string('status', 20)->default('open'); // open | settled | closed
            $table->timestamps();

            $table->unique(['property_id', 'folio_number']);
            $table->index(['tenant_id', 'reservation_id']);
        });

        Schema::create('folio_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('property_id')->constrained('properties')->cascadeOnDelete();
            $table->foreignId('folio_id')->constrained('folios')->cascadeOnDelete();
            $table->foreignId('reservation_room_id')->nullable()->constrained('reservation_rooms')->nullOnDelete();
            $table->date('business_date');
            $table->string('entry_type', 32); // room_charge | service_charge | tax | payment_cash | payment_edc | reversal
            $table->string('description', 200);
            $table->bigInteger('amount_minor'); // + charge (debit), - payment/credit/reversal
            $table->char('currency_code', 3)->default('IDR');
            $table->foreignId('reversed_entry_id')->nullable()->constrained('folio_entries')->restrictOnDelete();
            $table->foreignId('cash_shift_id')->nullable()->constrained('cash_shifts')->restrictOnDelete();
            $table->string('idempotency_key', 120)->nullable();
            $table->foreignId('posted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['folio_id', 'idempotency_key'], 'uq_folio_idempotency');
            $table->unique(['reversed_entry_id'], 'uq_folio_single_reversal');
            $table->index(['tenant_id', 'folio_id', 'business_date']);
        });

        Schema::create('night_audit_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('property_id')->constrained('properties')->cascadeOnDelete();
            $table->date('business_date');
            $table->foreignId('run_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('mode', 16)->default('manual'); // manual | auto
            $table->unsignedInteger('room_nights_posted')->default(0);
            $table->unsignedInteger('no_shows_marked')->default(0);
            $table->timestamp('completed_at')->useCurrent();
            $table->timestamps();

            $table->unique(['property_id', 'business_date'], 'uq_night_audit_prop_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('night_audit_runs');
        Schema::dropIfExists('folio_entries');
        Schema::dropIfExists('folios');
        Schema::dropIfExists('cash_shifts');
        Schema::dropIfExists('tax_rules');
    }
};
