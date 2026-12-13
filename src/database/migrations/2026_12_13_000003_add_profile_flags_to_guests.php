<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * C5.2: flags staff keep on a guest. The blacklist warns at the desk; it blocks nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guests', function (Blueprint $table): void {
            $table->boolean('is_vip')->default(false);
            $table->boolean('is_blacklisted')->default(false);
            $table->string('blacklist_reason', 255)->nullable();
            $table->text('preferences')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('guests', function (Blueprint $table): void {
            $table->dropColumn(['is_vip', 'is_blacklisted', 'blacklist_reason', 'preferences']);
        });
    }
};
