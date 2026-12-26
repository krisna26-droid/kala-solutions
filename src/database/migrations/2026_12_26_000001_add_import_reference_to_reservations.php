<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The reservation number a booking had in the system it was imported from (Cloudbeds), so the
 * same export can be imported again without booking anything twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $table): void {
            $table->string('import_reference', 64)->nullable()->after('confirmation_code');
            $table->unique(['property_id', 'import_reference'], 'reservations_property_import_reference_unique');
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table): void {
            $table->dropUnique('reservations_property_import_reference_unique');
            $table->dropColumn('import_reference');
        });
    }
};
