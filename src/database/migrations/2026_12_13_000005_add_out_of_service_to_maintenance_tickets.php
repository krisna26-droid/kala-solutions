<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * C6.2b: out of service. While such a ticket is open the room stays on sale (inventory is not
 * touched, unlike out of order) but is not handed to a guest.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('maintenance_tickets', function (Blueprint $table): void {
            $table->boolean('out_of_service')->default(false)->after('blocks_room');
            $table->index(['property_id', 'out_of_service', 'status'], 'idx_mt_oos');
        });
    }

    public function down(): void
    {
        Schema::table('maintenance_tickets', function (Blueprint $table): void {
            $table->dropIndex('idx_mt_oos');
            $table->dropColumn('out_of_service');
        });
    }
};
