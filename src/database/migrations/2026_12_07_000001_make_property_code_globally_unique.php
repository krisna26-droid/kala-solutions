<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Property codes are used as public identifiers in /book/{code},
 * /webhooks/payments/{provider}/{code} and /webhooks/ota/{channel}/{code}.
 * They were only unique per tenant, so a lookup by code could resolve to
 * another tenant's property. This makes them globally unique.
 *
 * Existing duplicates are NOT renamed automatically: renaming would silently
 * break booking/webhook URLs already registered with guests, Xendit, Flywire
 * and OTAs. The migration aborts and lists them so an operator can decide.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Lookups were already case-insensitive, so normalising is behaviour-preserving.
        DB::table('properties')->update(['code' => DB::raw('UPPER(TRIM(code))')]);

        $duplicates = DB::table('properties')
            ->select('code', DB::raw('COUNT(*) as total'), DB::raw('GROUP_CONCAT(CONCAT(id, ":tenant=", tenant_id)) as owners'))
            ->groupBy('code')
            ->having('total', '>', 1)
            ->get();

        if ($duplicates->isNotEmpty()) {
            $details = $duplicates
                ->map(fn ($row) => "{$row->code} [{$row->owners}]")
                ->implode('; ');

            throw new RuntimeException(
                'Cannot make properties.code globally unique; duplicate codes exist: '
                . $details
                . '. Rename the conflicting properties (and update their booking/webhook URLs) before migrating.'
            );
        }

        Schema::table('properties', function (Blueprint $table): void {
            $table->unique('code', 'properties_code_global_unique');
        });
    }

    public function down(): void
    {
        Schema::table('properties', function (Blueprint $table): void {
            $table->dropUnique('properties_code_global_unique');
        });
    }
};
