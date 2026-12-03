<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\DentalCase;
use App\Models\DentalCaseFile;
use App\Services\CaseFileLinkService;
use App\Services\DentalCaseFileZipService;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Opens a case file or the case zip from the encrypted link in the
 * "case created" email. No login: the token itself is the credential.
 */
class PublicCaseFileController extends Controller
{
    public function __construct(
        protected CaseFileLinkService $links,
        protected DentalCaseFileZipService $zips,
    ) {}

    public function __invoke(string $token): Response
    {
        $payload = $this->links->decode($token);

        abort_if($payload === null, 404);
        abort_if($this->links->isExpired($payload), 410, 'This link has expired.');

        $case = DentalCase::query()->find($payload['case_id']);

        abort_if($case === null, 404);

        $response = $payload['type'] === CaseFileLinkService::TYPE_ZIP
            ? $this->zips->download($case)
            : $this->file($case, (int) $payload['file_id']);

        $response->headers->add([
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
        ]);

        return $response;
    }

    private function file(DentalCase $case, int $fileId): Response
    {
        $file = $case->files()->whereKey($fileId)->first();

        abort_if(
            ! $file instanceof DentalCaseFile
                || ! Storage::disk($file->storage_disk)->exists($file->storage_path),
            404,
        );

        $inline = $file->isInlineViewable();

        return Storage::disk($file->storage_disk)->response(
            $file->storage_path,
            $file->original_name,
            ['Content-Type' => $inline ? $file->mime_type : 'application/octet-stream'],
            $inline ? 'inline' : 'attachment',
        );
    }
}
