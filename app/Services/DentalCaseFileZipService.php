<?php

namespace App\Services;

use App\Models\DentalCase;
use App\Models\DentalCaseFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

class DentalCaseFileZipService
{
    public const PRESCRIPTION_CODE = 'prescription';

    public const PRESCRIPTION_FOLDER = 'prescription';

    public const CASE_FILES_FOLDER = 'case-files';

    /**
     * Zip the case's stored files: uploaded case files go in `case-files/` and
     * the generated prescription PDF in `prescription/`. Files missing from
     * storage are skipped, so a case with only a prescription still downloads.
     */
    public function download(DentalCase $case): BinaryFileResponse
    {
        $case->loadMissing('files');

        abort_if($case->files->isEmpty(), 404);

        $tempPath = tempnam(sys_get_temp_dir(), 'dental-case-');

        if ($tempPath === false) {
            abort(500, 'Unable to prepare case file download.');
        }

        $zipPath = $tempPath.'.zip';
        @unlink($tempPath);

        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            abort(500, 'Unable to prepare case file download.');
        }

        $usedNames = [];
        $added = 0;

        foreach ($case->files as $file) {
            if (! $file instanceof DentalCaseFile) {
                continue;
            }

            $disk = Storage::disk($file->storage_disk);

            if (! $disk->exists($file->storage_path)) {
                continue;
            }

            $contents = $disk->get($file->storage_path);

            if (! is_string($contents)) {
                continue;
            }

            $entryName = $this->uniqueZipEntryName($file, $usedNames);
            $usedNames[$entryName] = true;
            $zip->addFromString($entryName, $contents);
            $added++;
        }

        $zip->close();

        if ($added === 0) {
            @unlink($zipPath);
            abort(404);
        }

        return response()
            ->download($zipPath, $case->case_number.'-files.zip', [
                'Content-Type' => 'application/zip',
            ])
            ->deleteFileAfterSend(true);
    }

    /**
     * @param  array<string, true>  $usedNames
     */
    private function uniqueZipEntryName(DentalCaseFile $file, array $usedNames): string
    {
        $isPrescription = $file->requirement_code_snapshot === self::PRESCRIPTION_CODE;
        $folder = $isPrescription ? self::PRESCRIPTION_FOLDER : self::CASE_FILES_FOLDER;

        $name = $isPrescription
            ? $file->original_name
            : trim($file->requirement_code_snapshot.'-'.$file->original_name, '-');
        $name = $name === '' ? 'file-'.$file->id : $name;

        $entry = $folder.'/'.$name;

        if (! isset($usedNames[$entry])) {
            return $entry;
        }

        return $folder.'/'.$file->id.'-'.$name;
    }
}
