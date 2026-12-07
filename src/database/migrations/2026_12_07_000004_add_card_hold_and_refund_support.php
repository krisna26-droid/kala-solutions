<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card holds (pre-authorization + manual capture) and refunds for Xendit Payments API v3.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_transactions', function (Blueprint $table): void {
            // automatic: classic invoice/payment link; manual: card hold captured later.
            $table->string('capture_method', 10)->default('automatic')->after('status');
            // deposit (incidentals at check-in) | guarantee (booking guarantee) | payment
            $table->string('purpose', 20)->default('payment')->after('capture_method');
            $table->string('provider_session_id', 100)->nullable()->after('provider_payment_id');
            $table->string('provider_payment_request_id', 100)->nullable()->after('provider_session_id');
            $table->unsignedBigInteger('authorized_amount_minor')->default(0)->after('amount_minor');
            $table->unsignedBigInteger('captured_amount_minor')->default(0)->after('authorized_amount_minor');
            $table->unsignedBigInteger('refunded_amount_minor')->default(0)->after('captured_amount_minor');
            $table->timestamp('authorized_at')->nullable()->after('paid_at');
            $table->timestamp('authorization_expires_at')->nullable()->after('authorized_at');
            $table->timestamp('captured_at')->nullable()->after('authorization_expires_at');
            $table->timestamp('canceled_at')->nullable()->after('captured_at');

            $table->index('provider_session_id');
            $table->index('provider_payment_request_id');
            $table->index(['status', 'authorization_expires_at']);
        });

        Schema::create('payment_refunds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('property_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payment_transaction_id')->constrained('payment_transactions')->restrictOnDelete();
            $table->string('provider', 30);
            $table->string('reference_id', 64)->unique();
            $table->string('provider_refund_id', 100)->nullable()->index();
            $table->unsignedBigInteger('amount_minor');
            $table->string('currency', 3);
            $table->string('reason', 255);
            $table->string('status', 20)->default('pending'); // pending | succeeded | failed
            $table->string('failure_code', 100)->nullable();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('folio_entry_id')->nullable();
            $table->timestamp('succeeded_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['payment_transaction_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_refunds');

        Schema::table('payment_transactions', function (Blueprint $table): void {
            $table->dropIndex(['provider_session_id']);
            $table->dropIndex(['provider_payment_request_id']);
            $table->dropIndex(['status', 'authorization_expires_at']);
            $table->dropColumn([
                'capture_method', 'purpose', 'provider_session_id', 'provider_payment_request_id',
                'authorized_amount_minor', 'captured_amount_minor', 'refunded_amount_minor',
                'authorized_at', 'authorization_expires_at', 'captured_at', 'canceled_at',
            ]);
        });
    }
};
