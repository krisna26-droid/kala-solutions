<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Existing plans keep their fixed price: no parent, nothing derived.
        Schema::table('rate_plans', function (Blueprint $table): void {
            $table->foreignId('parent_rate_plan_id')->nullable()->after('room_type_id')
                ->constrained('rate_plans')->nullOnDelete();
            // percent: basis points (-1000 = -10%); amount: minor units, may be negative.
            $table->string('derived_type', 10)->nullable()->after('parent_rate_plan_id');
            $table->bigInteger('derived_value')->nullable()->after('derived_type');
            $table->boolean('inherit_restrictions')->default(true)->after('derived_value');
        });
    }

    public function down(): void
    {
        Schema::table('rate_plans', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('parent_rate_plan_id');
            $table->dropColumn(['derived_type', 'derived_value', 'inherit_restrictions']);
        });
    }
};
