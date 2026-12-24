<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The property's stay rules shown to guests and staff: check-in and check-out times (local time of
 * the property, "HH:MM"), how late a guest may stay and the usual fee for it, children, pets and
 * free-text house rules.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('properties', function (Blueprint $table): void {
            $table->string('check_in_time', 5)->default('14:00')->after('night_audit_hour');
            $table->string('check_out_time', 5)->default('12:00')->after('check_in_time');
            $table->string('late_check_out_until', 5)->nullable()->after('check_out_time');
            $table->unsignedBigInteger('late_check_out_fee_minor')->nullable()->after('late_check_out_until');
            $table->boolean('children_allowed')->default(true)->after('late_check_out_fee_minor');
            $table->boolean('pets_allowed')->default(false)->after('children_allowed');
            $table->text('house_rules')->nullable()->after('pets_allowed');
        });
    }

    public function down(): void
    {
        Schema::table('properties', function (Blueprint $table): void {
            $table->dropColumn([
                'check_in_time',
                'check_out_time',
                'late_check_out_until',
                'late_check_out_fee_minor',
                'children_allowed',
                'pets_allowed',
                'house_rules',
            ]);
        });
    }
};
