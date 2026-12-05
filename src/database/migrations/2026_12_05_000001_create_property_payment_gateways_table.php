<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('property_payment_gateways')) {
            return;
        }

        Schema::create('property_payment_gateways', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('property_id')->constrained('properties')->cascadeOnDelete();
            $table->string('provider', 32); // xendit | flywire
            $table->string('mode', 20)->default('simulated'); // simulated | sandbox | live
            $table->string('base_url', 255)->nullable();
            $table->text('secret_key_encrypted')->nullable();
            $table->text('webhook_token_encrypted')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['property_id', 'provider'], 'prop_pg_property_provider_unique');
            $table->index(['tenant_id', 'property_id', 'provider'], 'prop_pg_tenant_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('property_payment_gateways');
    }
};
