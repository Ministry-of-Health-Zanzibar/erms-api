<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('referral_letters', function (Blueprint $table): void {
            $table->json('superseded_hospital')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('referral_letters', function (Blueprint $table): void {
            $table->dropColumn('superseded_hospital');
        });
    }
};
