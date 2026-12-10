<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Nett (prices include tax) or ++ (taxes added on top) is a property-wide choice:
        // the calculator cannot mix inclusive and exclusive rules on one charge.
        Schema::table('properties', function (Blueprint $table): void {
            $table->boolean('prices_include_tax')->default(false)->after('require_id_at_check_in');
        });

        // Folio line type, explicit instead of guessed from the code.
        Schema::table('tax_rules', function (Blueprint $table): void {
            $table->string('kind', 20)->default('tax')->after('name');
        });

        DB::table('tax_rules')->whereRaw('LOWER(code) LIKE ?', ['%svc%'])->update(['kind' => 'service_charge']);

        $inclusiveProperties = DB::table('tax_rules')->where('is_active', true)->where('is_inclusive', true)->distinct()->pluck('property_id');
        if ($inclusiveProperties->isNotEmpty()) {
            DB::table('properties')->whereIn('id', $inclusiveProperties)->update(['prices_include_tax' => true]);
        }
    }

    public function down(): void
    {
        Schema::table('tax_rules', function (Blueprint $table): void {
            $table->dropColumn('kind');
        });
        Schema::table('properties', function (Blueprint $table): void {
            $table->dropColumn('prices_include_tax');
        });
    }
};
