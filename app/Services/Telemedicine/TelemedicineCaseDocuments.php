<?php

namespace App\Services\Telemedicine;

use App\Models\PatientFile;
use App\Models\PatientHistory;
use App\Models\TelemedicineRequest;
use Dompdf\Dompdf;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

final class TelemedicineCaseDocuments
{
    public const UPLOAD_RULES = ['file', 'mimes:pdf,jpg,jpeg,png', 'max:2048'];

    private const IDENTITY = ['birth_file', 'passport_file'];

    private const LABELS = [
        'history_file' => 'Referral letter',
        'birth_file' => 'Birth certificate',
        'passport_file' => 'Passport',
<<<<<<< HEAD
        'mri_file' => 'MRI report',
=======
        'mri_file' => 'Investigation result',
>>>>>>> itsmryussuf
    ];

    public static function storeFile(UploadedFile $file, string $directory): string
    {
        $path = $file->store($directory, 'local');
        if (! $path) {
            throw new RuntimeException('Unable to store the patient document.');
        }

        return $path;
    }

    public function saveIdentityFiles(TelemedicineRequest $case, Request $request): void
    {
        $paths = [];
        try {
            foreach (self::IDENTITY as $field) {
                if (! $request->hasFile($field)) {
                    continue;
                }

                $file = $request->file($field);
                $paths[] = $path = self::storeFile($file, 'telemedicine/identity/'.$case->getKey());
                PatientFile::create([
                    'telemedicine_request_id' => $case->getKey(),
                    'patient_id' => $case->patient_id,
                    'file_name' => $file->getClientOriginalName(),
                    'file_path' => $path,
                    'file_type' => $field,
                    'description' => self::LABELS[$field],
                    'uploaded_by' => $case->created_by,
                ]);
            }
        } catch (\Throwable $error) {
            Storage::disk('local')->delete($paths);
            throw $error;
        }
    }

    /** The coordinator view must use its exact request, even for older histories. */
    public function files(TelemedicineRequest $case): array
    {
        $files = $this->historyFiles($case->patientHistory, $case->getKey());
        $labelled = [];
        foreach ($files as $key => $path) {
            $labelled[self::LABELS[$key]] = $path;
        }

        return $labelled;
    }

<<<<<<< HEAD
    private function historyFiles(PatientHistory $history, ?int $requestId): array
=======
    public function historyFiles(PatientHistory $history, ?int $requestId = null): array
>>>>>>> itsmryussuf
    {
        $files = [];
        if ($history->history_file) {
            $files['history_file'] = $this->path(public_path('uploads/historyFiles'), $history->history_file);
        }

        $disk = Storage::disk('local');
        if ($requestId) {
            $identity = PatientFile::withoutGlobalScope('generalFiles')
                ->where('telemedicine_request_id', $requestId)
                ->where('patient_id', $history->patient_id)
                ->whereIn('file_type', self::IDENTITY)
                ->pluck('file_path', 'file_type');
            foreach (self::IDENTITY as $field) {
                if (isset($identity[$field])) {
                    $files[$field] = $this->path($disk->path('telemedicine/identity/'.$requestId), $identity[$field]);
                }
            }
        }
        if ($history->mri_file) {
            $files['mri_file'] = $this->path($disk->path('patient-histories/mri'), $history->mri_file);
        }

        return $files;
    }

    /** Only call after resolving the authorized history or referral. */
    public function forRecord(PatientHistory $history, ?int $linkedRequestId = null): array
    {
        $requestId = $history->telemedicineRequests()
            ->where('patient_id', $history->patient_id)
            ->when($linkedRequestId, fn ($query) => $query->whereKey($linkedRequestId))
            ->latest('telemedicine_request_id')
            ->value('telemedicine_request_id');

        return $this->historyFiles($history, $requestId);
    }

    public function describe(array $files): array
    {
        $documents = [];
        foreach ($files as $key => $path) {
            $documents[] = ['key' => $key, 'label' => self::LABELS[$key], 'available' => $path !== null];
        }

        return $documents;
    }

    public function preview(array $files, string $key)
    {
        $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
        if ($key === 'combined') {
            return response($this->combinedPdf($files), 200, [
                ...$headers,
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="patient-documents.pdf"',
            ]);
        }

        $path = $files[$key] ?? null;
        abort_unless($path, 404);
        $mime = mime_content_type($path);
        $extension = match ($mime) {
            'application/pdf' => 'pdf',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            default => abort(415, 'Unsupported document format.'),
        };

        return response()->file($path, [
            ...$headers,
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="'.$key.'.'.$extension.'"',
        ]);
    }

    private function path(string $directory, string $stored): ?string
    {
        $path = $directory.DIRECTORY_SEPARATOR.basename($stored);

        return is_file($path) && ! is_link($path) && is_readable($path) ? $path : null;
    }

    public function combinedPdf(array $files): string
    {
        abort_if(! $files || in_array(null, $files, true), 404, 'One or more documents are unavailable.');
        $pdfunite = (new ExecutableFinder())->find('pdfunite', null, ['/usr/bin', '/usr/local/bin', '/opt/local/bin', '/opt/homebrew/bin']);
        abort_unless($pdfunite, 503, 'PDF merging is unavailable.');
        $disk = Storage::disk('local');
        $folder = 'telemedicine/temporary/'.Str::uuid();
        $disk->makeDirectory($folder);

        try {
            $inputs = [];
            foreach ($files as $path) {
                $mime = mime_content_type($path);
                if ($mime === 'application/pdf') {
                    $inputs[] = $path;
                    continue;
                }

                abort_unless(in_array($mime, ['image/jpeg', 'image/png'], true), 422, 'Unsupported document format.');
                $size = getimagesize($path);
                abort_unless($size && $size[0] * $size[1] <= 20000000, 422, 'Invalid or oversized image.');
                $pdf = new Dompdf();
                $landscape = $size[0] > $size[1];
                $pdf->setPaper('A4', $landscape ? 'landscape' : 'portrait');
                $scale = min(($landscape ? 795 : 550) / $size[0], ($landscape ? 550 : 795) / $size[1]);
                $width = (int) ($scale * $size[0]);
                $pdf->loadHtml('<style>@page{margin:18pt}body{margin:0;text-align:center}</style>'
                    .'<img style="width:'.$width.'pt" src="data:'.$mime.';base64,'.base64_encode(file_get_contents($path)).'">');
                $pdf->render();
                $name = $folder.'/'.count($inputs).'.pdf';
                $disk->put($name, $pdf->output());
                $inputs[] = $disk->path($name);
            }

            $output = $disk->path($folder.'/combined.pdf');
            $process = new Process([$pdfunite, ...$inputs, $output]);
            $process->setTimeout(30);
            $process->run();
            abort_unless($process->isSuccessful() && is_file($output), 422, 'Unable to combine the documents. Check for damaged or password-protected PDFs.');

            return file_get_contents($output);
        } finally {
            $disk->deleteDirectory($folder);
        }
    }
}
