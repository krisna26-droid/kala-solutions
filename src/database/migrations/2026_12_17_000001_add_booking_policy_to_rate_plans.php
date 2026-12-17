<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * C8.1b: a rate plan may carry its own booking policy (for example a cheaper non-refundable plan).
 * Empty means the plan follows the property's default policy. Removing a policy sends its plans
 * back to the default instead of failing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rate_plans', function (Blueprint $table): void {
            $table->foreignId('booking_policy_id')->nullable()->after('is_active')
                ->constrained('booking_policies')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('rate_plans', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('booking_policy_id');
        });
    }
};
