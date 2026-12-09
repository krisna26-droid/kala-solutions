<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A folio dedicated to one booked room (group billed per room). Null = shared/master folio.
        Schema::table('folios', function (Blueprint $table): void {
            $table->foreignId('reservation_room_id')->nullable()->after('reservation_id')
                ->constrained('reservation_rooms')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('folios', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('reservation_room_id');
        });
    }
};
