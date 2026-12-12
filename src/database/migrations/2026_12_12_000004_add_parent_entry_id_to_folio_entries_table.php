<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The line a folio entry belongs to: a service charge or tax to its charge, a discount to
        // the charge it reduces, a discount's service charge or tax cut to the discount (C4.2).
        // Lines posted before this column stay unlinked.
        Schema::table('folio_entries', function (Blueprint $table): void {
            $table->foreignId('parent_entry_id')->nullable()->after('reversed_entry_id')
                ->constrained('folio_entries')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('folio_entries', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('parent_entry_id');
        });
    }
};
