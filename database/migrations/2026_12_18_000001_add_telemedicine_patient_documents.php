<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('patient_histories', function (Blueprint $table): void {
            $table->string('mri_file')->nullable();
        });
        Schema::table('patient_files', function (Blueprint $table): void {
            $table->foreignId('telemedicine_request_id')->nullable()->index()
                ->constrained('telemedicine_requests', 'telemedicine_request_id');
        });
    }

    public function down(): void
    {
        Schema::table('patient_files', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('telemedicine_request_id');
        });
        Schema::table('patient_histories', function (Blueprint $table): void {
            $table->dropColumn('mri_file');
        });
    }
};
