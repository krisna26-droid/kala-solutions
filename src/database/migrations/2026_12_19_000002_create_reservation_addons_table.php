<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * C8.2c: extras a guest booked with the stay, copied at booking time (name, how it is counted,
     * price, guests, tax treatment) so later catalog edits never change what was sold. Night Audit
     * posts them to the folio on the nights they belong to.
     */
    public function up(): void
    {
        Schema::create('reservation_addons', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('property_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reservation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('catalog_item_id')->nullable()->constrained('catalog_items')->nullOnDelete();
            $table->string('code', 30);
            $table->string('name', 100);
            $table->string('pricing', 30);
            $table->unsignedBigInteger('unit_price_minor');
            $table->unsignedSmallInteger('guests');
            $table->boolean('apply_taxes');
            $table->timestamps();

            $table->index('reservation_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservation_addons');
    }
};
