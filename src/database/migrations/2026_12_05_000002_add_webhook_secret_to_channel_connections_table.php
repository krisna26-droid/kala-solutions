<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('channel_connections', 'webhook_secret_encrypted')) {
            Schema::table('channel_connections', function (Blueprint $table) {
                $table->text('webhook_secret_encrypted')->nullable()->after('credentials_encrypted');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('channel_connections', 'webhook_secret_encrypted')) {
            Schema::table('channel_connections', function (Blueprint $table) {
                $table->dropColumn('webhook_secret_encrypted');
            });
        }
    }
};
