<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every email sent to a guest and whether it went out: sent, failed (with the mail server's
 * answer) or log_only (the server is set to write mail to its log, so nothing reached the guest).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guest_emails', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('property_id')->constrained('properties')->cascadeOnDelete();
            $table->foreignId('reservation_id')->nullable()->constrained('reservations')->nullOnDelete();
            $table->foreignId('guest_id')->nullable()->constrained('guests')->nullOnDelete();
            $table->string('kind', 30);
            $table->string('recipient', 190);
            $table->string('subject', 255);
            $table->string('status', 20);
            $table->string('error', 500)->nullable();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['reservation_id', 'created_at']);
            $table->index(['property_id', 'kind', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guest_emails');
    }
};
