<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hospital_roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('normalized_name', 64)->unique();
            $table->timestamps();
        });

        Schema::table('hospital_user', function (Blueprint $table): void {
            $table->unsignedBigInteger('hospital_role_id')->nullable()->after('hospital_id');
        });

        $legacyRoles = DB::table('hospital_user')->whereNotNull('role')->distinct()->pluck('role');

        foreach ($legacyRoles as $legacyRole) {
            $name = preg_replace('/\s+/u', ' ', trim((string) $legacyRole));
            if ($name === '') {
                continue;
            }

            $normalizedName = hash('sha256', mb_strtolower($name));
            $hospitalRoleId = DB::table('hospital_roles')->where('normalized_name', $normalizedName)->value('id');

            if (! $hospitalRoleId) {
                $hospitalRoleId = DB::table('hospital_roles')->insertGetId([
                    'name' => $name,
                    'normalized_name' => $normalizedName,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('hospital_user')->where('role', $legacyRole)->update(['hospital_role_id' => $hospitalRoleId]);
        }

        Schema::table('hospital_user', function (Blueprint $table): void {
            $table->foreign('hospital_role_id')->references('id')->on('hospital_roles')->nullOnDelete();
        });

        Schema::table('hospital_user', function (Blueprint $table): void {
            $table->dropColumn('role');
        });
    }

    public function down(): void
    {
        Schema::table('hospital_user', function (Blueprint $table): void {
            $table->string('role')->nullable();
        });

        $assignments = DB::table('hospital_user')
            ->join('hospital_roles', 'hospital_roles.id', '=', 'hospital_user.hospital_role_id')
            ->select('hospital_user.id', 'hospital_roles.name')
            ->get();

        foreach ($assignments as $assignment) {
            DB::table('hospital_user')->where('id', $assignment->id)->update(['role' => $assignment->name]);
        }

        Schema::table('hospital_user', function (Blueprint $table): void {
            $table->dropForeign(['hospital_role_id']);
            $table->dropColumn('hospital_role_id');
        });

        Schema::dropIfExists('hospital_roles');
    }
};
