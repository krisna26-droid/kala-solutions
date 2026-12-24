<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notes the property sends on its own: one a few days before arrival and a thank-you after the
 * stay, each with the property's own message. Both start switched off.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('properties', function (Blueprint $table): void {
            $table->boolean('pre_arrival_email_enabled')->default(false)->after('house_rules');
            $table->unsignedTinyInteger('pre_arrival_days')->default(2)->after('pre_arrival_email_enabled');
            $table->text('pre_arrival_message')->nullable()->after('pre_arrival_days');
            $table->boolean('post_stay_email_enabled')->default(false)->after('pre_arrival_message');
            $table->text('post_stay_message')->nullable()->after('post_stay_email_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('properties', function (Blueprint $table): void {
            $table->dropColumn([
                'pre_arrival_email_enabled',
                'pre_arrival_days',
                'pre_arrival_message',
                'post_stay_email_enabled',
                'post_stay_message',
            ]);
        });
    }
};
