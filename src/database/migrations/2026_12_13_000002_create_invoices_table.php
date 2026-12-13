<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Issued invoices (C4.4): numbered per property and year, frozen at issue, voided never deleted.
        Schema::create('invoices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('property_id')->constrained()->cascadeOnDelete();
            $table->foreignId('folio_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('sequence');
            $table->string('number', 60);
            $table->string('status', 10)->default('issued');
            $table->string('bill_to_type', 10);
            $table->string('bill_to_name', 150);
            $table->text('bill_to_address')->nullable();
            $table->string('bill_to_tax_id', 30)->nullable();
            $table->string('bill_to_email', 150)->nullable();
            $table->char('currency_code', 3);
            $table->bigInteger('total_minor');
            $table->bigInteger('paid_minor');
            $table->bigInteger('balance_minor');
            $table->json('document');
            $table->timestamp('issued_at');
            $table->foreignId('issued_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason', 200)->nullable();
            $table->timestamps();

            $table->unique(['property_id', 'number']);
            $table->unique(['property_id', 'year', 'sequence']);
            $table->index(['folio_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoices');
    }
};
