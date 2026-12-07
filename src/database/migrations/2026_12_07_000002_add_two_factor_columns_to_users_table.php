<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * two_factor_confirmed_at already exists (2026_12_03_000001_create_kala_tenancy_core_tables).
 * Each column is guarded because MySQL DDL is not transactional: a partially applied run
 * must be safe to re-run.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'two_factor_secret')) {
            Schema::table('users', function (Blueprint $table): void {
                // TOTP secret, encrypted with APP_KEY (model cast). Set only after confirmation.
                $table->text('two_factor_secret')->nullable()->after('password');
            });
        }

        if (! Schema::hasColumn('users', 'two_factor_recovery_codes')) {
            Schema::table('users', function (Blueprint $table): void {
                // SHA-256 hashes of single-use recovery codes, encrypted (model cast).
                $table->text('two_factor_recovery_codes')->nullable()->after('two_factor_secret');
            });
        }

        if (! Schema::hasColumn('users', 'two_factor_last_used_step')) {
            Schema::table('users', function (Blueprint $table): void {
                // Last accepted TOTP time-step; codes at or before it are rejected (replay protection).
                $table->unsignedBigInteger('two_factor_last_used_step')->nullable()->after('two_factor_confirmed_at');
            });
        }
    }

    public function down(): void
    {
        $columns = array_values(array_filter(
            ['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_used_step'],
            static fn (string $column): bool => Schema::hasColumn('users', $column),
        ));

        if ($columns !== []) {
            Schema::table('users', function (Blueprint $table) use ($columns): void {
                $table->dropColumn($columns);
            });
        }
    }
};
