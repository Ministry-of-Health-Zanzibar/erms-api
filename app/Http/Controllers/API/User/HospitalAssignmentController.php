<?php

namespace App\Http\Controllers\API\User;

use App\Http\Controllers\Controller;
use App\Models\Hospital;
use App\Models\HospitalChangeRequest;
use App\Models\HospitalRole;
use App\Models\HospitalRoleChange;
use App\Models\User;
use App\Support\AuditService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HospitalAssignmentController extends Controller
{
    public function roles()
    {
        return response()->json([
            'data' => HospitalRole::query()->orderBy('name')->get(['id', 'name']),
            'statusCode' => 200,
        ]);
    }

    public function hospitals()
    {
        return response()->json([
            'data' => Hospital::query()->orderBy('hospital_name')->get(['hospital_id', 'hospital_name']),
            'statusCode' => 200,
        ]);
    }

    public function assignments(int $userId)
    {
        $this->authorizeManagement();
        User::findOrFail($userId);

        $assignments = DB::table('hospital_user')
            ->join('hospitals', 'hospitals.hospital_id', '=', 'hospital_user.hospital_id')
            ->leftJoin('hospital_roles', 'hospital_roles.id', '=', 'hospital_user.hospital_role_id')
            ->where('hospital_user.user_id', $userId)
            ->orderBy('hospitals.hospital_name')
            ->get([
                'hospital_user.hospital_id',
                'hospital_user.hospital_role_id',
                'hospitals.hospital_name',
                'hospital_roles.name as hospital_role',
            ]);

        return response()->json(['data' => $assignments, 'statusCode' => 200]);
    }

    public function assign(Request $request, int $userId)
    {
        $this->authorizeManagement();
        $validated = $request->validate([
            'hospital_id' => ['required', 'integer', 'exists:hospitals,hospital_id'],
            'hospital_role_id' => ['nullable', 'required_without:new_role', 'integer', 'exists:hospital_roles,id'],
            'new_role' => ['nullable', 'required_without:hospital_role_id', 'string', 'max:255'],
        ]);

        $user = User::findOrFail($userId);

        try {
            $assignment = DB::transaction(function () use ($validated, $user): array {
                $role = $this->resolveRole($validated);
                $alreadyAssigned = DB::table('hospital_user')
                    ->where('user_id', $user->getKey())
                    ->where('hospital_id', $validated['hospital_id'])
                    ->exists();

                if ($alreadyAssigned) {
                    throw ValidationException::withMessages([
                        'hospital_id' => 'This user is already assigned to the selected hospital.',
                    ]);
                }

                $now = now();
                DB::table('hospital_user')->insert([
                    'user_id' => $user->getKey(),
                    'hospital_id' => $validated['hospital_id'],
                    'hospital_role_id' => $role->id,
                    'assigned_by' => auth()->id(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->recordRoleChange($user, (int) $validated['hospital_id'], null, $role);

                return [
                    'hospital_id' => (int) $validated['hospital_id'],
                    'hospital_role_id' => $role->id,
                    'hospital_role' => $role->name,
                ];
            });
        } catch (UniqueConstraintViolationException $exception) {
            $submittedRole = preg_replace('/\s+/u', ' ', trim((string) ($validated['new_role'] ?? '')));
            $roleWasCreatedElsewhere = $submittedRole !== ''
                && HospitalRole::query()->where('normalized_name', hash('sha256', mb_strtolower($submittedRole)))->exists();

            if (! $roleWasCreatedElsewhere) {
                throw ValidationException::withMessages([
                    'hospital_id' => 'This user is already assigned to the selected hospital.',
                ]);
            }

            throw ValidationException::withMessages([
                'new_role' => 'This role already exists. Select the existing role from the list.',
            ]);
        }

        AuditService::record('hospital_assigned', 'hospital_user', $user, [], $assignment, 'Hospital assigned to user');

        return response()->json([
            'message' => 'Hospital assigned successfully.',
            'data' => $assignment,
            'statusCode' => 200,
        ]);
    }

    public function updateAssignment(Request $request, int $userId)
    {
        $this->authorizeManagement();
        $validated = $request->validate([
            'current_hospital_id' => ['required', 'integer', 'exists:hospitals,hospital_id'],
            'hospital_id' => ['required', 'integer', 'exists:hospitals,hospital_id'],
            'hospital_role_id' => ['required', 'integer', 'exists:hospital_roles,id'],
        ]);
        $user = User::findOrFail($userId);

        $result = DB::transaction(function () use ($validated, $user): array {
            $current = DB::table('hospital_user')
                ->where('user_id', $user->getKey())
                ->where('hospital_id', $validated['current_hospital_id'])
                ->lockForUpdate()
                ->first();

            if (! $current) {
                throw ValidationException::withMessages([
                    'current_hospital_id' => 'The user is not assigned to the selected current hospital.',
                ]);
            }

            $destinationId = (int) $validated['hospital_id'];
            if ($destinationId !== (int) $validated['current_hospital_id'] && DB::table('hospital_user')
                ->where('user_id', $user->getKey())
                ->where('hospital_id', $destinationId)
                ->exists()) {
                throw ValidationException::withMessages([
                    'hospital_id' => 'The user is already assigned to the destination hospital.',
                ]);
            }

            $oldHospital = Hospital::findOrFail((int) $validated['current_hospital_id']);
            $newHospital = Hospital::findOrFail($destinationId);
            $oldRole = $current->hospital_role_id ? HospitalRole::find($current->hospital_role_id) : null;
            $newRole = HospitalRole::findOrFail((int) $validated['hospital_role_id']);

            DB::table('hospital_user')
                ->where('id', $current->id)
                ->update([
                    'hospital_id' => $destinationId,
                    'hospital_role_id' => $newRole->id,
                    'assigned_by' => auth()->id(),
                    'updated_at' => now(),
                ]);

            if ((int) $current->hospital_role_id !== (int) $newRole->id) {
                $this->recordRoleChange($user, $destinationId, $oldRole, $newRole);
            }

            AuditService::record(
                'hospital_assignment_changed',
                'hospital_user',
                $user,
                ['hospital_id' => $oldHospital->hospital_id, 'hospital' => $oldHospital->hospital_name, 'hospital_role' => $oldRole?->name],
                ['hospital_id' => $newHospital->hospital_id, 'hospital' => $newHospital->hospital_name, 'hospital_role' => $newRole->name],
                'User hospital assignment changed'
            );

            return [
                'hospital_id' => $newHospital->hospital_id,
                'hospital_name' => $newHospital->hospital_name,
                'hospital_role_id' => $newRole->id,
                'hospital_role' => $newRole->name,
            ];
        });

        return response()->json([
            'message' => 'Hospital assignment updated successfully.',
            'data' => $result,
            'statusCode' => 200,
        ]);
    }

    public function updateMyRole(Request $request)
    {
        $validated = $request->validate([
            'hospital_id' => ['required', 'integer', 'exists:hospitals,hospital_id'],
            'hospital_role_id' => ['required', 'integer', 'exists:hospital_roles,id'],
        ]);

        $user = auth()->user();
        $result = DB::transaction(function () use ($validated, $user): array {
            $assignment = DB::table('hospital_user')
                ->where('user_id', $user->getKey())
                ->where('hospital_id', $validated['hospital_id'])
                ->lockForUpdate()
                ->first();

            if (! $assignment) {
                throw ValidationException::withMessages([
                    'hospital_id' => 'You are not assigned to the selected hospital.',
                ]);
            }

            $previousRole = $assignment->hospital_role_id ? HospitalRole::find($assignment->hospital_role_id) : null;
            $newRole = HospitalRole::findOrFail((int) $validated['hospital_role_id']);

            if ((int) $assignment->hospital_role_id !== (int) $newRole->id) {
                DB::table('hospital_user')->where('id', $assignment->id)->update([
                    'hospital_role_id' => $newRole->id,
                    'updated_at' => now(),
                ]);
                $this->recordRoleChange($user, (int) $validated['hospital_id'], $previousRole, $newRole);
            }

            return [
                'hospital_id' => (int) $validated['hospital_id'],
                'hospital_role_id' => $newRole->id,
                'hospital_role' => $newRole->name,
            ];
        });

        return response()->json([
            'message' => 'Hospital role updated successfully.',
            'data' => $result,
            'statusCode' => 200,
        ]);
    }

    public function requestChange(Request $request)
    {
        $validated = $request->validate([
            'current_hospital_id' => ['required', 'integer', 'exists:hospitals,hospital_id'],
            'requested_hospital_id' => ['required', 'integer', 'different:current_hospital_id', 'exists:hospitals,hospital_id'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        $user = auth()->user();
        $currentAssignment = DB::table('hospital_user')
            ->where('user_id', $user->getKey())
            ->where('hospital_id', $validated['current_hospital_id'])
            ->first();

        if (! $currentAssignment) {
            throw ValidationException::withMessages([
                'current_hospital_id' => 'You are not assigned to the selected hospital.',
            ]);
        }

        if (DB::table('hospital_user')->where('user_id', $user->getKey())->where('hospital_id', $validated['requested_hospital_id'])->exists()) {
            throw ValidationException::withMessages([
                'requested_hospital_id' => 'You are already assigned to the requested hospital.',
            ]);
        }

        $pendingRequest = HospitalChangeRequest::query()
            ->where('user_id', $user->getKey())
            ->where('current_hospital_id', $validated['current_hospital_id'])
            ->where('status', 'pending')
            ->exists();

        if ($pendingRequest) {
            throw ValidationException::withMessages([
                'current_hospital_id' => 'A hospital change request for this assignment is already pending.',
            ]);
        }

        $currentHospital = Hospital::findOrFail((int) $validated['current_hospital_id']);
        $requestedHospital = Hospital::findOrFail((int) $validated['requested_hospital_id']);
        $changeRequest = HospitalChangeRequest::create([
            'user_id' => $user->getKey(),
            'current_hospital_id' => $currentHospital->hospital_id,
            'current_hospital_name' => $currentHospital->hospital_name,
            'requested_hospital_id' => $requestedHospital->hospital_id,
            'requested_hospital_name' => $requestedHospital->hospital_name,
            'reason' => trim($validated['reason']),
            'status' => 'pending',
        ]);

        AuditService::record('hospital_change_requested', 'hospital_change_requests', $changeRequest, [], [
            'current_hospital_id' => $currentHospital->hospital_id,
            'requested_hospital_id' => $requestedHospital->hospital_id,
        ], 'Hospital change requested');

        return response()->json([
            'message' => 'Hospital change request submitted.',
            'data' => $changeRequest,
            'statusCode' => 201,
        ], 201);
    }

    public function myRequests()
    {
        $requests = HospitalChangeRequest::query()
            ->where('user_id', auth()->id())
            ->latest()
            ->get();

        return response()->json(['data' => $requests, 'statusCode' => 200]);
    }

    public function requests()
    {
        $this->authorizeManagement();

        $requests = HospitalChangeRequest::query()
            ->with('user:id,first_name,middle_name,last_name,email')
            ->latest()
            ->get();

        return response()->json(['data' => $requests, 'statusCode' => 200]);
    }

    public function reviewRequest(Request $request, int $requestId)
    {
        $this->authorizeManagement();
        $validated = $request->validate([
            'status' => ['required', 'in:approved,rejected'],
            'review_note' => ['nullable', 'string', 'max:2000'],
        ]);

        $reviewedRequest = DB::transaction(function () use ($validated, $requestId) {
            $changeRequest = HospitalChangeRequest::query()->lockForUpdate()->findOrFail($requestId);
            if ($changeRequest->status !== 'pending') {
                throw ValidationException::withMessages(['status' => 'This request has already been reviewed.']);
            }

            if ($validated['status'] === 'approved') {
                $assignment = DB::table('hospital_user')
                    ->where('user_id', $changeRequest->user_id)
                    ->where('hospital_id', $changeRequest->current_hospital_id)
                    ->lockForUpdate()
                    ->first();

                if (! $assignment) {
                    throw ValidationException::withMessages([
                        'status' => 'The user is no longer assigned to the requested current hospital.',
                    ]);
                }

                $destinationExists = DB::table('hospital_user')
                    ->where('user_id', $changeRequest->user_id)
                    ->where('hospital_id', $changeRequest->requested_hospital_id)
                    ->exists();

                if ($destinationExists) {
                    throw ValidationException::withMessages([
                        'status' => 'The user is already assigned to the requested hospital.',
                    ]);
                }

                DB::table('hospital_user')->where('id', $assignment->id)->update([
                    'hospital_id' => $changeRequest->requested_hospital_id,
                    'assigned_by' => auth()->id(),
                    'updated_at' => now(),
                ]);

                $user = User::findOrFail($changeRequest->user_id);
                AuditService::record('hospital_assignment_changed', 'hospital_user', $user,
                    ['hospital_id' => $changeRequest->current_hospital_id, 'hospital' => $changeRequest->current_hospital_name],
                    ['hospital_id' => $changeRequest->requested_hospital_id, 'hospital' => $changeRequest->requested_hospital_name],
                    'Hospital change request approved');
            }

            $changeRequest->status = $validated['status'];
            $changeRequest->reviewed_by = auth()->id();
            $changeRequest->reviewed_by_name = auth()->user()->full_name;
            $changeRequest->review_note = $validated['review_note'] ?? null;
            $changeRequest->reviewed_at = now();
            $changeRequest->save();

            AuditService::record('hospital_change_request_reviewed', 'hospital_change_requests', $changeRequest,
                ['status' => 'pending'], ['status' => $changeRequest->status], 'Hospital change request reviewed');

            return $changeRequest->load('user:id,first_name,middle_name,last_name,email');
        });

        return response()->json([
            'message' => 'Hospital change request '.$reviewedRequest->status.'.',
            'data' => $reviewedRequest,
            'statusCode' => 200,
        ]);
    }

    private function resolveRole(array $validated): HospitalRole
    {
        if (! empty($validated['hospital_role_id'])) {
            return HospitalRole::findOrFail((int) $validated['hospital_role_id']);
        }

        $name = preg_replace('/\s+/u', ' ', trim((string) $validated['new_role']));
        if ($name === '') {
            throw ValidationException::withMessages(['new_role' => 'Enter a role name.']);
        }
        $normalizedName = hash('sha256', mb_strtolower($name));
        if (HospitalRole::query()->where('normalized_name', $normalizedName)->exists()) {
            throw ValidationException::withMessages([
                'new_role' => 'This role already exists. Select the existing role from the list.',
            ]);
        }

        try {
            return HospitalRole::create(['name' => $name, 'normalized_name' => $normalizedName]);
        } catch (UniqueConstraintViolationException $exception) {
            throw ValidationException::withMessages([
                'new_role' => 'This role already exists. Select the existing role from the list.',
            ]);
        }
    }

    private function recordRoleChange(User $user, int $hospitalId, ?HospitalRole $previousRole, ?HospitalRole $newRole): void
    {
        $hospital = Hospital::findOrFail($hospitalId);
        $actor = auth()->user();

        HospitalRoleChange::create([
            'user_id' => $user->getKey(),
            'user_name' => $user->full_name,
            'hospital_id' => $hospital->hospital_id,
            'hospital_name' => $hospital->hospital_name,
            'previous_role_id' => $previousRole?->id,
            'previous_role_name' => $previousRole?->name,
            'new_role_id' => $newRole?->id,
            'new_role_name' => $newRole?->name,
            'changed_by' => $actor?->getKey(),
            'changed_by_name' => $actor?->full_name,
            'ip_address' => request()->ip(),
        ]);

        AuditService::record('hospital_role_changed', 'hospital_user', $user,
            ['hospital_id' => $hospital->hospital_id, 'role' => $previousRole?->name],
            ['hospital_id' => $hospital->hospital_id, 'role' => $newRole?->name],
            'Hospital role changed');
    }

    private function authorizeManagement(): void
    {
        $actor = auth()->user();
        abort_unless($actor->hasRole('ROLE ADMIN') || $actor->can('Assign Hospital'), 403, 'Forbidden');
    }
}
