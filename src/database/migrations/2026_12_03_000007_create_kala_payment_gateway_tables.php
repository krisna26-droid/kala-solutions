<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payment_transactions')) {
            Schema::create('payment_transactions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('property_id')->constrained()->cascadeOnDelete();
                $table->unsignedBigInteger('folio_id')->nullable()->index();
                $table->string('provider', 30); // xendit, flywire
                $table->string('external_reference', 100);
                $table->string('provider_payment_id', 100)->nullable()->index();
                $table->unsignedBigInteger('amount_minor');
                $table->string('currency', 3)->default('IDR');
                $table->string('status', 30)->default('pending'); // pending, paid, expired, failed, refunded
                $table->string('checkout_url', 500)->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('paid_at')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->unique(['provider', 'external_reference']);
                $table->index(['tenant_id', 'property_id', 'status']);
            });
        }

        if (! Schema::hasTable('payment_webhook_events')) {
            Schema::create('payment_webhook_events', function (Blueprint $table) {
                $table->id();
                $table->string('provider', 30);
                $table->string('event_id', 120);
                $table->string('payload_hash', 64);
                $table->string('status', 30)->default('processed');
                $table->timestamp('processed_at');
                $table->timestamps();

                $table->unique(['provider', 'event_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_webhook_events');
        Schema::dropIfExists('payment_transactions');
    }
};
