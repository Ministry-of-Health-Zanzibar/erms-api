<?php

namespace App\Services;

use App\Models\BoardedOutLetter;
use App\Models\Hospital;
use App\Models\HospitalLetter;
use App\Models\PatientHistoryWorkflowEvent;
use App\Models\Referral;
use App\Models\ReferralLetter;
use App\Models\Treatment;
use App\Support\AuditService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class ConfirmedHospitalChangeService
{
    public const WORKFLOW_ACTION = 'confirmed_hospital_changed';

    /** @return array{referral: Referral, letter_reissued: bool} */
    public function change(int $id, int $hospitalId, ?int $expectedHospitalId, string $reason): array
    {
        return DB::transaction(function () use ($id, $hospitalId, $expectedHospitalId, $reason): array {
            $current = Referral::findOrFail($id);
            // Match the lock order used by workflow undo.
            $history = $current->patientHistory()->lockForUpdate()->first();
            $referral = Referral::query()->lockForUpdate()->findOrFail($id);

            if ($referral->status !== 'Confirmed') {
                throw new ConflictHttpException('The referral must still be confirmed to change its hospital.');
            }

            $oldHospitalId = $referral->hospital_id === null ? null : (int) $referral->hospital_id;
            if ($expectedHospitalId !== $oldHospitalId || $referral->patient_histories_id !== $current->patient_histories_id) {
                throw new ConflictHttpException('This referral has changed. Refresh the list and try again.');
            }

            $destination = Hospital::query()->sharedLock()->find($hospitalId);
            if (! $destination || $oldHospitalId === $hospitalId) {
                throw ValidationException::withMessages(['hospital_id' => 'Select a different active hospital.']);
            }

            $this->checkDependencies($referral);

            $letters = ReferralLetter::query()->where('referral_id', $id)
                ->withExists('printEvents')
                ->latest('referral_letter_id')
                ->lockForUpdate()->get();
            $issued = $letters->contains(fn (ReferralLetter $letter): bool => $letter->is_printed
                || $letter->printed_at !== null || $letter->print_count > 0 || $letter->print_events_exists);
            $oldHospital = $oldHospitalId === null ? null : Hospital::withTrashed()->find($oldHospitalId);
            $replacement = $issued ? $this->replaceLetter($referral, $letters, [
                'hospital_id' => $oldHospitalId,
                'hospital_name' => $oldHospital?->hospital_name,
                'hospital_address' => $oldHospital?->hospital_address,
                'contact_number' => $oldHospital?->contact_number,
                'hospital_email' => $oldHospital?->hospital_email,
            ]) : null;

            $referral->update(['hospital_id' => $hospitalId]);

            $context = [
                'referral_id' => $id,
                'reason' => $reason,
                'old_hospital_id' => $oldHospitalId,
                'new_hospital_id' => $hospitalId,
                'superseded_letter_ids' => $issued ? $letters->modelKeys() : [],
                'replacement_letter_id' => $replacement?->getKey(),
            ];
            if ($history) {
                PatientHistoryWorkflowEvent::create([
                    'patient_histories_id' => $history->getKey(),
                    'action' => self::WORKFLOW_ACTION,
                    'from_status' => $history->status,
                    'to_status' => $history->status,
                    'actor_id' => auth()->id(),
                    'metadata' => ['context' => $context],
                ]);
            }

            AuditService::record(
                self::WORKFLOW_ACTION,
                'referrals',
                $referral,
                ['hospital_id' => $oldHospitalId, 'hospital_name' => $oldHospital?->hospital_name],
                ['hospital_id' => $hospitalId, 'hospital_name' => $destination->hospital_name],
                'Confirmed referral hospital changed',
                $context,
            );

            return ['referral' => $referral->setRelation('hospital', $destination), 'letter_reissued' => $issued];
        }, 3);
    }

    private function checkDependencies(Referral $referral): void
    {
        $id = $referral->getKey();
        if ($referral->hospitalLetters()->withTrashed()->exists()
            || HospitalLetter::withTrashed()->where('transferred_referral_id', $id)->exists()
            || $referral->children()->withTrashed()->exists()
            || BoardedOutLetter::withTrashed()->where('referral_id', $id)->exists()
            || Treatment::withTrashed()->where('referral_id', $id)->exists()
            || $referral->referralFlights()->withTrashed()->exists()
            || $referral->bills()->withTrashed()->exists()) {
            throw new ConflictHttpException(
                'This referral has follow-up, transfer, boarded-out, treatment, travel or billing records. Use the transfer workflow or arrange a reviewed correction.',
            );
        }
    }

    private function replaceLetter(Referral $referral, Collection $letters, array $recipient): ReferralLetter
    {
        $current = $letters->first();
        foreach ($letters as $letter) {
            $letter->forceFill(['superseded_hospital' => $recipient])->save();
            $letter->delete();
        }

        return ReferralLetter::create([
            'referral_id' => $referral->getKey(),
            'letter_text' => $current->letter_text,
            'start_date' => $current->start_date,
            'end_date' => $current->end_date,
            'created_by' => auth()->id(),
        ]);
    }
}
