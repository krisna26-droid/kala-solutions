<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            if (Schema::hasTable('folio_entries')) {
                DB::statement("ALTER TABLE folio_entries MODIFY COLUMN entry_type VARCHAR(40) NOT NULL");
            }
            if (Schema::hasTable('reservations')) {
                DB::statement("ALTER TABLE reservations MODIFY COLUMN status VARCHAR(32) NOT NULL DEFAULT 'confirmed'");
            }
        }
    }

    public function down(): void
    {
        // Non-destructive
    }
};