<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('guests')) {
            Schema::table('guests', function (Blueprint $table) {
                if (! Schema::hasColumn('guests', 'nationality_code')) {
                    $table->string('nationality_code', 2)->nullable();
                }
                if (! Schema::hasColumn('guests', 'passport_number_encrypted')) {
                    $table->text('passport_number_encrypted')->nullable();
                }
                if (! Schema::hasColumn('guests', 'passport_blind_index')) {
                    $table->string('passport_blind_index', 64)->nullable()->index();
                }
                if (! Schema::hasColumn('guests', 'visa_type')) {
                    $table->string('visa_type', 30)->nullable();
                }
                if (! Schema::hasColumn('guests', 'arrival_port')) {
                    $table->string('arrival_port', 80)->nullable();
                }
                if (! Schema::hasColumn('guests', 'arrival_date_indonesia')) {
                    $table->date('arrival_date_indonesia')->nullable();
                }
                if (! Schema::hasColumn('guests', 'anonymized_at')) {
                    $table->timestamp('anonymized_at')->nullable();
                }
            });
        }

        if (! Schema::hasTable('guest_documents')) {
            Schema::create('guest_documents', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('property_id')->constrained()->cascadeOnDelete();
                $table->foreignId('guest_id')->constrained()->cascadeOnDelete();
                $table->string('document_type', 30); // passport, ktp, kitas, visa
                $table->string('storage_disk', 30)->default('local');
                $table->string('storage_path')->nullable();
                $table->string('mime_type', 100)->default('application/octet-stream');
                $table->unsignedBigInteger('original_size_bytes')->default(0);
                $table->string('sha256_hash', 64);
                $table->timestamp('expires_at');
                $table->timestamp('purged_at')->nullable();
                $table->timestamps();

                $table->index(['tenant_id', 'guest_id']);
                $table->index(['purged_at', 'expires_at']);
            });
        }

        if (! Schema::hasTable('apoa_reports')) {
            Schema::create('apoa_reports', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('property_id')->constrained()->cascadeOnDelete();
                $table->date('report_date');
                $table->string('report_type', 20)->default('APOA'); // APOA, CAKRAWASI
                $table->unsignedInteger('foreign_guest_count')->default(0);
                $table->json('payload_snapshot');
                $table->timestamp('submitted_at')->nullable();
                $table->timestamps();

                $table->index(['property_id', 'report_date', 'report_type']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('apoa_reports');
        Schema::dropIfExists('guest_documents');
    }
};
