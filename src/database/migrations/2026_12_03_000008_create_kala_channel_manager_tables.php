<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('channel_connections')) {
            Schema::create('channel_connections', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('property_id')->constrained()->cascadeOnDelete();
                $table->string('channel_code', 40); // booking_com, expedia, agoda, airbnb, channex
                $table->string('name');
                $table->text('credentials_encrypted')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamp('last_synced_at')->nullable();
                $table->timestamps();

                $table->unique(['property_id', 'channel_code']);
                $table->index(['tenant_id', 'property_id', 'is_active']);
            });
        }

        if (! Schema::hasTable('channel_room_mappings')) {
            Schema::create('channel_room_mappings', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('property_id')->constrained()->cascadeOnDelete();
                $table->foreignId('channel_connection_id')->constrained()->cascadeOnDelete();
                $table->foreignId('room_type_id')->constrained()->cascadeOnDelete();
                $table->foreignId('rate_plan_id')->constrained()->cascadeOnDelete();
                $table->string('external_room_id', 80);
                $table->string('external_rate_id', 80);
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(
                    ['channel_connection_id', 'external_room_id', 'external_rate_id'],
                    'channel_mapping_ext_unique'
                );
            });
        }

        if (! Schema::hasTable('channel_sync_logs')) {
            Schema::create('channel_sync_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('property_id')->constrained()->cascadeOnDelete();
                $table->foreignId('channel_connection_id')->constrained()->cascadeOnDelete();
                $table->string('direction', 30); // push_ari, pull_reservation
                $table->string('external_event_id', 120)->nullable();
                $table->string('status', 30)->default('success'); // success, failed, duplicate_skipped
                $table->json('payload_snapshot')->nullable();
                $table->text('error_message')->nullable();
                $table->timestamp('processed_at');
                $table->timestamps();

                $table->unique(
                    ['channel_connection_id', 'direction', 'external_event_id'],
                    'channel_sync_idempotency_unique'
                );
                $table->index(['property_id', 'direction', 'processed_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('channel_sync_logs');
        Schema::dropIfExists('channel_room_mappings');
        Schema::dropIfExists('channel_connections');
    }
};
