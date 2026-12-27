<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * House accounts: folios that belong to no stay (sales to people not staying, complimentary
 * items, staff purchases). A folio now belongs either to a reservation or to a house account.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('house_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('property_id')->constrained('properties')->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('notes', 500)->nullable();
            $table->string('status', 16)->default('open'); // open | closed
            $table->foreignId('opened_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'property_id', 'status']);
        });

        Schema::table('folios', function (Blueprint $table): void {
            $table->foreignId('reservation_id')->nullable()->change();
            $table->foreignId('house_account_id')->nullable()->after('reservation_id')->constrained('house_accounts')->restrictOnDelete();
            $table->unique(['house_account_id'], 'folios_house_account_unique');
        });
    }

    public function down(): void
    {
        // Their folios hold money that was really taken; rolling back must not lose it.
        if (DB::table('folios')->whereNotNull('house_account_id')->exists()) {
            throw new RuntimeException('House accounts have folios; move or remove them before rolling back.');
        }
        Schema::table('folios', function (Blueprint $table): void {
            $table->dropUnique('folios_house_account_unique');
            $table->dropConstrainedForeignId('house_account_id');
        });
        Schema::table('folios', function (Blueprint $table): void {
            $table->foreignId('reservation_id')->nullable(false)->change();
        });
        Schema::dropIfExists('house_accounts');
    }
};
