<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('patient_histories') && ! Schema::hasColumn('patient_histories', 'created_by')) {
            Schema::table('patient_histories', function (Blueprint $table): void {
                $table->unsignedBigInteger('created_by')->nullable();
                $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            });

            DB::table('patient_histories')
                ->whereNull('created_by')
                ->update([
                    'created_by' => DB::raw('(SELECT patients.created_by FROM patients INNER JOIN users ON users.id = patients.created_by WHERE patients.patient_id = patient_histories.patient_id)'),
                ]);
        }

        if (Schema::hasTable('telemedicine_requests')) {
            Schema::table('telemedicine_requests', function (Blueprint $table): void {
                if (! Schema::hasColumn('telemedicine_requests', 'origin')) {
                    $table->string('origin', 40)->default('legacy');
                }
                if (! Schema::hasColumn('telemedicine_requests', 'hospital_report_text')) {
                    $table->text('hospital_report_text')->nullable();
                }
                if (! Schema::hasColumn('telemedicine_requests', 'next_appointment_date')) {
                    $table->date('next_appointment_date')->nullable();
                }
                if (! Schema::hasColumn('telemedicine_requests', 'coordinator_scheduled_at')) {
                    $table->timestamp('coordinator_scheduled_at')->nullable();
                }
                if (! Schema::hasColumn('telemedicine_requests', 'telemedicine_coordinator_id')) {
                    $table->unsignedBigInteger('telemedicine_coordinator_id')->nullable();
                    $table->foreign('telemedicine_coordinator_id')
                        ->references('id')->on('users')->nullOnDelete();
                }
            });

            Schema::table('telemedicine_requests', function (Blueprint $table): void {
                $table->index(['origin', 'status'], 'telemedicine_origin_status_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('telemedicine_requests')) {
            Schema::table('telemedicine_requests', function (Blueprint $table): void {
                $table->dropIndex('telemedicine_origin_status_idx');
                if (Schema::hasColumn('telemedicine_requests', 'telemedicine_coordinator_id')) {
                    $table->dropForeign(['telemedicine_coordinator_id']);
                }
                $columns = array_values(array_filter([
                    'origin',
                    'hospital_report_text',
                    'next_appointment_date',
                    'coordinator_scheduled_at',
                    'telemedicine_coordinator_id',
                ], fn (string $column): bool => Schema::hasColumn('telemedicine_requests', $column)));
                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }

        if (Schema::hasTable('patient_histories') && Schema::hasColumn('patient_histories', 'created_by')) {
            Schema::table('patient_histories', function (Blueprint $table): void {
                $table->dropForeign(['created_by']);
                $table->dropColumn('created_by');
            });
        }
    }
};
