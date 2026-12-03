<?php

namespace App\Http\Controllers\API\Patients;

use App\Http\Controllers\Controller;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class UploadedPdfPreviewController extends Controller
{
    public const UPLOAD_DIRECTORIES = ['patientFiles', 'patientLists', 'historyFiles'];

    public function show(string $directory, string $fileName): BinaryFileResponse
    {
        abort_if(strpbrk($fileName, "/\\\0") !== false || strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) !== 'pdf', 404);

        $uploadRoot = realpath(public_path('uploads'));
        $uploadDirectory = realpath(public_path('uploads/' . $directory));
        abort_unless($uploadRoot && $uploadDirectory && dirname($uploadDirectory) === $uploadRoot, 404);

        $path = realpath($uploadDirectory . DIRECTORY_SEPARATOR . $fileName);
        abort_unless($path && dirname($path) === $uploadDirectory && is_file($path) && is_readable($path), 404);

        return response()->file($path, [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
