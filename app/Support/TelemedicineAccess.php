<?php

namespace App\Support;

use App\Models\TelemedicineRequest;
use App\Models\PatientHistory;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class TelemedicineAccess
{
    public const ROLE_COORDINATOR = 'ROLE TELEMEDICINE COORDINATOR';
    public const ROLE_BILL_VERIFICATION = 'ROLE BILL VERIFICATION OFFICER';
    public const ROLE_DCS = 'ROLE MKURUGENZI TIBA';

    private function __construct()
    {
    }

    public static function isBillVerificationOfficer(?User $user): bool
    {
        return (bool) $user && $user->hasRole(self::ROLE_BILL_VERIFICATION);
    }

    public static function isCoordinator(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        if ($user->hasRole(self::ROLE_COORDINATOR)) {
            return true;
        }

        return DB::table('hospital_user')
            ->join('hospital_roles', 'hospital_roles.id', '=', 'hospital_user.hospital_role_id')
            ->where('user_id', $user->getKey())
            ->whereRaw('LOWER(hospital_roles.name) LIKE ?', ['%coordinator%'])
            ->exists();
    }

    public static function isDcs(?User $user): bool
    {
        return (bool) $user && $user->hasAnyRole([self::ROLE_DCS, 'ROLE SUPERVISOR']);
    }

    public static function isHospitalDoctor(?User $user): bool
    {
        if (! $user || SuperAdminAccess::allowed($user)) {
            return false;
        }

        return $user->hasRole('ROLE HOSPITAL USER')
            || DB::table('hospital_user')
                ->join('hospital_roles', 'hospital_roles.id', '=', 'hospital_user.hospital_role_id')
                ->where('user_id', $user->getKey())
                ->whereRaw('LOWER(hospital_roles.name) LIKE ?', ['%doctor%'])
                ->exists();
    }

    public static function canView(?User $user): bool
    {
        return (bool) $user && (
            SuperAdminAccess::allowed($user)
            || $user->can('View Telemedicine')
            || $user->can('View Patient History')
            || $user->can('View History')
            || $user->can('View Referral')
            || $user->hasAnyRole([
                'ROLE DG',
                'ROLE DIRECTOR GENERAL',
                self::ROLE_BILL_VERIFICATION,
                self::ROLE_COORDINATOR,
                self::ROLE_DCS,
                'ROLE HOSPITAL USER',
                'ROLE MEDICAL BOARD MEMBER',
            ])
            || self::isCoordinator($user)
        );
    }

    public static function canCreate(?User $user): bool
    {
        return (bool) $user && (
            SuperAdminAccess::allowed($user)
            || $user->can('Create Telemedicine Request')
            || self::isDcs($user)
            || self::isCoordinator($user)
            || self::isHospitalDoctor($user)
            || $user->hasAnyRole(['ROLE DG', 'ROLE DIRECTOR GENERAL', 'ROLE MEDICAL BOARD MEMBER'])
        );
    }

    public static function canSchedule(?User $user): bool
    {
        return (bool) $user && (
            SuperAdminAccess::allowed($user)
            || $user->can('Schedule Telemedicine Appointment')
            || self::isBillVerificationOfficer($user)
            || self::isCoordinator($user)
        );
    }

    public static function canReviewAppointment(?User $user): bool
    {
        return (bool) $user && (
            SuperAdminAccess::allowed($user)
            || $user->can('Review Telemedicine Appointment')
            || self::isHospitalDoctor($user)
            || self::isCoordinator($user)
        );
    }

    public static function canManageReport(?User $user): bool
    {
        return (bool) $user && (
            SuperAdminAccess::allowed($user)
            || $user->can('Manage Telemedicine Report')
            || self::isHospitalDoctor($user)
            || self::isCoordinator($user)
        );
    }

    public static function canRecordDecision(?User $user): bool
    {
        return (bool) $user && (
            SuperAdminAccess::allowed($user)
            || $user->can('Record Telemedicine Decision')
            || self::isHospitalDoctor($user)
        );
    }

    public static function canAccessRequest(?User $user, ?TelemedicineRequest $request): bool
    {
        if (! $user || ! $request) {
            return false;
        }

        if (SuperAdminAccess::allowed($user)
            || $user->hasAnyRole([
                'ROLE DG',
                'ROLE DIRECTOR GENERAL',
                self::ROLE_BILL_VERIFICATION,
                self::ROLE_DCS,
                'ROLE MEDICAL BOARD MEMBER',
            ])) {
            return true;
        }

        if ((int) $request->created_by === (int) $user->getKey()
            || (int) $request->requesting_doctor_id === (int) $user->getKey()) {
            return true;
        }

        if (in_array($request->origin, ['legacy', 'patient_history_workflow', 'hospital_follow_up'], true)
            && ($user->can('View Telemedicine') || $user->can('View Patient History') || $user->can('View History') || $user->can('View Referral'))
            && $request->patient_histories_id) {
            if ($user->can('View Referral') && app(HospitalDoctorAccess::class)->hospitalIds($user) === null) {
                return PatientHistory::query()
                    ->whereKey($request->patient_histories_id)
                    ->exists();
            }

            return PatientHistory::query()
                ->whereKey($request->patient_histories_id)
                ->whereHas('patient', fn ($patient) => PatientVisibility::apply($patient, $user))
                ->exists();
        }

        $request->loadMissing('patient.creator.hospitals', 'patientHistory.creator', 'patientHistory.patient.creator.hospitals', 'appointments');
        if ((int) ($request->patient?->created_by ?? 0) === (int) $user->getKey()) {
            return true;
        }
        if ((int) ($request->patientHistory?->created_by ?? 0) === (int) $user->getKey()) {
            return true;
        }

        if (self::isCoordinator($user)) {
            $hospitalIds = $user->hospitals()->pluck('hospitals.hospital_id')->map(fn ($id) => (int) $id)->all();
            return (int) $request->telemedicine_coordinator_id === (int) $user->getKey()
                || in_array($request->origin, ['patient_history_workflow', 'hospital_follow_up'], true)
                || $request->appointments->contains(fn ($appointment): bool => in_array((int) $appointment->hospital_id, $hospitalIds, true)
                || (int) $appointment->telemedicine_coordinator_id === (int) $user->getKey());
        }

        if (self::isHospitalDoctor($user)) {
            $hospitalIds = $user->hospitals()->pluck('hospitals.hospital_id')->map(fn ($id) => (int) $id)->all();
            $patientCreator = $request->patientHistory?->patient?->creator ?: $request->patient?->creator;
            if ($hospitalIds !== [] && $patientCreator?->hospitals()->whereIn('hospitals.hospital_id', $hospitalIds)->exists()) {
                return true;
            }

            return $request->appointments->contains(fn ($appointment): bool => (int) $appointment->assigned_doctor_id === (int) $user->getKey());
        }

        return false;
    }
}
