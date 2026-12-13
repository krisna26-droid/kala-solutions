<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What invoices and receipts print about the property (C4.3). All optional: without them the
        // document falls back to the property's name.
        Schema::table('properties', function (Blueprint $table): void {
            $table->string('legal_name', 150)->nullable()->after('name');
            $table->text('address')->nullable()->after('legal_name');
            $table->string('phone', 40)->nullable()->after('address');
            $table->string('billing_email', 150)->nullable()->after('phone');
            $table->string('tax_id', 30)->nullable()->after('billing_email');
            $table->text('invoice_footer')->nullable()->after('tax_id');
            $table->string('logo_path')->nullable()->after('invoice_footer');
        });
    }

    public function down(): void
    {
        Schema::table('properties', function (Blueprint $table): void {
            $table->dropColumn(['legal_name', 'address', 'phone', 'billing_email', 'tax_id', 'invoice_footer', 'logo_path']);
        });
    }
};
