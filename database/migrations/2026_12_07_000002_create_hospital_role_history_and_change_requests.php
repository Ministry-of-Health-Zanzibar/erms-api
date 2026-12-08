<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hospital_role_changes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('user_name');
            $table->unsignedBigInteger('hospital_id')->index();
            $table->string('hospital_name');
            $table->unsignedBigInteger('previous_role_id')->nullable();
            $table->string('previous_role_name')->nullable();
            $table->unsignedBigInteger('new_role_id')->nullable();
            $table->string('new_role_name')->nullable();
            $table->unsignedBigInteger('changed_by')->nullable()->index();
            $table->string('changed_by_name')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestampTz('created_at')->useCurrent()->index();
        });

        Schema::create('hospital_change_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('current_hospital_id')->nullable()->index();
            $table->string('current_hospital_name');
            $table->unsignedBigInteger('requested_hospital_id')->nullable()->index();
            $table->string('requested_hospital_name');
            $table->text('reason');
            $table->string('status', 20)->default('pending')->index();
            $table->unsignedBigInteger('reviewed_by')->nullable()->index();
            $table->string('reviewed_by_name')->nullable();
            $table->text('review_note')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hospital_change_requests');
        Schema::dropIfExists('hospital_role_changes');
    }
};
