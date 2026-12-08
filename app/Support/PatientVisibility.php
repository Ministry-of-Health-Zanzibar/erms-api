<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class PatientVisibility
{
    private const DATA_ENTRY_EMAILS = [
        'medicalboard@mohz.go.tz',
        'hospital@mohz.go.tz',
        'mkurugenzi@mohz.go.tz',
        'dguser@mohz.go.tz',
    ];

    public static function apply(Builder $patients, User $viewer, bool $dataEntryQueue = false): void
    {
        if (SuperAdminAccess::allowed($viewer)) {
            return;
        }

        if (in_array($viewer->email, self::DATA_ENTRY_EMAILS, true)) {
            if ($dataEntryQueue) {
                $patients->whereHas('creator', fn (Builder $creator) => $creator->whereIn('email', self::DATA_ENTRY_EMAILS));
            }

            return;
        }

        if ($viewer->hasAnyRole([
            'ROLE MEDICAL BOARD MEMBER',
            'ROLE MKURUGENZI TIBA',
            'ROLE SUPERVISOR',
            'ROLE DIRECTOR GENERAL',
            'ROLE DG',
            'ROLE BILL VERIFICATION OFFICER',
            'ROLE TELEMEDICINE COORDINATOR',
        ])) {
            return;
        }

        if ($viewer->hospitalRoles()
            ->whereRaw('LOWER(hospital_roles.name) LIKE ?', ['%coordinator%'])
            ->exists()) {
            return;
        }

        // The submitting hospital is derived from the patient's creator, as in case reports.
        $viewerHospitals = $viewer->hospitals()->getQuery()->select('hospitals.hospital_id');

        $patients->where(function (Builder $visible) use ($viewer, $viewerHospitals): void {
            $visible->where('patients.created_by', $viewer->getKey())
                ->orWhereHas('creator', function (Builder $creator) use ($viewerHospitals): void {
                    $creator->withTrashed()->where(function (Builder $source) use ($viewerHospitals): void {
                        $source->whereIn('email', self::DATA_ENTRY_EMAILS)
                            ->orWhereHas('hospitals', fn (Builder $hospital) => $hospital->whereIn('hospitals.hospital_id', $viewerHospitals));
                    });
                });
        });
    }
}
