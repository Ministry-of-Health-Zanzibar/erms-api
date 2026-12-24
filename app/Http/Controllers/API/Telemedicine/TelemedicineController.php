<?php

namespace App\Http\Controllers\API\Telemedicine;

use App\Http\Controllers\Controller;
use App\Models\Hospital;
use App\Models\Patient;
use App\Models\Referral;
use App\Models\TelemedicineAppointment;
use App\Models\TelemedicineDecision;
use App\Models\TelemedicineReport;
use App\Models\TelemedicineRequest;
use App\Models\TelemedicineRequestDocument;
use App\Models\User;
use App\Services\Telemedicine\TelemedicineCaseDocuments;
use App\Services\Telemedicine\TelemedicineWorkflowService;
<<<<<<< HEAD
use App\Support\HospitalDoctorAccess;
=======
use App\Services\Telemedicine\TelemedicineCaseDocuments;
>>>>>>> itsmryussuf
use App\Support\Pagination;
use App\Support\SuperAdminAccess;
use App\Support\TelemedicineAccess;
use App\Support\PatientVisibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class TelemedicineController extends Controller
{
    private const REPORT_RULES = [
        'report_text' => ['nullable', 'string', 'max:20000'],
        'report_file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,doc,docx', 'max:20480'],
    ];

    public function __construct(private readonly TelemedicineWorkflowService $workflow)
    {
        $this->middleware('auth:sanctum');
    }

    public function index(Request $request)
    {
        $user = auth()->user();
        if (! TelemedicineAccess::canView($user)) {
            return $this->forbidden();
        }

        $caseScopedReader = $request->filled('patient_histories_id')
            && ($user->can('View Telemedicine') || $user->can('View Patient History') || $user->can('View History') || $user->can('View Referral'));
        if ($caseScopedReader) {
            $historyQuery = \App\Models\PatientHistory::query()
                ->whereKey($request->input('patient_histories_id'));
            if (! ($user->can('View Referral') && app(\App\Support\HospitalDoctorAccess::class)->hospitalIds($user) === null)) {
                $historyQuery->whereHas('patient', fn ($patient) => PatientVisibility::apply($patient, $user));
            }
            $historyIsVisible = $historyQuery->exists();
            if (! $historyIsVisible) {
                return response()->json(['message' => 'Patient history not found', 'statusCode' => 404], 404);
            }
        }

        $query = TelemedicineRequest::query()
            ->with($this->workflow->requestRelations())
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('request_type'), fn ($q) => $q->where('request_type', $request->input('request_type')))
            ->when($request->filled('patient_histories_id'), fn ($q) => $q->where('patient_histories_id', $request->input('patient_histories_id')))
            ->when($request->filled('search'), function ($q) use ($request): void {
                $term = mb_strtolower(trim((string) $request->input('search')));
                $q->where(function ($inner) use ($term): void {
                    $inner->whereRaw('LOWER(reference) LIKE ?', ['%'.$term.'%'])
                        ->orWhereHas('patient', function ($patient) use ($term): void {
                            $patient->whereRaw('LOWER(name) LIKE ?', ['%'.$term.'%'])
                                ->orWhereRaw('LOWER(phone) LIKE ?', ['%'.$term.'%'])
                                ->orWhereRaw('LOWER(matibabu_card) LIKE ?', ['%'.$term.'%']);
                        });
                });
            });

        $isCoordinator = TelemedicineAccess::isCoordinator($user);
        if (! $this->isPrivilegedQueueUser($user) && ! $caseScopedReader) {
            if ($isCoordinator) {
                $hospitalIds = $user->hospitals()->pluck('hospitals.hospital_id')->all();
                $query->where(function ($scope) use ($user, $hospitalIds): void {
                    $scope->where('created_by', $user->getKey())
                        ->orWhere('telemedicine_coordinator_id', $user->getKey())
                        ->orWhereHas('reports', fn ($reports) => $reports->where('recorded_by', $user->getKey()))
                        ->orWhere('status', TelemedicineWorkflowService::STATUS_AWAITING_COORDINATOR)
                        ->orWhereHas('appointments', function ($appointments) use ($user, $hospitalIds): void {
                            $appointments->where('telemedicine_coordinator_id', $user->getKey());
                            if ($hospitalIds !== []) {
                                $appointments->orWhereIn('hospital_id', $hospitalIds);
                            }
                        });
                });
            } elseif (TelemedicineAccess::isHospitalDoctor($user)) {
                $hospitalIds = $user->hospitals()->pluck('hospitals.hospital_id')->all();
                $query->where(function ($scope) use ($user, $hospitalIds): void {
                    $scope->where('created_by', $user->getKey())
                        ->orWhere('requesting_doctor_id', $user->getKey())
                        ->orWhereHas('patient', fn ($patient) => $patient->where('created_by', $user->getKey()))
                        ->orWhereHas('patientHistory', fn ($history) => $history->where('created_by', $user->getKey()))
                        ->orWhereHas('appointments', fn ($appointments) => $appointments->where('assigned_doctor_id', $user->getKey()));

                    if ($hospitalIds !== []) {
                        $scope->orWhereHas('patient.creator.hospitals', fn ($hospitals) => $hospitals->whereIn('hospitals.hospital_id', $hospitalIds))
                            ->orWhereHas('patientHistory.patient.creator.hospitals', fn ($hospitals) => $hospitals->whereIn('hospitals.hospital_id', $hospitalIds));
                    }
                });
            } else {
                // A role with only the read permission does not receive a
                // broad patient-data queue by default.
                $query->where('created_by', $user->getKey());
            }
        }

        // A referral can be created after the consultation, linked through the history.
        if (SuperAdminAccess::allowed($user) || $isCoordinator) {
            $followUp = Referral::query()
                ->select('referral_id')
                ->whereColumn('referrals.patient_id', 'telemedicine_requests.patient_id')
                ->where('referrals.status', '<>', 'Requested')
                ->where(function ($linked): void {
                    $linked->whereColumn('referrals.telemedicine_request_id', 'telemedicine_requests.telemedicine_request_id')
                        ->orWhereColumn('referrals.patient_histories_id', 'telemedicine_requests.patient_histories_id')
                        ->orWhereColumn('referrals.referral_id', 'telemedicine_requests.referral_id');
                });
            app(HospitalDoctorAccess::class)->applyReferralScope($followUp, $user);
            $query->addSelect(['follow_up_referral_id' => $followUp->latest('referral_id')->limit(1)]);
        }

        $requests = $query
            ->latest('telemedicine_request_id')
            ->paginate(Pagination::perPage($request, 25));

        foreach ($requests as $case) {
            $case->setAttribute('can_edit_report', $isCoordinator
                && (int) $case->latestReport?->recorded_by === (int) $user->getKey());
        }

        return response()->json([
            'data' => $requests->items(),
            'meta' => Pagination::meta($requests),
            'statusCode' => 200,
        ]);
    }

    public function show(int $id)
    {
        $user = auth()->user();
        $request = TelemedicineRequest::with([
            ...$this->workflow->requestRelations(),
            'reports.recorder:id,first_name,middle_name,last_name',
            'decisions.decider:id,first_name,middle_name,last_name',
            'decisions.referral',
            'workflowEvents.actor:id,first_name,middle_name,last_name',
        ])->find($id);

        if (! $request || ! TelemedicineAccess::canView($user) || ! TelemedicineAccess::canAccessRequest($user, $request)) {
            return response()->json(['message' => 'Telemedicine request not found', 'statusCode' => 404], 404);
        }

        return response()->json(['data' => $request, 'statusCode' => 200]);
    }

    private function coordinatorCase(int $id): TelemedicineRequest
    {
        $user = auth()->user();
        abort_unless(SuperAdminAccess::allowed($user) || TelemedicineAccess::isCoordinator($user), 403);
        $case = TelemedicineRequest::with('patientHistory')->findOrFail($id);
        abort_unless($case->patientHistory
            && (int) $case->patientHistory->patient_id === (int) $case->patient_id
            && TelemedicineAccess::canAccessRequest($user, $case), 404);

        return $case;
    }

    public function caseHistory(int $id, TelemedicineCaseDocuments $documents)
    {
        $case = $this->coordinatorCase($id);
        $history = $case->patientHistory;
        $files = $documents->files($case);

        return response()->json(['data' => [
            ...$history->only([
                'file_number', 'referring_doctor', 'referring_date', 'case_type',
                'history_of_presenting_illness', 'physical_findings', 'investigations', 'management_done',
            ]),
            'reason' => $history->reason?->referral_reason_name,
            'diagnoses' => $history->diagnoses->pluck('diagnosis_name'),
            'documents' => array_keys($files),
            'missing' => array_keys($files, null, true),
        ]])->header('Cache-Control', 'private, no-store');
    }

    public function casePdf(int $id, TelemedicineCaseDocuments $documents)
    {
        $case = $this->coordinatorCase($id);
        $pdf = $documents->combinedPdf($documents->files($case));

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="telemedicine-'.$id.'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function patients(Request $request)
    {
        $user = auth()->user();
        if (! TelemedicineAccess::canCreate($user)) {
            return $this->forbidden();
        }

        $query = Patient::query()
            ->select(['patient_id', 'name', 'matibabu_card', 'zan_id', 'phone', 'date_of_birth', 'gender', 'created_by'])
            ->with(['latestHistory' => function ($history): void {
                $history->select([
                    'patient_histories_id',
                    'patient_id',
                    'status',
                    'reason_id',
                    'board_reason_id',
                ]);
            }])
            ->when($request->filled('search'), function ($q) use ($request): void {
                $term = mb_strtolower(trim((string) $request->input('search')));
                $q->where(function ($inner) use ($term): void {
                    $inner->whereRaw('LOWER(name) LIKE ?', ['%'.$term.'%'])
                        ->orWhereRaw('LOWER(phone) LIKE ?', ['%'.$term.'%'])
                        ->orWhereRaw('LOWER(matibabu_card) LIKE ?', ['%'.$term.'%'])
                        ->orWhereRaw('LOWER(zan_id) LIKE ?', ['%'.$term.'%']);
                });
            });

        if (TelemedicineAccess::isHospitalDoctor($user) && ! $this->isPrivilegedQueueUser($user)) {
            $hospitalIds = $user->hospitals()->pluck('hospitals.hospital_id')->all();
            if ($hospitalIds === []) {
                $query->where('created_by', $user->getKey());
            } else {
                $query->where(function ($scope) use ($user, $hospitalIds): void {
                    $scope->where('created_by', $user->getKey())
                        ->orWhereHas('creator', function ($creator) use ($hospitalIds): void {
                            $creator->whereHas('hospitals', fn ($hospitals) => $hospitals->whereIn('hospitals.hospital_id', $hospitalIds));
                        });
                });
            }
        }

        $patients = $query->latest('patient_id')->paginate(Pagination::perPage($request, 15));

        return response()->json([
            'data' => $patients->items(),
            'meta' => Pagination::meta($patients),
            'statusCode' => 200,
        ]);
    }

    /**
     * Register a follow-up or consultation request from the telemedicine
     * workspace. DCS uses this same standalone endpoint so the request does
     * not change the patient-history approval status.
     */
    public function store(Request $request)
    {
        $user = auth()->user();
        if (! TelemedicineAccess::canCreate($user)) {
            return $this->forbidden();
        }

        $validator = Validator::make($request->all(), [
            'request_type' => ['required', 'in:follow_up,new_consultation'],
            'origin' => ['nullable', 'in:legacy,patient_history_workflow,hospital_follow_up'],
            'patient_id' => ['required', 'integer', 'exists:patients,patient_id'],
            'patient_histories_id' => ['nullable', 'integer', 'exists:patient_histories,patient_histories_id'],
            'referral_id' => ['nullable', 'integer', 'exists:referrals,referral_id'],
            'requesting_doctor_id' => ['nullable', 'integer', 'exists:users,id'],
            'requesting_facility_id' => ['nullable', 'integer', 'exists:hospitals,hospital_id'],
            'reason' => ['nullable', 'string', 'max:4000'],
            'clinical_notes' => ['nullable', 'string', 'max:10000'],
            'hospital_report_text' => ['nullable', 'string', 'max:20000'],
            'next_appointment_date' => ['nullable', 'date', 'after_or_equal:today'],
            'hospital_report_file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,doc,docx', 'max:20480'],
            'birth_file' => ['nullable', ...TelemedicineCaseDocuments::UPLOAD_RULES],
            'passport_file' => ['nullable', ...TelemedicineCaseDocuments::UPLOAD_RULES],
            'document_type' => ['nullable', 'string', 'max:80'],
            'documents' => ['nullable', 'array', 'max:10'],
            'documents.*' => ['file', 'mimes:pdf,jpg,jpeg,png,doc,docx', 'max:10240'],
        ]);

        $validator->after(function ($validator) use ($request): void {
            if ($request->input('origin') === TelemedicineWorkflowService::ORIGIN_PATIENT_HISTORY
                && $request->hasFile('birth_file') === $request->hasFile('passport_file')) {
                $validator->errors()->add('birth_file', 'Attach exactly one document, either a birth certificate or a passport.');
            }
            if ($request->input('origin') === TelemedicineWorkflowService::ORIGIN_HOSPITAL_FOLLOW_UP
                && ! $request->filled('hospital_report_text')
                && ! $request->hasFile('hospital_report_file')) {
                $validator->errors()->add('hospital_report_text', 'Enter the hospital medical report or upload its file.');
            }
        });

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
                'statusCode' => 422,
            ], 422);
        }

        $data = $validator->validated();
        $origin = $data['origin'] ?? TelemedicineWorkflowService::ORIGIN_LEGACY;

        if ($origin === TelemedicineWorkflowService::ORIGIN_HOSPITAL_FOLLOW_UP
            && ! TelemedicineAccess::isCoordinator($user)
            && ! SuperAdminAccess::allowed($user)) {
            return $this->forbidden();
        }
        if ($origin === TelemedicineWorkflowService::ORIGIN_PATIENT_HISTORY
            && ! (SuperAdminAccess::allowed($user) || $user->hasAnyRole([
                'ROLE DG',
                'ROLE DIRECTOR GENERAL',
                'ROLE MEDICAL BOARD MEMBER',
            ]) || TelemedicineAccess::isDcs($user) || TelemedicineAccess::isHospitalDoctor($user))) {
            return $this->forbidden();
        }
        if (TelemedicineAccess::isDcs($user) && empty($data['patient_histories_id'])) {
            return response()->json([
                'message' => 'A patient history is required when DCS requests telemedicine from a case review.',
                'statusCode' => 422,
            ], 422);
        }

        $patient = Patient::with(['latestHistory', 'creator.hospitals'])->find($data['patient_id']);
        if (! $patient || ! $this->canAccessPatient($user, $patient)) {
            return response()->json([
                'message' => 'The selected patient is outside your authorized facility scope.',
                'statusCode' => 404,
            ], 404);
        }

        $history = ! empty($data['patient_histories_id'])
            ? \App\Models\PatientHistory::find($data['patient_histories_id'])
            : null;
        $referral = ! empty($data['referral_id'])
            ? \App\Models\Referral::find($data['referral_id'])
            : null;

        if ($referral) {
            if ((int) $referral->patient_id !== (int) $data['patient_id']) {
                return response()->json(['message' => 'The referral does not belong to the selected patient.', 'statusCode' => 422], 422);
            }
            $data['patient_histories_id'] ??= $referral->patient_histories_id;
            $history ??= $referral->patient_histories_id
                ? \App\Models\PatientHistory::find($referral->patient_histories_id)
                : null;
        }

        // Patient registration remains owned by the existing Patients module.
        // When that module has already created a history, use the latest one
        // as the default context instead of creating a duplicate case record.
        $data['patient_histories_id'] ??= $patient->latestHistory?->patient_histories_id;
        $history ??= $data['patient_histories_id']
            ? \App\Models\PatientHistory::find($data['patient_histories_id'])
            : null;

        if ($history && (int) $history->patient_id !== (int) $data['patient_id']) {
            return response()->json(['message' => 'The patient history does not belong to the selected patient.', 'statusCode' => 422], 422);
        }

        if ($origin !== TelemedicineWorkflowService::ORIGIN_LEGACY && ! $history) {
            return response()->json(['message' => 'A patient history is required for this telemedicine pathway.', 'statusCode' => 422], 422);
        }

        if ($referral && $history && $referral->patient_histories_id
            && (int) $referral->patient_histories_id !== (int) $history->patient_histories_id) {
            return response()->json(['message' => 'The referral and patient history do not belong to the same case.', 'statusCode' => 422], 422);
        }

        if ($data['request_type'] === TelemedicineWorkflowService::TYPE_FOLLOW_UP && ! $history && ! $referral) {
            return response()->json([
                'message' => 'An existing patient history or referral is required for a follow-up request.',
                'statusCode' => 422,
            ], 422);
        }

        $data['requesting_doctor_id'] ??= TelemedicineAccess::isHospitalDoctor($user) ? $user->getKey() : null;
        $data['requesting_facility_id'] ??= $patient->creator?->hospitals?->first()?->hospital_id;
        $data['origin'] = $origin;
        $data['status'] = $origin === TelemedicineWorkflowService::ORIGIN_LEGACY
            ? (TelemedicineAccess::isCoordinator($user) && $data['request_type'] === TelemedicineWorkflowService::TYPE_FOLLOW_UP
                ? TelemedicineWorkflowService::STATUS_REGISTERED
                : TelemedicineWorkflowService::STATUS_AWAITING_BILL_VERIFICATION)
            : TelemedicineWorkflowService::STATUS_AWAITING_COORDINATOR;

        [$requestModel, $created] = DB::transaction(function () use ($data, $request, $user, $origin): array {
            // Serialize registrations for this patient before checking for an
            // active request. This keeps concurrent submissions from creating
            // duplicate workflow records without adding a destructive schema
            // constraint to the existing patient tables.
            if (! empty($data['patient_histories_id'])) {
                \App\Models\PatientHistory::query()
                    ->whereKey($data['patient_histories_id'])
                    ->lockForUpdate()
                    ->first();

                $historyRequest = TelemedicineRequest::withTrashed()
                    ->where('patient_histories_id', $data['patient_histories_id'])
                    ->whereIn('origin', [
                        TelemedicineWorkflowService::ORIGIN_LEGACY,
                        TelemedicineWorkflowService::ORIGIN_PATIENT_HISTORY,
                        TelemedicineWorkflowService::ORIGIN_HOSPITAL_FOLLOW_UP,
                    ])
                    ->latest('telemedicine_request_id')
                    ->lockForUpdate()
                    ->first();

                if ($historyRequest) {
                    return [$historyRequest->load($this->workflow->requestRelations()), false];
                }
            } else {
                Patient::query()
                    ->whereKey($data['patient_id'])
                    ->lockForUpdate()
                    ->first();
            }

            $duplicate = TelemedicineRequest::query()
                ->where('patient_id', $data['patient_id'])
                ->where('request_type', $data['request_type'])
                ->where('origin', $origin)
                ->whereIn('status', $this->workflow->activeStatuses())
                ->latest('telemedicine_request_id')
                ->lockForUpdate()
                ->first();
            if ($duplicate) {
                return [$duplicate->load($this->workflow->requestRelations()), false];
            }

            $requestModel = $this->workflow->createManual([
                'request_type' => $data['request_type'],
                'origin' => $origin,
                'status' => $data['status'],
                'patient_id' => $data['patient_id'],
                'patient_histories_id' => $data['patient_histories_id'] ?? null,
                'referral_id' => $data['referral_id'] ?? null,
                'requesting_doctor_id' => $data['requesting_doctor_id'] ?? null,
                'requesting_facility_id' => $data['requesting_facility_id'] ?? null,
                'reason' => $data['reason'] ?? null,
                'clinical_notes' => $data['clinical_notes'] ?? null,
                'hospital_report_text' => $data['hospital_report_text'] ?? null,
                'next_appointment_date' => $data['next_appointment_date'] ?? null,
            ], $user);

            foreach ($request->file('documents', []) as $file) {
                $path = $file->store('telemedicine/requests', 'local');
                TelemedicineRequestDocument::create([
                    'telemedicine_request_id' => $requestModel->getKey(),
                    'uploaded_by' => $user->getKey(),
                    'document_type' => $data['document_type'] ?? null,
                    'original_name' => $file->getClientOriginalName(),
                    'file_path' => $path,
                    'mime_type' => $file->getClientMimeType(),
                    'file_size' => $file->getSize(),
                ]);
            }

            if ($request->hasFile('hospital_report_file')) {
                $file = $request->file('hospital_report_file');
                TelemedicineRequestDocument::create([
                    'telemedicine_request_id' => $requestModel->getKey(),
                    'uploaded_by' => $user->getKey(),
                    'document_type' => 'hospital_medical_report',
                    'original_name' => $file->getClientOriginalName(),
                    'file_path' => $file->store('telemedicine/requests', 'local'),
                    'mime_type' => $file->getClientMimeType(),
                    'file_size' => $file->getSize(),
                ]);
            }

            if ($origin === TelemedicineWorkflowService::ORIGIN_PATIENT_HISTORY) {
                app(TelemedicineCaseDocuments::class)->saveIdentityFiles($requestModel, $request);
            }

            return [$requestModel, true];
        });

        if (! $created) {
            return response()->json([
                'message' => ! empty($data['patient_histories_id'])
                    ? 'A telemedicine request already exists for this patient history. View its result instead of requesting another.'
                    : 'An active telemedicine request already exists for this patient and request type.',
                'data' => $requestModel,
                'statusCode' => 409,
            ], 409);
        }

        $requestModel->load('patient');
        if ($origin === TelemedicineWorkflowService::ORIGIN_LEGACY) {
            $this->workflow->notifyBillVerificationOfficers($requestModel, $user);
        } elseif ($origin === TelemedicineWorkflowService::ORIGIN_PATIENT_HISTORY) {
            $this->workflow->notifyCoordinators($requestModel, $user);
        }

        return $this->notificationResponse([
            'message' => $origin === TelemedicineWorkflowService::ORIGIN_LEGACY
                ? 'Telemedicine request registered and sent for appointment coordination.'
                : ($origin === TelemedicineWorkflowService::ORIGIN_PATIENT_HISTORY
                    ? 'Telemedicine request registered and the coordinators have been notified.'
                    : 'Hospital follow-up report registered for coordinator scheduling.'),
            'data' => $requestModel->load($this->workflow->requestRelations()),
            'statusCode' => 201,
        ], 201);
    }

    public function hospitals()
    {
        $user = auth()->user();
        if (! TelemedicineAccess::canSchedule($user)) {
            return $this->forbidden();
        }

        return response()->json([
            'data' => $this->eligibleHospitals()->get([
                'hospital_id',
                'hospital_name',
                'hospital_address',
                'hospital_code',
                'referral_type_id',
            ]),
            'statusCode' => 200,
        ]);
    }

    public function coordinators(int $hospitalId)
    {
        if (! TelemedicineAccess::canSchedule(auth()->user())) {
            return $this->forbidden();
        }
        if (! $this->eligibleHospitals()->whereKey($hospitalId)->exists()) {
            return response()->json(['message' => 'The selected hospital is not an eligible Zanzibar/internal telemedicine facility.', 'statusCode' => 422], 422);
        }

        $users = User::query()
            ->whereHas('hospitals', function ($query) use ($hospitalId): void {
                $query->where('hospitals.hospital_id', $hospitalId);
            })
            ->where(function ($query) use ($hospitalId): void {
                $query->whereHas('roles', fn ($roles) => $roles->where('name', TelemedicineAccess::ROLE_COORDINATOR))
                    ->orWhereHas('hospitalRoles', fn ($roles) => $roles
                        ->where('hospital_user.hospital_id', $hospitalId)
                        ->whereRaw('LOWER(hospital_roles.name) LIKE ?', ['%coordinator%']));
            })
            ->orderBy('first_name')
            ->get(['id', 'first_name', 'middle_name', 'last_name', 'email']);

        return response()->json(['data' => $users, 'statusCode' => 200]);
    }

    public function doctors(int $hospitalId)
    {
        if (! TelemedicineAccess::canSchedule(auth()->user())) {
            return $this->forbidden();
        }
        if (! $this->eligibleHospitals()->whereKey($hospitalId)->exists()) {
            return response()->json(['message' => 'The selected hospital is not an eligible Zanzibar/internal telemedicine facility.', 'statusCode' => 422], 422);
        }

        $users = User::query()
            ->whereHas('hospitals', function ($query) use ($hospitalId): void {
                $query->where('hospitals.hospital_id', $hospitalId);
            })
            ->where(function ($query) use ($hospitalId): void {
                $query->whereHas('roles', fn ($roles) => $roles->where('name', 'ROLE HOSPITAL USER'))
                    ->orWhereHas('hospitalRoles', fn ($roles) => $roles
                        ->where('hospital_user.hospital_id', $hospitalId)
                        ->whereRaw('LOWER(hospital_roles.name) LIKE ?', ['%doctor%']));
            })
            ->orderBy('first_name')
            ->get(['id', 'first_name', 'middle_name', 'last_name', 'email']);

        return response()->json(['data' => $users, 'statusCode' => 200]);
    }

    public function schedule(Request $request, int $id)
    {
        $user = auth()->user();
        if (! TelemedicineAccess::canSchedule($user)) {
            return $this->forbidden();
        }

        $telemedicineRequest = TelemedicineRequest::with('patient')->find($id);
        if (! $telemedicineRequest || ! TelemedicineAccess::canAccessRequest($user, $telemedicineRequest)) {
            return response()->json(['message' => 'Telemedicine request not found', 'statusCode' => 404], 404);
        }

        if (in_array($telemedicineRequest->origin, [
            TelemedicineWorkflowService::ORIGIN_PATIENT_HISTORY,
            TelemedicineWorkflowService::ORIGIN_HOSPITAL_FOLLOW_UP,
        ], true)) {
            return $this->scheduleCoordinatorFlow($request, $telemedicineRequest, $user);
        }

        $validator = Validator::make($request->all(), [
            'hospital_id' => ['required', 'integer'],
            'telemedicine_coordinator_id' => ['required', 'integer', 'exists:users,id'],
            'assigned_doctor_id' => ['required', 'integer', 'exists:users,id'],
            'scheduled_at' => ['required', 'date'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Validation failed', 'errors' => $validator->errors(), 'statusCode' => 422], 422);
        }

        $data = $validator->validated();
        $hospital = $this->eligibleHospitals()->find($data['hospital_id']);
        if (! $hospital) {
            return response()->json(['message' => 'Select an eligible Zanzibar/internal telemedicine hospital.', 'statusCode' => 422], 422);
        }

        $coordinator = $this->coordinatorForHospital((int) $data['telemedicine_coordinator_id'], (int) $hospital->hospital_id);
        if (! $coordinator) {
            return response()->json(['message' => 'Select an available Telemedicine Coordinator assigned to this hospital.', 'statusCode' => 422], 422);
        }

        $doctor = $this->doctorForHospital((int) $data['assigned_doctor_id'], (int) $hospital->hospital_id);
        if (! $doctor) {
            return response()->json(['message' => 'Select a doctor assigned to this hospital.', 'statusCode' => 422], 422);
        }

        $schedulable = [
            TelemedicineWorkflowService::STATUS_REGISTERED,
            TelemedicineWorkflowService::STATUS_AWAITING_BILL_VERIFICATION,
            TelemedicineWorkflowService::STATUS_APPOINTMENT_REQUESTED,
            TelemedicineWorkflowService::STATUS_APPOINTMENT_CONFIRMED,
        ];
        if (! in_array($telemedicineRequest->status, $schedulable, true)) {
            return response()->json(['message' => 'This request is not ready for appointment scheduling.', 'statusCode' => 409], 409);
        }

        [$previous, $scheduled] = DB::transaction(function () use ($telemedicineRequest, $hospital, $coordinator, $doctor, $data, $user, $schedulable): array {
            $lockedRequest = TelemedicineRequest::query()->lockForUpdate()->findOrFail($telemedicineRequest->getKey());
            if (! in_array($lockedRequest->status, $schedulable, true) || $lockedRequest->reports()->exists()) {
                throw ValidationException::withMessages(['scheduled_at' => 'This request is no longer available for scheduling.']);
            }

            $conflict = TelemedicineAppointment::query()
                ->where('assigned_doctor_id', $doctor->getKey())
                ->where('scheduled_at', $data['scheduled_at'])
                ->where('telemedicine_request_id', '<>', $telemedicineRequest->getKey())
                ->whereNotIn('status', ['cancelled', 'reschedule_requested'])
                ->lockForUpdate()
                ->exists();
            if ($conflict) {
                throw ValidationException::withMessages([
                    'scheduled_at' => 'The selected doctor already has a telemedicine appointment at that time.',
                ]);
            }

            $existing = $lockedRequest->appointments()
                ->latest('telemedicine_appointment_id')
                ->lockForUpdate()
                ->first();
            $previous = $existing?->scheduled_at;
            $changed = $previous && ! $previous->isSameMinute($data['scheduled_at']);
            if ($lockedRequest->status === TelemedicineWorkflowService::STATUS_APPOINTMENT_CONFIRMED && ! $changed) {
                throw ValidationException::withMessages(['scheduled_at' => 'Choose a different appointment date or time.']);
            }

            if ($existing && in_array($existing->status, ['proposed', 'confirmed'], true)) {
                $existing->update([
                    'hospital_id' => $hospital->hospital_id,
                    'telemedicine_coordinator_id' => $coordinator->id,
                    'assigned_doctor_id' => $doctor->id,
                    'scheduled_by' => $user->id,
                    'scheduled_at' => $data['scheduled_at'],
                    'status' => 'proposed',
                    'confirmed_at' => null,
                    'reviewed_at' => null,
                    'reviewed_by' => null,
                    'doctor_comments' => null,
                    'reschedule_reason' => null,
                ]);
                $appointment = $existing;
            } else {
                $appointment = TelemedicineAppointment::create([
                    'telemedicine_request_id' => $telemedicineRequest->getKey(),
                    'hospital_id' => $hospital->hospital_id,
                    'telemedicine_coordinator_id' => $coordinator->id,
                    'assigned_doctor_id' => $doctor->id,
                    'scheduled_by' => $user->id,
                    'scheduled_at' => $data['scheduled_at'],
                    'status' => 'proposed',
                ]);
            }

            $this->workflow->transition(
                $lockedRequest,
                TelemedicineWorkflowService::STATUS_APPOINTMENT_REQUESTED,
                $user,
                $changed ? 'appointment_rescheduled' : 'appointment_scheduled',
                [
                    'appointment_id' => $appointment->getKey(),
                    'hospital_id' => $hospital->hospital_id,
                    'previous_scheduled_at' => $previous,
                    'scheduled_at' => $appointment->scheduled_at,
                ],
            );

            return [$changed ? $previous : null, $appointment->scheduled_at];
        });

        $telemedicineRequest = $telemedicineRequest->fresh($this->workflow->requestRelations());
        if ($previous) {
            $this->workflow->notifyRescheduled($telemedicineRequest, $user, $previous, $scheduled);
        }
        $this->workflow->notifyAppointmentDoctor($telemedicineRequest, $user, $doctor);

        return $this->notificationResponse([
            'message' => $previous
                ? 'The new time was sent to the doctor for confirmation. The requester and patient history author have been notified.'
                : 'Telemedicine appointment proposed and the doctor has been notified.',
            'data' => $telemedicineRequest,
            'statusCode' => 201,
        ], 201);
    }

    public function appointmentDecision(Request $request, int $id)
    {
        $user = auth()->user();
        if (! TelemedicineAccess::canReviewAppointment($user)) {
            return $this->forbidden();
        }

        $telemedicineRequest = TelemedicineRequest::with(['latestAppointment.assignedDoctor', 'latestAppointment.coordinator', 'patient'])->find($id);
        if ($telemedicineRequest && in_array($telemedicineRequest->origin, [
            TelemedicineWorkflowService::ORIGIN_PATIENT_HISTORY,
            TelemedicineWorkflowService::ORIGIN_HOSPITAL_FOLLOW_UP,
        ], true)) {
            return response()->json([
                'message' => 'Coordinator-led requests do not require doctor appointment approval.',
                'statusCode' => 409,
            ], 409);
        }
        $appointment = $telemedicineRequest?->latestAppointment;
        if (! $telemedicineRequest || ! $appointment || ! $this->canReviewAppointment($user, $telemedicineRequest, $appointment)) {
            return response()->json(['message' => 'Telemedicine appointment not found', 'statusCode' => 404], 404);
        }

        $validator = Validator::make($request->all(), [
            'decision' => ['required', 'in:confirm,reschedule,additional_information'],
            'comments' => ['required', 'string', 'max:4000'],
            'scheduled_at' => ['nullable', 'date'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Validation failed', 'errors' => $validator->errors(), 'statusCode' => 422], 422);
        }

        $data = $validator->validated();
        if ($data['decision'] === 'reschedule' && empty($data['scheduled_at'])) {
            return response()->json(['message' => 'A new appointment date and time is required when requesting rescheduling.', 'statusCode' => 422], 422);
        }

        $previous = $appointment->scheduled_at;
        DB::transaction(function () use ($telemedicineRequest, $appointment, $data, $user): void {
            $appointment->doctor_comments = $data['comments'];
            $appointment->reviewed_by = $user->getKey();
            $appointment->reviewed_at = now();

            if ($data['decision'] === 'confirm') {
                $appointment->status = 'confirmed';
                $appointment->confirmed_at = now();
                $appointment->reschedule_reason = null;
                $appointment->save();
                $this->workflow->transition(
                    $telemedicineRequest,
                    TelemedicineWorkflowService::STATUS_APPOINTMENT_CONFIRMED,
                    $user,
                    'appointment_confirmed',
                    ['appointment_id' => $appointment->getKey(), 'comments' => $data['comments']],
                );
                return;
            }

            $appointment->status = $data['decision'] === 'reschedule'
                ? 'reschedule_requested'
                : 'additional_information_requested';
            $appointment->reschedule_reason = $data['decision'] === 'reschedule' ? $data['comments'] : null;
            if ($data['decision'] === 'reschedule') {
                $appointment->scheduled_at = $data['scheduled_at'];
            }
            $appointment->save();

            $this->workflow->transition(
                $telemedicineRequest,
                TelemedicineWorkflowService::STATUS_APPOINTMENT_REQUESTED,
                $user,
                $data['decision'] === 'reschedule' ? 'appointment_reschedule_requested' : 'appointment_information_requested',
                ['appointment_id' => $appointment->getKey(), 'comments' => $data['comments']],
            );
        });

        $telemedicineRequest = $telemedicineRequest->fresh($this->workflow->requestRelations());
        if ($data['decision'] === 'reschedule' && $previous && ! $previous->isSameMinute($appointment->scheduled_at)) {
            $this->workflow->notifyRescheduled($telemedicineRequest, $user, $previous, $appointment->scheduled_at);
        }
        if ($telemedicineRequest->latestAppointment?->coordinator
            && (int) $telemedicineRequest->latestAppointment->coordinator->getKey() !== (int) $user->getKey()) {
            $message = $data['decision'] === 'confirm'
                ? sprintf('Appointment %s was confirmed by the assigned doctor.', $telemedicineRequest->reference)
                : sprintf('Appointment %s requires follow-up: %s', $telemedicineRequest->reference, $data['comments']);
            $this->workflow->notifyAppointmentCoordinator(
                $telemedicineRequest,
                $user,
                $telemedicineRequest->latestAppointment->coordinator,
                $message,
            );
        }

        return $this->notificationResponse([
            'message' => $data['decision'] === 'confirm'
                ? 'Appointment confirmed.'
                : 'Appointment review saved and the coordinator can follow up.',
            'data' => $telemedicineRequest,
            'statusCode' => 200,
        ]);
    }

    public function storeReport(Request $request, int $id)
    {
        $user = auth()->user();
        if (! TelemedicineAccess::canManageReport($user)) {
            return $this->forbidden();
        }

        $telemedicineRequest = TelemedicineRequest::with(['latestAppointment.assignedDoctor', 'latestAppointment.coordinator', 'patient'])->find($id);
        if (! $telemedicineRequest || ! TelemedicineAccess::canAccessRequest($user, $telemedicineRequest)) {
            return response()->json(['message' => 'Telemedicine request not found', 'statusCode' => 404], 404);
        }

        $coordinatorFlow = in_array($telemedicineRequest->origin, [
            TelemedicineWorkflowService::ORIGIN_PATIENT_HISTORY,
            TelemedicineWorkflowService::ORIGIN_HOSPITAL_FOLLOW_UP,
        ], true);
        if ($coordinatorFlow && ! TelemedicineAccess::isCoordinator($user) && ! SuperAdminAccess::allowed($user)) {
            return $this->forbidden();
        }

        $validator = Validator::make($request->all(), self::REPORT_RULES);
        $validator->after(function ($validator) use ($request, $coordinatorFlow): void {
            if ($coordinatorFlow && ! $request->hasFile('report_file')) {
                $validator->errors()->add('report_file', 'Upload the telemedicine result file.');
            } elseif (! $coordinatorFlow && ! $request->filled('report_text') && ! $request->hasFile('report_file')) {
                $validator->errors()->add('report_text', 'Enter the consultation report or upload a report file.');
            }
        });
        if ($validator->fails()) {
            return response()->json(['message' => 'Validation failed', 'errors' => $validator->errors(), 'statusCode' => 422], 422);
        }

        if ($telemedicineRequest->status !== TelemedicineWorkflowService::STATUS_APPOINTMENT_CONFIRMED) {
            return response()->json(['message' => 'A confirmed appointment is required before recording a report.', 'statusCode' => 409], 409);
        }

        $appointment = $telemedicineRequest->latestAppointment;
        $file = $request->file('report_file');
        $path = $file?->store('telemedicine/reports', 'local');

        $origin = $telemedicineRequest->origin;
        $report = DB::transaction(function () use ($telemedicineRequest, $appointment, $user, $request, $file, $path, $coordinatorFlow, $origin): TelemedicineReport {
            $report = TelemedicineReport::create([
                'telemedicine_request_id' => $telemedicineRequest->getKey(),
                'telemedicine_appointment_id' => $appointment?->getKey(),
                'recorded_by' => $user->getKey(),
                'report_text' => $request->input('report_text'),
                'original_name' => $file?->getClientOriginalName(),
                'file_path' => $path,
                'mime_type' => $file?->getClientMimeType(),
                'file_size' => $file?->getSize(),
                'recorded_at' => now(),
            ]);

            if ($appointment) {
                $appointment->update(['status' => 'completed']);
            }

            $this->workflow->transition(
                $telemedicineRequest,
                TelemedicineWorkflowService::STATUS_REPORT_AVAILABLE,
                $user,
                'consultation_report_recorded',
                ['report_id' => $report->getKey(), 'appointment_id' => $appointment?->getKey(), 'origin' => $origin],
            );

            if ($coordinatorFlow) {
                $targetStatus = $origin === TelemedicineWorkflowService::ORIGIN_HOSPITAL_FOLLOW_UP
                    ? TelemedicineWorkflowService::STATUS_FOLLOW_UP_COMPLETE
                    : TelemedicineWorkflowService::STATUS_RETURNED_TO_HISTORY;
                $this->workflow->transition(
                    $telemedicineRequest,
                    $targetStatus,
                    $user,
                    $origin === TelemedicineWorkflowService::ORIGIN_HOSPITAL_FOLLOW_UP
                        ? 'hospital_follow_up_completed'
                        : 'returned_to_patient_history',
                    ['report_id' => $report->getKey()],
                );
            }

            return $report;
        });

        $telemedicineRequest = $telemedicineRequest->fresh($this->workflow->requestRelations());
        if ($coordinatorFlow) {
            $this->workflow->notifyRequestParties(
                $telemedicineRequest,
                $user,
                sprintf('The telemedicine result for request %s is now available.', $telemedicineRequest->reference),
            );
        } else {
            $this->workflow->notifyReportAvailable($telemedicineRequest, $user, $telemedicineRequest->latestAppointment?->assignedDoctor);
        }

        return $this->notificationResponse([
            'message' => $coordinatorFlow
                ? 'Telemedicine result saved and the requester and hospital history author have been notified.'
                : 'Consultation report recorded and the responsible doctor has been notified.',
            'data' => $report->load('recorder:id,first_name,middle_name,last_name'),
            'request' => $telemedicineRequest,
            'statusCode' => 201,
        ], 201);
    }

    public function updateReport(Request $request, int $requestId, int $reportId)
    {
        $user = auth()->user();
        if (! TelemedicineAccess::isCoordinator($user)) {
            return $this->forbidden();
        }

        $case = TelemedicineRequest::find($requestId);
        abort_unless($case && TelemedicineAccess::canAccessRequest($user, $case), 404);
        $data = $request->validate(self::REPORT_RULES);
        $file = $request->file('report_file');
        $newPath = null;

        try {
            $report = DB::transaction(function () use ($case, $reportId, $user, $data, $file, &$newPath) {
                $report = $case->reports()->whereKey($reportId)->lockForUpdate()->firstOrFail();
                abort_unless((int) $report->recorded_by === (int) $user->getKey(), 403);

                if (array_key_exists('report_text', $data)) {
                    $report->report_text = $data['report_text'];
                }
                if ($file) {
                    $newPath = TelemedicineCaseDocuments::storeFile($file, 'telemedicine/reports');
                    $report->fill([
                        'original_name' => $file->getClientOriginalName(),
                        'file_path' => $newPath,
                        'mime_type' => $file->getMimeType(),
                        'file_size' => $file->getSize(),
                    ]);
                }
                if (! $report->file_path && blank($report->report_text)) {
                    throw ValidationException::withMessages(['report_text' => 'Enter a summary or upload a result file.']);
                }
                if ($report->isDirty()) {
                    $report->save();
                    $this->workflow->recordEvent($case, 'consultation_report_updated', $case->status, $case->status, $user, [
                        'report_id' => $reportId,
                        'file_replaced' => $file !== null,
                    ]);
                }

                return $report;
            });
        } catch (\Throwable $error) {
            if ($newPath) {
                Storage::disk('local')->delete($newPath);
            }
            throw $error;
        }

        return response()->json(['message' => 'Telemedicine result updated.', 'data' => $report, 'statusCode' => 200]);
    }

    public function reportFile(int $requestId, int $reportId)
    {
        $report = TelemedicineReport::with('request')->where('telemedicine_request_id', $requestId)->find($reportId);
        if (! $report || ! $report->file_path || ! TelemedicineAccess::canAccessRequest(auth()->user(), $report->request)) {
            return response()->json(['message' => 'Report file not found', 'statusCode' => 404], 404);
        }

        $response = $this->inlineStoredFile($report->file_path, $report->original_name ?: 'telemedicine-report');
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function documentFile(int $requestId, int $documentId)
    {
        $document = TelemedicineRequestDocument::with('request')
            ->where('telemedicine_request_id', $requestId)
            ->find($documentId);
        if (! $document || ! TelemedicineAccess::canAccessRequest(auth()->user(), $document->request)) {
            return response()->json(['message' => 'Telemedicine document not found', 'statusCode' => 404], 404);
        }

        return $this->inlineStoredFile($document->file_path, $document->original_name);
    }

    public function recordDecision(Request $request, int $id)
    {
        $user = auth()->user();
        if (! TelemedicineAccess::canRecordDecision($user)) {
            return $this->forbidden();
        }

        $telemedicineRequest = TelemedicineRequest::with([
            'latestAppointment.assignedDoctor',
            'patient',
            'patientHistory',
            'referral',
        ])->find($id);
        if (! $telemedicineRequest || ! TelemedicineAccess::canAccessRequest($user, $telemedicineRequest)) {
            return response()->json(['message' => 'Telemedicine request not found', 'statusCode' => 404], 404);
        }

        if (in_array($telemedicineRequest->origin, [
            TelemedicineWorkflowService::ORIGIN_PATIENT_HISTORY,
            TelemedicineWorkflowService::ORIGIN_HOSPITAL_FOLLOW_UP,
        ], true)) {
            return response()->json([
                'message' => 'This result continues through the patient-history workflow and does not use a telemedicine decision.',
                'statusCode' => 409,
            ], 409);
        }

        $appointment = $telemedicineRequest->latestAppointment;
        if (! $this->canRecordDecision($user, $telemedicineRequest, $appointment)) {
            return response()->json(['message' => 'Only the responsible doctor may record the clinical decision.', 'statusCode' => 403], 403);
        }

        $validator = Validator::make($request->all(), [
            'decision' => ['required', 'in:completed_in_zbr,referral_required,additional_information'],
            'comments' => ['required', 'string', 'max:10000'],
            'reason_id' => ['nullable', 'integer', 'exists:reasons,reason_id'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Validation failed', 'errors' => $validator->errors(), 'statusCode' => 422], 422);
        }

        $data = $validator->validated();
        $result = DB::transaction(function () use ($telemedicineRequest, $appointment, $user, $data): array {
            $referral = null;
            if ($data['decision'] === TelemedicineWorkflowService::DECISION_REFERRAL_REQUIRED) {
                $referral = $this->workflow->createReferralForDecision($telemedicineRequest, $user, $data['reason_id'] ?? null);
            }

            $decision = TelemedicineDecision::create([
                'telemedicine_request_id' => $telemedicineRequest->getKey(),
                'telemedicine_appointment_id' => $appointment?->getKey(),
                'decided_by' => $user->getKey(),
                'decision' => $data['decision'],
                'comments' => $data['comments'],
                'referral_id' => $referral?->getKey(),
                'decided_at' => now(),
            ]);

            $targetStatus = match ($data['decision']) {
                TelemedicineWorkflowService::DECISION_COMPLETED_IN_ZBR => TelemedicineWorkflowService::STATUS_CLOSED,
                TelemedicineWorkflowService::DECISION_REFERRAL_REQUIRED => TelemedicineWorkflowService::STATUS_REFERRED,
                default => TelemedicineWorkflowService::STATUS_REPORT_AVAILABLE,
            };

            if ($targetStatus === TelemedicineWorkflowService::STATUS_REPORT_AVAILABLE) {
                $telemedicineRequest->update([
                    'final_decision' => $data['decision'],
                    'decision_comments' => $data['comments'],
                    'decision_by' => $user->getKey(),
                    'decision_at' => now(),
                ]);
                $this->workflow->recordEvent(
                    $telemedicineRequest,
                    'decision_recorded',
                    $telemedicineRequest->status,
                    $telemedicineRequest->status,
                    $user,
                    ['decision_id' => $decision->getKey(), 'decision' => $data['decision']],
                );
            } else {
                $telemedicineRequest->update([
                    'final_decision' => $data['decision'],
                    'decision_comments' => $data['comments'],
                    'decision_by' => $user->getKey(),
                    'decision_at' => now(),
                ]);
                $this->workflow->transition(
                    $telemedicineRequest,
                    $targetStatus,
                    $user,
                    'decision_recorded',
                    ['decision_id' => $decision->getKey(), 'decision' => $data['decision'], 'referral_id' => $referral?->getKey()],
                );
            }

            return [$decision, $referral];
        });

        return response()->json([
            'message' => $data['decision'] === TelemedicineWorkflowService::DECISION_REFERRAL_REQUIRED
                ? 'Decision recorded and the existing referral pathway has been started.'
                : ($data['decision'] === TelemedicineWorkflowService::DECISION_COMPLETED_IN_ZBR
                    ? 'Consultation completed in ZBR and the telemedicine pathway is closed.'
                    : 'Additional information requested; the telemedicine pathway remains open.'),
            'data' => $result[0]->load('referral'),
            'request' => $telemedicineRequest->fresh()->load($this->workflow->requestRelations()),
            'statusCode' => 200,
        ]);
    }

    public function followUpLetter(int $id)
    {
        $telemedicineRequest = TelemedicineRequest::with([
            'patient',
            'patientHistory.creator',
            'requestingFacility',
        ])->find($id);

        if (! $telemedicineRequest
            || ! TelemedicineAccess::canAccessRequest(auth()->user(), $telemedicineRequest)
            || $telemedicineRequest->origin !== TelemedicineWorkflowService::ORIGIN_HOSPITAL_FOLLOW_UP
            || $telemedicineRequest->status !== TelemedicineWorkflowService::STATUS_FOLLOW_UP_COMPLETE
            || ! $telemedicineRequest->next_appointment_date) {
            return response()->json(['message' => 'Follow-up letter is not available for this request.', 'statusCode' => 404], 404);
        }

        return response()->view('telemedicine.follow-up-letter', [
            'telemedicineRequest' => $telemedicineRequest,
        ]);
    }

    private function scheduleCoordinatorFlow(Request $request, TelemedicineRequest $telemedicineRequest, User $user)
    {
        if (! TelemedicineAccess::isCoordinator($user) && ! SuperAdminAccess::allowed($user)) {
            return $this->forbidden();
        }

        $validator = Validator::make($request->all(), [
            'scheduled_at' => ['required', 'date'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Validation failed', 'errors' => $validator->errors(), 'statusCode' => 422], 422);
        }

        if (! in_array($telemedicineRequest->status, [
            TelemedicineWorkflowService::STATUS_AWAITING_COORDINATOR,
            TelemedicineWorkflowService::STATUS_APPOINTMENT_CONFIRMED,
        ], true)) {
            return response()->json(['message' => 'This request is not ready for coordinator scheduling.', 'statusCode' => 409], 409);
        }

        [$previous, $scheduled] = DB::transaction(function () use ($telemedicineRequest, $user, $request): array {
            $lockedRequest = TelemedicineRequest::query()
                ->whereKey($telemedicineRequest->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($lockedRequest->status, [
                TelemedicineWorkflowService::STATUS_AWAITING_COORDINATOR,
                TelemedicineWorkflowService::STATUS_APPOINTMENT_CONFIRMED,
            ], true) || $lockedRequest->reports()->exists()) {
                throw ValidationException::withMessages(['scheduled_at' => 'This request is no longer available for scheduling.']);
            }

            $previous = $lockedRequest->coordinator_scheduled_at;
            if ($previous?->isSameMinute($request->input('scheduled_at'))) {
                throw ValidationException::withMessages(['scheduled_at' => 'Choose a different appointment date or time.']);
            }

            $lockedRequest->forceFill([
                'coordinator_scheduled_at' => $request->input('scheduled_at'),
                'telemedicine_coordinator_id' => $user->getKey(),
            ])->save();

            $this->workflow->transition(
                $lockedRequest,
                TelemedicineWorkflowService::STATUS_APPOINTMENT_CONFIRMED,
                $user,
                $previous ? 'coordinator_appointment_rescheduled' : 'coordinator_appointment_scheduled',
                ['previous_scheduled_at' => $previous, 'scheduled_at' => $lockedRequest->coordinator_scheduled_at],
            );

            return [$previous, $lockedRequest->coordinator_scheduled_at];
        });

        $telemedicineRequest = $telemedicineRequest->fresh($this->workflow->requestRelations());
        if ($previous) {
            $this->workflow->notifyRescheduled($telemedicineRequest, $user, $previous, $scheduled);
        } else {
            $this->workflow->notifyRequestParties(
                $telemedicineRequest,
                $user,
                sprintf('Telemedicine request %s is scheduled for %s.', $telemedicineRequest->reference, $scheduled->format('d M Y, H:i')),
            );
        }

        return $this->notificationResponse([
            'message' => $previous ? 'Telemedicine rescheduled and the requester and hospital history author were notified.' : 'Telemedicine scheduled and the requester and hospital history author were notified.',
            'data' => $telemedicineRequest,
            'statusCode' => $previous ? 200 : 201,
        ], $previous ? 200 : 201);
    }

    private function notificationResponse(array $payload, int $status = 200): JsonResponse
    {
        $response = response()->json($payload, $status);
        // On artisan serve, delimit the response before deferred mail runs.
        // Otherwise clients wait for the connection to close after termination.
        if (PHP_SAPI === 'cli-server') {
            $response->headers->set('Content-Length', (string) strlen($response->getContent()));
        }

        return $response;
    }

    private function eligibleHospitals()
    {
        return Hospital::query()
            ->whereNull('hospitals.deleted_at')
            ->where(function ($query): void {
                $query->whereHas('referralType', function ($type): void {
                    $type->whereRaw('UPPER(referral_type_code) = ?', ['REFTYPE3'])
                        ->orWhereRaw('UPPER(referral_type_name) = ?', ['INTERNAL']);
                })->orWhereRaw("LOWER(COALESCE(hospital_address, '')) LIKE ?", ['%zanzibar%']);
            });
    }

    private function coordinatorForHospital(int $userId, int $hospitalId): ?User
    {
        return User::query()
            ->whereKey($userId)
            ->whereHas('hospitals', fn ($query) => $query->where('hospitals.hospital_id', $hospitalId))
            ->where(function ($query) use ($hospitalId): void {
                $query->whereHas('roles', fn ($roles) => $roles->where('name', TelemedicineAccess::ROLE_COORDINATOR))
                    ->orWhereHas('hospitalRoles', fn ($roles) => $roles
                        ->where('hospital_user.hospital_id', $hospitalId)
                        ->whereRaw('LOWER(hospital_roles.name) LIKE ?', ['%coordinator%']));
            })
            ->first();
    }

    private function doctorForHospital(int $userId, int $hospitalId): ?User
    {
        return User::query()
            ->whereKey($userId)
            ->whereHas('hospitals', fn ($query) => $query->where('hospitals.hospital_id', $hospitalId))
            ->where(function ($query) use ($hospitalId): void {
                $query->whereHas('roles', fn ($roles) => $roles->where('name', 'ROLE HOSPITAL USER'))
                    ->orWhereHas('hospitalRoles', fn ($roles) => $roles
                        ->where('hospital_user.hospital_id', $hospitalId)
                        ->whereRaw('LOWER(hospital_roles.name) LIKE ?', ['%doctor%']));
            })
            ->first();
    }

    private function canReviewAppointment(User $user, TelemedicineRequest $request, TelemedicineAppointment $appointment): bool
    {
        if (SuperAdminAccess::allowed($user) || TelemedicineAccess::isDcs($user)) {
            return true;
        }

        return (int) $appointment->assigned_doctor_id === (int) $user->getKey()
            || (int) $appointment->telemedicine_coordinator_id === (int) $user->getKey();
    }

    private function canRecordDecision(User $user, TelemedicineRequest $request, ?TelemedicineAppointment $appointment): bool
    {
        if (SuperAdminAccess::allowed($user) || TelemedicineAccess::isDcs($user)) {
            return true;
        }

        return $appointment && (int) $appointment->assigned_doctor_id === (int) $user->getKey();
    }

    private function isPrivilegedQueueUser(User $user): bool
    {
        return SuperAdminAccess::allowed($user)
            || $user->hasAnyRole([
                'ROLE DG',
                'ROLE DIRECTOR GENERAL',
                TelemedicineAccess::ROLE_BILL_VERIFICATION,
                TelemedicineAccess::ROLE_DCS,
                'ROLE MEDICAL BOARD MEMBER',
            ]);
    }

    private function inlineStoredFile(string $path, string $name)
    {
        $disk = Storage::disk('local');
        if (! $disk->exists($path)) {
            return response()->json(['message' => 'Stored file not found', 'statusCode' => 404], 404);
        }

        return response()->file($disk->path($path), [
            'Content-Disposition' => 'inline; filename="'.addcslashes($name, "\\\"").'"',
        ]);
    }

    private function forbidden()
    {
        return response()->json(['message' => 'Forbidden', 'statusCode' => 403], 403);
    }

    private function canAccessPatient(User $user, Patient $patient): bool
    {
        if ($this->isPrivilegedQueueUser($user) || TelemedicineAccess::isCoordinator($user)) {
            return true;
        }

        if ((int) $patient->created_by === (int) $user->getKey()) {
            return true;
        }

        $hospitalIds = $user->hospitals()->pluck('hospitals.hospital_id')->all();
        if ($hospitalIds === []) {
            return false;
        }

        return $patient->creator?->hospitals()
            ->whereIn('hospitals.hospital_id', $hospitalIds)
            ->exists() === true;
    }
}
