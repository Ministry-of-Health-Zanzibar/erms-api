<?php

namespace Tests\Feature\Patients;

use App\Models\PatientHistory;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class PatientHistorySubmissionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['activitylog.enabled' => false]);
        $socket = getenv('CASE_REPORT_TEST_PG_SOCKET');
        if ($socket) {
            $this->assertStringStartsWith('/private/tmp/eris-case-tests.', $socket);
            $schema = 'submission_test_'.bin2hex(random_bytes(6));
            config(['database.default' => 'submission_tests', 'database.connections.submission_tests' => [
                'driver' => 'pgsql', 'host' => $socket, 'port' => 55439, 'database' => 'postgres',
                'username' => 'case_tests', 'password' => '', 'charset' => 'utf8', 'prefix' => '', 'search_path' => $schema,
            ]]);
            DB::purge('submission_tests');
            DB::statement('CREATE SCHEMA "'.$schema.'"');
        } else {
            if (! in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
                $this->markTestSkipped('Requires isolated SQLite or CASE_REPORT_TEST_PG_SOCKET.');
            }
            config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
            DB::purge('sqlite');
        }
        Schema::create('patients', function (Blueprint $t): void {
            $t->bigIncrements('patient_id'); $t->string('name'); $t->softDeletes();
        });
        Schema::create('patient_histories', function (Blueprint $t): void {
            $t->bigIncrements('patient_histories_id'); $t->integer('patient_id'); $t->integer('reason_id');
            $t->integer('created_by')->nullable();
            // Exercise a real legacy database default, not just an in-memory model.
            $t->string('status')->default('pending'); $t->string('case_type')->default('Emergency');
            $t->string('referring_doctor')->nullable(); $t->date('referring_date')->nullable();
            $t->integer('mkurugenzi_tiba_id')->nullable(); $t->integer('dg_id')->nullable();
            $t->timestamps(); $t->softDeletes();
        });
        Schema::create('referrals', function (Blueprint $t): void {
            $t->bigIncrements('referral_id'); $t->integer('patient_id'); $t->string('status'); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('reasons', function (Blueprint $t): void {
            $t->bigIncrements('reason_id'); $t->string('referral_reason_name'); $t->softDeletes();
        });
        Schema::create('diagnoses', function (Blueprint $t): void {
            $t->bigIncrements('diagnosis_id'); $t->string('diagnosis_name'); $t->softDeletes();
        });
        Schema::create('history_diagnosis', function (Blueprint $t): void {
            $t->integer('patient_histories_id'); $t->integer('diagnosis_id'); $t->string('added_by');
        });
        DB::table('patients')->insert(['patient_id' => 1, 'name' => 'Test patient']);
        DB::table('reasons')->insert(['reason_id' => 1, 'referral_reason_name' => 'Further treatment']);
        DB::table('diagnoses')->insert(['diagnosis_id' => 1, 'diagnosis_name' => 'Test diagnosis']);
        $this->login();
    }

    private function login(bool $allowed = true): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->forceFill(['id' => 1, 'first_name' => 'Hospital', 'last_name' => 'Doctor', 'is_blocked' => false]);
        $user->shouldReceive('can')->with('Create Patient History')->andReturn($allowed);
        $user->shouldReceive('can')->with('Create Patient')->andReturn($allowed);
        $user->shouldReceive('hasRole')->with('ROLE HOSPITAL USER')->andReturn(false);
        $this->actingAs($user, 'sanctum');
    }

    public function test_registration_requires_a_location_on_all_patient_creation_routes(): void
    {
        Schema::create('geographical_locations', function (Blueprint $t): void {
            $t->string('location_id')->primary();
        });
        $payload = [
            'name' => 'New patient', 'date_of_birth' => '2010-01-01', 'gender' => 'Female',
            'matibabu_card' => '123456789012', 'has_insurance' => false,
            'case_type' => 'Emergency', 'reason_id' => 1,
        ];

        foreach (['/api/patients', '/api/patients/storePatientAndHistory', '/api/patients/register-with-auto-approval'] as $route) {
            $this->postJson($route, $payload)->assertUnprocessable()
                ->assertJsonValidationErrors('location_id');
            $this->postJson($route, $payload + ['location_id' => 'unknown'])->assertUnprocessable()
                ->assertJsonValidationErrors('location_id');
        }

        $this->assertDatabaseCount('patients', 1);
        $this->assertDatabaseCount('patient_histories', 0);
    }

    private function preparePatientForm(): void
    {
        $this->seedPatientVisibilityRecords();
        $this->loginPatientViewer(4, 'ROLE HOSPITAL USER', true, 'hospital@mohz.go.tz');
        DB::table('geographical_locations')->insert(['location_id' => '1', 'location_name' => 'Sample']);
        Schema::table('patient_histories', function (Blueprint $table): void {
            $table->string('file_number')->nullable();
            $table->string('history_file')->nullable();
            $table->string('mri_file')->nullable();
            foreach (['history_of_presenting_illness', 'physical_findings', 'investigations', 'management_done'] as $field) {
                $table->text($field)->nullable();
            }
        });
        Schema::table('reasons', function (Blueprint $table): void {
            $table->string('reason_descriptions')->nullable();
            $table->integer('created_by')->nullable();
            $table->timestamps();
        });
        // The fixtures insert explicit IDs, leaving PostgreSQL sequences at their initial values.
        if (DB::getDriverName() === 'pgsql') {
            foreach (['patients' => 'patient_id', 'reasons' => 'reason_id', 'patient_histories' => 'patient_histories_id'] as $table => $id) {
                DB::statement("SELECT setval(pg_get_serial_sequence('$table', '$id'), MAX($id)) FROM $table");
            }
        }

        Schema::create('patient_files', function (Blueprint $table): void {
            $table->id('file_id');
            $table->integer('patient_id');
            $table->integer('telemedicine_request_id')->nullable();
            $table->string('file_type');
            $table->string('file_path');
            $table->softDeletes();
        });
        Schema::create('insurances', function (Blueprint $table): void {
            $table->id('insurance_id');
            $table->integer('patient_id');
            $table->timestamps();
            $table->softDeletes();
        });
        Storage::fake('local');
        $this->app->usePublicPath(Storage::disk('local')->path('public'));
    }

    public function test_registration_preserves_referral_symbols_and_text_after_a_pasted_null(): void
    {
        $this->preparePatientForm();
        $fields = [
            'file_number' => 'REF/26-#01(A)',
            'history_of_presenting_illness' => "Pain < 2 days,\0fever ≥ 38°C",
            'physical_findings' => 'SpO₂ 97% | BP 120/80 mmHg',
            'investigations' => 'Na⁺ 140 mmol/L, WBC > 10 × 10⁹/L',
            'management_done' => 'O₂ @ 2 L/min + 5 µg ± 1 µg',
        ];
        $response = $this->post('/api/patients/storePatientAndHistory', $fields + [
            'name' => 'Sample', 'location_id' => '1', 'case_type' => 'Emergency', 'has_insurance' => '0',
            'custom_reason' => "ENT & O'Brien’s review + follow-up", 'diagnosis_ids' => [1], 'referring_date' => '2026-12-24',
        ], ['Accept' => 'application/json'])->assertCreated();

        $history = PatientHistory::findOrFail($response->json('data.history.patient_histories_id'));
        $fields['history_of_presenting_illness'] = 'Pain < 2 days, fever ≥ 38°C';
        $this->assertSame($fields, $history->only(array_keys($fields)));
        $this->assertSame("ENT & O'Brien’s review + follow-up", $history->reason->referral_reason_name);
    }

    public function test_edit_preserves_and_replaces_the_two_documents_independently(): void
    {
        $this->preparePatientForm();
        $pdf = new \Dompdf\Dompdf();
        $pdf->loadHtml('Synthetic patient document');
        $pdf->render();
        $upload = fn () => UploadedFile::fake()->createWithContent('sample.pdf', $pdf->output());
        $data = ['name' => 'Sample', 'location_id' => '1', 'case_type' => 'Emergency', 'has_insurance' => '0', 'reason_id' => 1];
        $saved = $this->post('/api/patients/storePatientAndHistory', $data + [
            'history_file' => $upload(), 'mri_file' => $upload(),
        ])->assertCreated();
        $history = PatientHistory::findOrFail($saved->json('data.history.patient_histories_id'));
        $data['history_id'] = $history->getKey();
        $edit = '/api/patients/showForUpdate/'.$history->patient_id;
        $update = '/api/patients/updatePatientAndHistory/'.$history->patient_id;
        $preview = $edit.'/documents/'.$history->getKey().'/';
        $this->getJson($edit)->assertOk()->assertJsonPath('data.history.has_investigation_result', true);
        $this->get($preview.'mri_file')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get($preview.'history_file')->assertOk();
        $original = $history->only('history_file', 'mri_file');
        $this->post($update, $data)->assertOk();
        $this->assertSame($original, $history->refresh()->only('history_file', 'mri_file'));
        $this->post($update, $data + ['mri_file' => $upload()])->assertOk();
        $this->assertSame($original['history_file'], $history->refresh()->history_file);
        $this->assertNotSame($original['mri_file'], $history->mri_file);
        Storage::disk('local')->assertMissing($original['mri_file']);
        $result = $history->mri_file;
        $this->post($update, $data + ['history_file' => $upload()])->assertOk();
        $this->assertSame($result, $history->refresh()->mri_file);
        $this->assertFileDoesNotExist(public_path($original['history_file']));
        $letter = $history->history_file;
        $this->post($update, $data + ['history_file' => $upload(), 'mri_file' => $upload()])->assertOk();
        $history->refresh();
        $this->assertFileDoesNotExist(public_path($letter));
        Storage::disk('local')->assertMissing($result);
        Storage::disk('local')->assertExists($history->mri_file);
        $this->assertFileExists(public_path($history->history_file));

        $this->loginPatientViewer(1, 'ROLE ADMIN');
        $this->getJson($edit)->assertOk()->assertJsonPath('data.history.has_investigation_result', false);
        $this->getJson($preview.'mri_file')->assertForbidden();
        $this->post($update, $data + ['mri_file' => $upload()])->assertUnprocessable()->assertJsonValidationErrors('mri_file');
    }

    public function test_edit_requires_a_missing_investigation_result_and_rejects_a_stale_history(): void
    {
        $this->preparePatientForm();
        $data = ['name' => 'Sample', 'case_type' => 'Emergency', 'has_insurance' => '0', 'reason_id' => 1, 'history_id' => 1];
        $update = '/api/patients/updatePatientAndHistory/1';
        $this->post($update, $data)->assertUnprocessable()->assertJsonValidationErrors('mri_file');
        $this->post($update, $data + [
            'mri_file' => UploadedFile::fake()->create('too-big.png', 2049),
            'history_file' => UploadedFile::fake()->create('invalid.jpg'),
        ])->assertUnprocessable()->assertJsonValidationErrors(['history_file', 'mri_file']);
        $image = UploadedFile::fake()->create('scan.png', 50);
        $this->post($update, $data + ['mri_file' => $image])->assertOk();
        $history = PatientHistory::findOrFail(1);
        Storage::disk('local')->assertExists($history->mri_file);
        $this->post($update, ['history_id' => 2] + $data)->assertStatus(409);
        $this->getJson('/api/patients/showForUpdate/1/documents/2/mri_file')->assertNotFound();
        Storage::disk('local')->delete($history->mri_file);
        $this->post($update, $data)->assertUnprocessable()->assertJsonValidationErrors('mri_file');
    }

    public function test_edit_rollback_keeps_originals_and_removes_new_files(): void
    {
        $this->preparePatientForm();
        $disk = Storage::disk('local');
        $original = ['history_file' => 'uploads/historyFiles/letter.pdf', 'mri_file' => 'patient-histories/mri/result.pdf'];
        $disk->put('public/'.$original['history_file'], 'original letter');
        $disk->put($original['mri_file'], 'original result');
        PatientHistory::findOrFail(1)->update($original);
        PatientHistory::updating(function (PatientHistory $history): void {
            if ($history->isDirty('mri_file')) {
                throw new \RuntimeException('Simulated attachment write failure');
            }
        });
        $this->post('/api/patients/updatePatientAndHistory/1', [
            'history_id' => 1, 'name' => 'Sample', 'case_type' => 'Emergency', 'has_insurance' => '0', 'reason_id' => 1,
            'history_file' => UploadedFile::fake()->create('replacement.pdf', 10),
            'mri_file' => UploadedFile::fake()->create('replacement.png', 10),
        ])->assertStatus(500);
        $this->assertSame($original, PatientHistory::findOrFail(1)->only(array_keys($original)));
        $this->assertEqualsCanonicalizing(['public/'.$original['history_file'], $original['mri_file']], $disk->allFiles());
    }

    public function test_edited_documents_are_used_for_the_linked_history_and_telemedicine_pdf(): void
    {
        $this->preparePatientForm();
        Schema::create('telemedicine_requests', function (Blueprint $table): void {
            $table->id('telemedicine_request_id');
            $table->integer('patient_histories_id');
            $table->integer('patient_id');
            $table->integer('created_by');
            $table->softDeletes();
        });
        DB::table('telemedicine_requests')->insert([
            'telemedicine_request_id' => 9, 'patient_histories_id' => 1, 'patient_id' => 1, 'created_by' => 7,
        ]);
        $pdf = new \Dompdf\Dompdf();
        $pdf->loadHtml('Updated patient document');
        $pdf->render();
        $upload = fn () => UploadedFile::fake()->createWithContent('updated.pdf', $pdf->output());
        $this->post('/api/patients/updatePatientAndHistory/1', [
            'name' => 'Sample', 'case_type' => 'Emergency', 'has_insurance' => '0', 'reason_id' => 1,
            'history_id' => 1, 'history_file' => $upload(), 'mri_file' => $upload(),
        ])->assertOk();
        $history = PatientHistory::findOrFail(1);
        $files = app(\App\Services\Telemedicine\TelemedicineCaseDocuments::class)->forRecord($history, 9);
        $this->assertSame(public_path($history->history_file), $files['history_file']);
        $this->assertSame(Storage::disk('local')->path($history->mri_file), $files['mri_file']);
        $this->loginPatientViewer(7, 'ROLE TELEMEDICINE COORDINATOR');
        $this->getJson('/api/telemedicine/requests/9/history')->assertOk()
            ->assertJsonPath('data.documents', ['Referral letter', 'Investigation result'])
            ->assertJsonPath('data.missing', []);
        if ((new \Symfony\Component\Process\ExecutableFinder())->find('pdfunite', null, ['/opt/local/bin', '/opt/homebrew/bin'])) {
            $response = $this->get('/api/telemedicine/requests/9/history/pdf')->assertOk();
            $this->assertStringStartsWith('%PDF-', $response->getContent());
        }
    }

    public function test_add_history_enters_the_medical_board_queue_without_forging_approval(): void
    {
        $this->postJson('/api/patient-histories', [
            'patient_id' => 1, 'reason_id' => 1, 'case_type' => 'Emergency', 'diagnosis_ids' => [1],
            'status' => 'confirmed', 'dg_id' => 999, 'mkurugenzi_tiba_id' => 999,
        ])->assertCreated()->assertJsonPath('data.status', 'reviewed')
            ->assertJsonPath('data.status_tracking.stage', 1)
            ->assertJsonPath('data.status_tracking.label', 'Awaiting Medical Board')
            ->assertJsonPath('data.progress_percentage', '20%')
            ->assertJsonPath('data.diagnoses.0.diagnosis_id', 1);
        $history = PatientHistory::firstOrFail();
        $this->assertSame('reviewed', $history->status);
        $this->assertNull($history->dg_id);
        $this->assertNull($history->mkurugenzi_tiba_id);
        $this->assertSame(1, (int) $history->reason_id);
    }

    public function test_new_model_persists_the_queue_default_even_with_a_pending_database_default(): void
    {
        $history = PatientHistory::create(['patient_id' => 1, 'reason_id' => 1]);
        $this->assertSame('reviewed', $history->fresh()->status);
    }

    public function test_existing_eligibility_and_create_permission_are_unchanged(): void
    {
        DB::table('referrals')->insert(['patient_id' => 1, 'status' => 'Confirmed', 'created_at' => now()]);
        $this->postJson('/api/patient-histories', ['patient_id' => 1, 'reason_id' => 1])->assertStatus(409);
        $this->assertDatabaseCount('patient_histories', 0);
        $this->login(false);
        $this->postJson('/api/patient-histories', ['patient_id' => 1, 'reason_id' => 1])->assertForbidden();
    }

    public function test_regular_users_see_own_hospital_and_data_entry_patients(): void
    {
        $this->seedPatientVisibilityRecords();

        foreach ([1 => [1, 2, 4, 5], 3 => [3, 4, 5], 6 => [4, 5, 6]] as $viewer => $expected) {
            $this->loginPatientViewer($viewer);
            $rows = $this->getJson('/api/patients?summary=1')->assertOk()->assertJsonCount(count($expected), 'data')->json('data');
            $this->assertEqualsCanonicalizing($expected, array_column($rows, 'patient_id'));
        }

        $this->loginPatientViewer(1);
        $this->getJson('/api/patients?summary=1&search=Data')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/patients?summary=1&search=Other')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/patients/3')->assertNotFound();

        $this->loginPatientViewer(4, email: 'hospital@mohz.go.tz');
        $this->getJson('/api/patients?summary=1')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.patient_id', 4);

        $this->loginPatientViewer(1, allowed: false);
        $this->getJson('/api/patients?summary=1')->assertForbidden();
    }

    public function test_patient_history_and_board_queue_keep_visibility_and_stage_filters(): void
    {
        $this->seedPatientVisibilityRecords();
        $this->loginPatientViewer(1);

        $histories = $this->getJson('/api/patientsHistories')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([1, 2, 4, 5], array_column($histories, 'patient_id'));
        $this->getJson('/api/patients/histories/5')->assertOk()->assertJsonPath('data.patient.patient_id', 5);
        $this->getJson('/api/patients/histories/3')->assertNotFound();
        $this->getJson('/api/patient-histories/3')->assertNotFound();

        $ready = $this->getJson('/api/patient-histories/allowed-to-assign/patients')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([1, 2, 4], array_column($ready, 'patient_id'));

        $this->loginPatientViewer(1, 'ROLE MEDICAL BOARD MEMBER');
        $board = $this->getJson('/api/patient-histories/allowed-to-assign/patients')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([1, 2, 3, 4, 6], array_column($board, 'patient_id'));
    }

    private function loginPatientViewer(
        int $id,
        string $role = 'ROLE HOSPITAL USER',
        bool $allowed = true,
        string $email = 'viewer@example.test',
    ): void {
        $user = Mockery::mock(User::class)->makePartial();
        $user->forceFill(['id' => $id, 'email' => $email, 'is_blocked' => false]);
        $user->shouldReceive('hasAnyRole')->andReturnUsing(fn (array $roles) => in_array($role, $roles, true));
        $user->shouldReceive('hasRole')->andReturnUsing(fn (string $name) => $name === $role);
        $user->shouldReceive('can')->withAnyArgs()->andReturn($allowed);
        $user->shouldReceive('canAny')->withAnyArgs()->andReturn($allowed);
        $this->actingAs($user, 'sanctum');
    }

    private function seedPatientVisibilityRecords(): void
    {
        Schema::table('patients', function (Blueprint $t): void {
            $t->unsignedBigInteger('created_by')->nullable();
            $t->string('location_id')->nullable();
            foreach (['matibabu_card', 'zan_id', 'date_of_birth', 'gender', 'phone', 'position', 'job'] as $column) {
                $t->string($column)->nullable();
            }
            $t->timestamps();
        });
        Schema::create('geographical_locations', function (Blueprint $t): void {
            $t->string('location_id')->primary();
            $t->string('location_name');
            $t->softDeletes();
        });
        Schema::create('users', function (Blueprint $t): void {
            $t->id();
            $t->string('email');
            $t->softDeletes();
        });
        Schema::create('hospitals', function (Blueprint $t): void {
            $t->bigIncrements('hospital_id');
            $t->string('hospital_name');
            $t->softDeletes();
        });
        Schema::create('hospital_roles', function (Blueprint $t): void {
            $t->id();
            $t->string('name');
        });
        Schema::create('hospital_user', function (Blueprint $t): void {
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('hospital_id');
            $t->unsignedBigInteger('hospital_role_id')->nullable();
            $t->string('role')->nullable();
        });

        DB::table('hospitals')->insert([
            ['hospital_id' => 1, 'hospital_name' => 'Hospital One'],
            ['hospital_id' => 2, 'hospital_name' => 'Hospital Two'],
        ]);
        DB::table('hospital_user')->insert([
            ['user_id' => 1, 'hospital_id' => 1],
            ['user_id' => 2, 'hospital_id' => 1],
            ['user_id' => 3, 'hospital_id' => 2],
            ['user_id' => 4, 'hospital_id' => 1],
        ]);
        DB::table('patients')->where('patient_id', 1)->update(['created_by' => 1]);
        foreach ([
            1 => ['Own patient', 'owner@example.test'],
            2 => ['Same facility', 'colleague@example.test'],
            3 => ['Other facility', 'elsewhere@example.test'],
            4 => ['Data Entry assigned', 'hospital@mohz.go.tz'],
            5 => ['Data Entry unassigned', 'medicalboard@mohz.go.tz'],
            6 => ['Unassigned owner', 'unassigned@example.test'],
        ] as $id => [$name, $email]) {
            DB::table('users')->insert(['id' => $id, 'email' => $email, 'deleted_at' => $id === 5 ? now() : null]);
            if ($id !== 1) {
                DB::table('patients')->insert(['patient_id' => $id, 'name' => $name, 'created_by' => $id]);
            }
            DB::table('patient_histories')->insert([
                'patient_histories_id' => $id,
                'patient_id' => $id,
                'reason_id' => 1,
                'status' => $id === 5 ? 'confirmed' : 'reviewed',
            ]);
        }
    }
}
