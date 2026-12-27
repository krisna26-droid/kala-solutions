<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The hotel's own grouping of items (Surf Session, Rental, Merchandise...) and its SKU, kept next
 * to the fixed category that decides which taxes apply.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalog_items', function (Blueprint $table): void {
            $table->string('group_name', 60)->nullable()->after('category');
            $table->string('sku', 40)->nullable()->after('code');
            $table->index(['property_id', 'group_name']);
            // Several items may have no SKU; a SKU that is given is unique within the property.
            $table->unique(['property_id', 'sku']);
        });
    }

    public function down(): void
    {
        Schema::table('catalog_items', function (Blueprint $table): void {
            $table->dropUnique(['property_id', 'sku']);
            $table->dropIndex(['property_id', 'group_name']);
            $table->dropColumn(['group_name', 'sku']);
        });
    }
};
