<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('property_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name', 100);
            $table->string('category', 30);
            $table->unsignedBigInteger('price_minor');
            $table->boolean('apply_taxes')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['property_id', 'code']);
            $table->index(['property_id', 'is_active', 'category']);
        });

        // Which catalog item a folio line sold, and how many; null for hand-typed charges.
        Schema::table('folio_entries', function (Blueprint $table): void {
            $table->foreignId('catalog_item_id')->nullable()->after('reservation_room_id')
                ->constrained('catalog_items')->nullOnDelete();
            $table->unsignedSmallInteger('quantity')->nullable()->after('catalog_item_id');
        });
    }

    public function down(): void
    {
        Schema::table('folio_entries', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('catalog_item_id');
            $table->dropColumn('quantity');
        });
        Schema::dropIfExists('catalog_items');
    }
};
