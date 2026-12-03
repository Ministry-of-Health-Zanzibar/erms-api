<?php

namespace Tests\Feature\Referrals;

use App\Models\PatientHistoryWorkflowEvent;
use App\Models\Referral;
use App\Models\ReferralLetter;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ConfirmedHospitalChangeTest extends TestCase
{
    private ?string $schema = null;

    protected function setUp(): void
    {
        parent::setUp();
        $socket = getenv('CASE_REPORT_TEST_PG_SOCKET');
        if ($socket) {
            $this->assertStringStartsWith('/private/tmp/eris-case-tests.', $socket);
            $this->schema = 'hospital_change_test_'.bin2hex(random_bytes(6));
            config(['database.default' => 'hospital_change_tests', 'database.connections.hospital_change_tests' => [
                'driver' => 'pgsql', 'host' => $socket, 'port' => 55439, 'database' => 'postgres',
                'username' => 'case_tests', 'password' => '', 'charset' => 'utf8', 'prefix' => '', 'search_path' => $this->schema,
            ]]);
            DB::purge('hospital_change_tests');
            DB::statement('CREATE SCHEMA "'.$this->schema.'"');
        } else {
            if (! in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
                $this->markTestSkipped('Requires isolated SQLite or CASE_REPORT_TEST_PG_SOCKET.');
            }
            config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
            DB::purge('sqlite');
        }

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->softDeletes();
        });
        Schema::create('patients', function (Blueprint $table): void {
            $table->bigIncrements('patient_id');
            $table->softDeletes();
        });
        Schema::create('hospitals', function (Blueprint $table): void {
            $table->bigIncrements('hospital_id');
            $table->string('hospital_name');
            $table->string('hospital_address');
            $table->unsignedBigInteger('referral_type_id')->nullable();
            $table->softDeletes();
        });
        Schema::create('patient_histories', function (Blueprint $table): void {
            $table->bigIncrements('patient_histories_id');
            $table->string('status');
            $table->softDeletes();
        });
        Schema::create('referrals', function (Blueprint $table): void {
            $table->bigIncrements('referral_id');
            $table->unsignedBigInteger('patient_id');
            $table->unsignedBigInteger('patient_histories_id')->nullable();
            $table->unsignedBigInteger('parent_referral_id')->nullable();
            $table->unsignedBigInteger('hospital_id')->nullable();
            $table->foreign('hospital_id')->references('hospital_id')->on('hospitals');
            $table->unsignedBigInteger('reason_id');
            $table->string('status');
            $table->unsignedBigInteger('confirmed_by');
            $table->unsignedBigInteger('created_by');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('hospital_letters', function (Blueprint $table): void {
            $table->bigIncrements('letter_id');
            $table->unsignedBigInteger('referral_id');
            $table->unsignedBigInteger('transferred_referral_id')->nullable();
            $table->softDeletes();
        });
        foreach (['treatments', 'referral_flights', 'bills', 'boarded_out_letters'] as $name) {
            Schema::create($name, function (Blueprint $table) use ($name): void {
                $table->unsignedBigInteger('referral_id');
                $table->softDeletes();
                if ($name === 'bills') {
                    $table->unsignedBigInteger('bill_file_id')->nullable();
                    $table->decimal('total_amount')->default(0);
                }
            });
        }
        Schema::create('bill_files', function (Blueprint $table): void {
            $table->bigIncrements('bill_file_id');
            $table->unsignedBigInteger('hospital_id');
            $table->decimal('bill_file_amount');
            $table->softDeletes();
        });
        Schema::create('activity_log', function (Blueprint $table): void {
            $table->id();
            $table->string('log_name')->nullable();
            $table->text('description');
            $table->nullableMorphs('subject');
            $table->nullableMorphs('causer');
            $table->string('event')->nullable();
            $table->uuid('batch_uuid')->nullable();
            $table->json('properties')->nullable();
            $table->timestamps();
        });
        config(['activitylog.database_connection' => null]);
        foreach ([
            '2023_11_27_133816_create_permission_tables.php',
            '2025_04_09_110453_create_referral_letters_table.php',
            '2026_09_23_120000_add_letter_print_tracking.php',
            '2026_09_24_040000_create_patient_history_workflow_events.php',
            '2026_11_30_000001_add_superseded_hospital_to_referral_letters.php',
        ] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }

        DB::table('hospitals')->insert([
            ['hospital_id' => 1, 'hospital_name' => 'Original Hospital', 'hospital_address' => 'Original address'],
            ['hospital_id' => 2, 'hospital_name' => 'Destination Hospital', 'hospital_address' => 'Destination address'],
        ]);
        DB::table('users')->insert(['id' => 99]);
        DB::table('patient_histories')->insert(['patient_histories_id' => 1, 'status' => 'confirmed']);
        Referral::create([
            'patient_id' => 1, 'patient_histories_id' => 1, 'reason_id' => 1, 'hospital_id' => 1,
            'status' => 'Confirmed', 'confirmed_by' => 99, 'created_by' => 99,
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->schema) {
            DB::statement('DROP SCHEMA IF EXISTS "'.$this->schema.'" CASCADE');
        }
        parent::tearDown();
    }

    public function test_dg_corrects_the_same_referral_and_keeps_the_unissued_letter(): void
    {
        $this->login(['ROLE STAFF', 'ROLE DIRECTOR GENERAL']);
        $letter = $this->letter();

        $this->change()->assertOk()
            ->assertJsonPath('data.referral_id', 1)
            ->assertJsonPath('data.hospital_id', 2)
            ->assertJsonPath('data.confirmed_by', 99)
            ->assertJsonPath('data.status', 'Confirmed')
            ->assertJsonPath('letter_reissued', false);

        $this->assertSame($letter->getKey(), Referral::findOrFail(1)->referralLetters->getKey());
        $this->assertSame('confirmed', DB::table('patient_histories')->value('status'));
        $event = PatientHistoryWorkflowEvent::firstOrFail();
        $this->assertSame('confirmed_hospital_changed', $event->action);
        $this->assertSame('Correct the destination', $event->metadata['context']['reason']);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'audit', 'causer_id' => 99]);
        $this->change()->assertConflict();
    }

    public function test_issued_letter_is_replaced_and_an_old_preview_cannot_be_printed(): void
    {
        $this->login(['ROLE DIRECTOR GENERAL']);
        $old = $this->letter(['is_printed' => true, 'print_count' => 1]);
        DB::table('letter_print_events')->insert([
            'letter_type' => 'referral', 'letter_id' => $old->getKey(), 'language' => 'sw', 'printed_at' => now(),
        ]);

        $this->change()->assertOk()->assertJsonPath('letter_reissued', true);

        $current = Referral::findOrFail(1)->referralLetters;
        $archived = ReferralLetter::withTrashed()->findOrFail($old->getKey());
        $this->assertNotSame($old->getKey(), $current->getKey());
        $this->assertSame($old->letter_text, $current->letter_text);
        $this->assertFalse($current->is_printed);
        $this->assertTrue($archived->trashed());
        $this->assertSame('Original Hospital', $archived->superseded_hospital['hospital_name']);
        $this->assertSame(1, $archived->printEvents()->count());

        $this->postJson('/api/letter-documents/referrals/1/print', [
            'referral_letter_version' => $old->getKey().':1',
        ])->assertConflict();
        $this->assertFalse($current->fresh()->is_printed);
    }

    public function test_other_roles_and_old_endpoints_cannot_change_a_confirmed_hospital(): void
    {
        $this->login(['ROLE ADMIN']);
        $letter = $this->letter();

        $this->change()->assertForbidden();
        $this->patchJson('/api/referrals/1', ['patient_id' => 1, 'reason_id' => 1, 'hospital_id' => 2])->assertConflict();
        $this->postJson('/api/referrals/confirm-referral-by-id/1', ['hospital_id' => 2])->assertConflict();
        $this->patchJson('/api/referralLetters/'.$letter->getKey(), [
            'referral_id' => 1, 'letter_text' => 'Updated text', 'hospital_id' => 2, 'is_printed' => false,
        ])->assertConflict();
        $this->assertSame('Existing letter text', $letter->fresh()->letter_text);
        $this->assertDatabaseHas('referrals', ['referral_id' => 1, 'hospital_id' => 1]);
    }

    public function test_existing_billing_blocks_a_direct_change(): void
    {
        $this->login(['ROLE DIRECTOR GENERAL']);
        DB::table('bills')->insert(['referral_id' => 1]);

        $this->change()->assertConflict();
        $this->assertDatabaseHas('referrals', ['referral_id' => 1, 'hospital_id' => 1]);
        $this->assertDatabaseHas('bills', ['referral_id' => 1]);
    }

    public function test_stale_bill_file_selection_is_rejected_after_a_change(): void
    {
        $this->login(['ROLE DIRECTOR GENERAL']);
        DB::table('bill_files')->insert(['bill_file_id' => 1, 'hospital_id' => 1, 'bill_file_amount' => 100]);
        $this->change()->assertOk();

        $this->postJson('/api/bills', [
            'referral_id' => 1, 'bill_file_id' => 1, 'total_amount' => 10,
            'bill_period_start' => '2026-11-01', 'bill_period_end' => '2026-11-15',
        ])->assertConflict();

        $this->assertDatabaseCount('bills', 0);
    }

    private function login(array $roles): void
    {
        $actor = User::findOrFail(99);
        foreach ($roles as $role) {
            $actor->assignRole(Role::create(['name' => $role, 'guard_name' => 'web']));
        }
        foreach (['Update Referral', 'View ReferralLetter', 'Create ReferralLetter', 'Create Bill'] as $permission) {
            $actor->givePermissionTo(Permission::create(['name' => $permission, 'guard_name' => 'web']));
        }
        $this->actingAs($actor, 'sanctum');
    }

    private function change()
    {
        return $this->patchJson('/api/referrals/1/confirmed-hospital', [
            'hospital_id' => 2, 'expected_hospital_id' => 1, 'reason' => 'Correct the destination',
        ]);
    }

    private function letter(array $values = []): ReferralLetter
    {
        return ReferralLetter::create($values + [
            'referral_id' => 1, 'letter_text' => 'Existing letter text', 'created_by' => 99,
        ]);
    }
}
