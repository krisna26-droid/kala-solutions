<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Off by default so existing properties keep today's flow; owners switch it on in Settings.
        Schema::table('properties', function (Blueprint $table): void {
            $table->boolean('require_id_at_check_in')->default(false)->after('night_audit_hour');
        });
    }

    public function down(): void
    {
        Schema::table('properties', function (Blueprint $table): void {
            $table->dropColumn('require_id_at_check_in');
        });
    }
};
