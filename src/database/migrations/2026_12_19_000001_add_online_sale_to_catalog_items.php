<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** C8.2c: which catalog items the booking engine offers, how they are priced there, and what the guest reads. */
    public function up(): void
    {
        Schema::table('catalog_items', function (Blueprint $table): void {
            $table->boolean('sold_online')->default(false)->after('is_active');
            $table->string('online_pricing', 30)->default('per_stay')->after('sold_online');
            $table->string('description', 300)->nullable()->after('online_pricing');
        });
    }

    public function down(): void
    {
        Schema::table('catalog_items', function (Blueprint $table): void {
            $table->dropColumn(['sold_online', 'online_pricing', 'description']);
        });
    }
};
