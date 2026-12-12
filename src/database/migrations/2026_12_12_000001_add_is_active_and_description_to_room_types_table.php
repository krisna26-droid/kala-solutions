<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every existing room type stays on sale; a manager switches one off from Rates & Inventory.
        Schema::table('room_types', function (Blueprint $table): void {
            $table->text('description')->nullable()->after('name');
            $table->boolean('is_active')->default(true)->after('currency_code');
        });
    }

    public function down(): void
    {
        Schema::table('room_types', function (Blueprint $table): void {
            $table->dropColumn(['description', 'is_active']);
        });
    }
};
