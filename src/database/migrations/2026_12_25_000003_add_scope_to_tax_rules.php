<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a tax or service charge applies. `applies_to` lists the kinds of charge ("room" and the
 * catalog item categories); null means every charge, as before. `excluded_sources` lists booking
 * sources whose room nights the rule is not charged on; null means none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tax_rules', function (Blueprint $table): void {
            $table->json('applies_to')->nullable()->after('is_inclusive');
            $table->json('excluded_sources')->nullable()->after('applies_to');
        });
    }

    public function down(): void
    {
        Schema::table('tax_rules', function (Blueprint $table): void {
            $table->dropColumn(['applies_to', 'excluded_sources']);
        });
    }
};
