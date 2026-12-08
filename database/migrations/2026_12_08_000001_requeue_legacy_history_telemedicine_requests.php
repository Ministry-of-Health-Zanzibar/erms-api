<?php

use App\Models\TelemedicineRequest;
use App\Models\User;
use App\Services\Telemedicine\TelemedicineWorkflowService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('telemedicine_requests')
            || ! Schema::hasColumn('telemedicine_requests', 'origin')
            || ! Schema::hasColumn('telemedicine_requests', 'patient_histories_id')
            || ! Schema::hasColumn('telemedicine_requests', 'telemedicine_coordinator_id')
            || ! Schema::hasColumn('telemedicine_requests', 'coordinator_scheduled_at')) {
            return;
        }

        $pendingLegacyRequests = DB::table('telemedicine_requests')
            ->whereNull('deleted_at')
            ->where('origin', 'legacy')
            ->whereNotNull('patient_histories_id')
            ->whereNull('telemedicine_coordinator_id')
            ->whereNull('coordinator_scheduled_at')
            ->whereIn('status', [
                'registered',
                'awaiting_bill_verification',
                'awaiting_coordinator',
                'appointment_requested',
            ]);

        if (Schema::hasTable('telemedicine_appointments')) {
            $pendingLegacyRequests->whereNotExists(function ($appointments): void {
                $appointments->selectRaw('1')
                    ->from('telemedicine_appointments')
                    ->whereColumn(
                        'telemedicine_appointments.telemedicine_request_id',
                        'telemedicine_requests.telemedicine_request_id',
                    )
                    ->whereNull('telemedicine_appointments.deleted_at');
            });
        }

        if (Schema::hasTable('telemedicine_reports')) {
            $pendingLegacyRequests->whereNotExists(function ($reports): void {
                $reports->selectRaw('1')
                    ->from('telemedicine_reports')
                    ->whereColumn(
                        'telemedicine_reports.telemedicine_request_id',
                        'telemedicine_requests.telemedicine_request_id',
                    );
            });
        }

        if (Schema::hasTable('telemedicine_decisions')) {
            $pendingLegacyRequests->whereNotExists(function ($decisions): void {
                $decisions->selectRaw('1')
                    ->from('telemedicine_decisions')
                    ->whereColumn(
                        'telemedicine_decisions.telemedicine_request_id',
                        'telemedicine_requests.telemedicine_request_id',
                    );
            });
        }

        $pendingLegacyRequests
            ->orderBy('telemedicine_request_id')
            ->chunkById(100, function ($requests): void {
                foreach ($requests as $request) {
                    $updated = DB::table('telemedicine_requests')
                        ->where('telemedicine_request_id', $request->telemedicine_request_id)
                        ->where('origin', 'legacy')
                        ->where('status', $request->status)
                        ->update([
                            'origin' => 'patient_history_workflow',
                            'status' => 'awaiting_coordinator',
                            'updated_at' => now(),
                        ]);

                    if (! $updated) {
                        continue;
                    }

                    if (Schema::hasTable('telemedicine_workflow_events')) {
                        DB::table('telemedicine_workflow_events')->insert([
                            'telemedicine_request_id' => $request->telemedicine_request_id,
                            'action' => 'legacy_request_requeued_to_coordinator',
                            'from_status' => $request->status,
                            'to_status' => 'awaiting_coordinator',
                            'actor_id' => null,
                            'metadata' => json_encode([
                                'from_origin' => 'legacy',
                                'to_origin' => 'patient_history_workflow',
                                'reason' => 'Unscheduled patient-history request moved to coordinator scheduling.',
                            ], JSON_THROW_ON_ERROR),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }

                    $requestModel = TelemedicineRequest::find($request->telemedicine_request_id);
                    $sender = $requestModel ? User::find($requestModel->created_by) : null;
                    if ($requestModel && $sender) {
                        try {
                            app(TelemedicineWorkflowService::class)->notifyCoordinators($requestModel, $sender);
                        } catch (\Throwable $exception) {
                            Log::warning('Could not notify coordinators about a requeued legacy telemedicine request', [
                                'telemedicine_request_id' => $request->telemedicine_request_id,
                                'error' => $exception->getMessage(),
                            ]);
                        }
                    }
                }
            }, 'telemedicine_request_id');
    }

    public function down(): void
    {
        // Keep migrated requests in the coordinator flow. Reverting origins or
        // statuses after they may have been scheduled would lose workflow state.
    }
};
