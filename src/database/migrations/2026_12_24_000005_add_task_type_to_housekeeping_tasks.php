<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What kind of cleaning a task is: turnover (the guest left), stayover (the guest stays on) or
 * manual (handed out by the desk). Earlier checkout tasks are recognised by their note.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('housekeeping_tasks', function (Blueprint $table): void {
            $table->string('task_type', 20)->default('manual')->after('reservation_id');
            $table->index(['property_id', 'business_date', 'task_type'], 'idx_hk_tasks_type');
        });

        DB::table('housekeeping_tasks')->where('notes', 'like', 'Checkout turnover%')->update(['task_type' => 'turnover']);
    }

    public function down(): void
    {
        Schema::table('housekeeping_tasks', function (Blueprint $table): void {
            $table->dropIndex('idx_hk_tasks_type');
            $table->dropColumn('task_type');
        });
    }
};
