<?php

namespace App\Http\Controllers\Backend\Admin;

use App\Http\Controllers\Backend\User\CreateCaseController;
use App\Http\Controllers\Controller;
use App\Http\Requests\Backend\User\UpdateDentalCaseRequest;
use App\Models\DentalCase;
use App\Models\DentalCaseFile;
use App\Services\AdminCaseService;
use App\Services\DentalCaseFileZipService;
use App\Services\DentalCaseService;
use App\Support\CaseCreateCatalog;
use App\Support\DentalCasePresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AllCasesController extends Controller
{
    public function __construct(
        protected AdminCaseService $cases,
        protected DentalCaseFileZipService $caseFileZips,
        protected DentalCaseService $dentalCases,
        protected CreateCaseController $createCases,
    ) {}

    public function __invoke(Request $request): Response
    {
        $table = $this->cases->paginateForIndex($request);

        return Inertia::render('backend/Admin/AllCases', [
            'cases' => $table['data'],
            'pagination' => $table['pagination'],
            'offset' => $table['offset'],
            'search' => $table['search'],
            'filters' => $table['filters'],
            'sort_by' => $table['sort_by'],
            'sort_order' => $table['sort_order'],
            'total' => $table['total'],
            'active' => $table['active'],
            'statusOptions' => $table['statusOptions'],
            'clientOptions' => $table['clientOptions'],
            'serviceOptions' => $table['serviceOptions'],
        ]);
    }

    public function edit(DentalCase $dentalCase): Response
    {
        $user = request()->user();

        abort_if($user === null || $user->cannot('view', $dentalCase), 404);
        abort_unless($user->can('update', $dentalCase), 403);

        $dentalCase->load(['client', 'patient', 'items.teeth', 'items.product', 'files']);

        return Inertia::render(
            'backend/User/CreateCase',
            $this->createCases->pageProps($user, $dentalCase, adminMode: true),
        );
    }

    public function update(UpdateDentalCaseRequest $request, DentalCase $dentalCase): RedirectResponse
    {
        $payload = $request->validated();
        $payload['files'] = $request->file('files') ?? [];

        $case = $this->dentalCases->update($dentalCase, $request->user(), $payload);

        if (($request->validated('intent') ?? 'draft') === 'submit') {
            return redirect()
                ->route('admin.cases.index')
                ->with('success', "Case {$case->case_number} was submitted.");
        }

        return redirect()
            ->route('admin.cases.index')
            ->with('success', "Case {$case->case_number} was saved.");
    }

    public function downloadFiles(string $case): BinaryFileResponse
    {
        abort_unless(request()->user()?->can('cases.view') ?? false, 403);

        $record = DentalCase::query()
            ->with('files')
            ->where('case_number', $case)
            ->first();

        abort_if($record === null, 404);

        return $this->caseFileZips->download($record);
    }

    /**
     * Mime types the browser may render inline; everything else is download-only.
     *
     * @var list<string>
     */
    private const INLINE_MIME_TYPES = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'application/pdf',
    ];

    /**
     * Web viewer opened from the "case created" email links.
     */
    public function showFile(string $case, int $file): Response
    {
        abort_unless(request()->user()?->can('cases.view') ?? false, 403);

        $record = DentalCase::query()
            ->with('fileSlots')
            ->where('case_number', $case)
            ->first();

        abort_if($record === null, 404);

        $caseFile = $this->storedCaseFile($record, $file);

        $slotLabel = $caseFile->requirement_code_snapshot === DentalCaseFileZipService::PRESCRIPTION_CODE
            ? 'Prescription'
            : (string) ($record->fileSlots->firstWhere('code', $caseFile->requirement_code_snapshot)?->label
                ?? Str::headline($caseFile->requirement_code_snapshot));

        $previewable = $this->isInlineViewable($caseFile);

        return Inertia::render('backend/Admin/CaseFileViewer', [
            'caseNumber' => $record->case_number,
            'file' => [
                'id' => $caseFile->id,
                'label' => $slotLabel,
                'name' => $caseFile->original_name,
                'mime' => $caseFile->mime_type,
                'size' => format_file_size((int) $caseFile->size_bytes),
                'previewable' => $previewable,
                'kind' => $previewable
                    ? (str_starts_with($caseFile->mime_type, 'image/') ? 'image' : 'pdf')
                    : 'other',
                'rawUrl' => route('admin.cases.files.raw', ['case' => $record->case_number, 'file' => $caseFile->id]),
                'downloadUrl' => route('admin.cases.files.raw', ['case' => $record->case_number, 'file' => $caseFile->id, 'download' => 1]),
            ],
        ]);
    }

    /**
     * Streams one case file: inline for safe types, otherwise as a download.
     */
    public function rawFile(Request $request, string $case, int $file): StreamedResponse
    {
        abort_unless($request->user()?->can('cases.view') ?? false, 403);

        $record = DentalCase::query()->where('case_number', $case)->first();

        abort_if($record === null, 404);

        $caseFile = $this->storedCaseFile($record, $file);
        $inline = ! $request->boolean('download') && $this->isInlineViewable($caseFile);
        $disk = Storage::disk($caseFile->storage_disk);

        return $disk->response(
            $caseFile->storage_path,
            $caseFile->original_name,
            [
                'Content-Type' => $inline ? $caseFile->mime_type : 'application/octet-stream',
                'X-Content-Type-Options' => 'nosniff',
            ],
            $inline ? 'inline' : 'attachment',
        );
    }

    private function storedCaseFile(DentalCase $case, int $fileId): DentalCaseFile
    {
        $caseFile = $case->files()->whereKey($fileId)->first();

        abort_if(
            $caseFile === null || ! Storage::disk($caseFile->storage_disk)->exists($caseFile->storage_path),
            404,
        );

        return $caseFile;
    }

    private function isInlineViewable(DentalCaseFile $file): bool
    {
        return in_array(strtolower($file->mime_type), self::INLINE_MIME_TYPES, true);
    }

    /**
     * Streams the prescription PDF stored with the case, when one exists.
     */
    public function prescription(string $case): StreamedResponse
    {
        abort_unless(request()->user()?->can('cases.view') ?? false, 403);

        $record = DentalCase::query()
            ->where('case_number', $case)
            ->first();

        abort_if($record === null, 404);

        $file = $record->files()
            ->where('requirement_code_snapshot', DentalCaseFileZipService::PRESCRIPTION_CODE)
            ->latest('id')
            ->get()
            ->first(fn (DentalCaseFile $candidate): bool => Storage::disk($candidate->storage_disk)->exists($candidate->storage_path));

        abort_if($file === null, 404);

        return Storage::disk($file->storage_disk)->download($file->storage_path, $file->original_name, [
            'Content-Type' => 'application/pdf',
        ]);
    }

    /**
     * Case data the browser needs to generate a price-free prescription PDF
     * when no prescription file was stored for the case.
     */
    public function prescriptionDraft(string $case): JsonResponse
    {
        abort_unless(request()->user()?->can('cases.view') ?? false, 403);

        $record = DentalCase::query()
            ->with(['client', 'patient', 'items.teeth', 'items.product', 'files'])
            ->where('case_number', $case)
            ->first();

        abort_if($record === null || $record->items->isEmpty(), 404);

        return response()->json([
            'draft' => DentalCasePresenter::toDraft($record),
            'catalog' => CaseCreateCatalog::forPortal(),
            'caseReference' => $record->case_number,
        ]);
    }
}
