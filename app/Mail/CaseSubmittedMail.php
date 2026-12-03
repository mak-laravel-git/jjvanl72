<?php

namespace App\Mail;

use App\Enums\CaseOutput;
use App\Enums\CaseService;
use App\Models\DentalCase;
use App\Models\DentalCaseFile;
use App\Services\CaseFileLinkService;
use App\Services\DentalCaseFileZipService;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CaseSubmittedMail extends Mailable
{
    /**
     * @var list<array{file: DentalCaseFile, label: string, size: string, url: string, attached: bool}>|null
     */
    private ?array $fileRows = null;

    public function __construct(public DentalCase $case)
    {
        $this->case->loadMissing(['client', 'creator.roles', 'items', 'files', 'fileSlots']);
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "New case {$this->case->case_number} has been created",
        );
    }

    public function content(): Content
    {
        $config = $this->case->configuration_json ?? [];
        $creator = $this->case->creator;

        return new Content(
            view: 'emails.case-submitted',
            with: [
                'caseNumber' => $this->case->case_number,
                'clientName' => $this->case->client?->name,
                'submittedBy' => $creator?->name,
                'submittedByRole' => $creator?->platformRole(),
                'service' => CaseService::tryFrom((string) ($config['service'] ?? ''))?->label(),
                'output' => CaseOutput::tryFrom((string) ($config['output'] ?? ''))?->label(),
                'dueDate' => $this->case->due_date?->format('M j, Y'),
                'itemCount' => $this->case->items->count(),
                'caseUrl' => route('admin.cases.index', ['search' => $this->case->case_number]),
                'zipUrl' => $this->fileRows() === []
                    ? null
                    : app(CaseFileLinkService::class)->zipUrl($this->case),
                'linkDays' => max(1, (int) config('mail.case_notifications.link_ttl_days', 30)),
                'files' => $this->fileRows(),
            ],
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return collect($this->fileRows())
            ->filter(fn (array $row): bool => $row['attached'])
            ->map(fn (array $row): Attachment => Attachment::fromStorageDisk(
                $row['file']->storage_disk,
                $row['file']->storage_path,
            )
                ->as($row['file']->original_name)
                ->withMime($row['file']->mime_type))
            ->values()
            ->all();
    }

    /**
     * Files present in storage, Prescription first. A file is attached while
     * the running raw total stays within the configured cap; the rest are
     * link-only so SMTP never rejects the message for size.
     *
     * @return list<array{file: DentalCaseFile, label: string, size: string, url: string, attached: bool}>
     */
    private function fileRows(): array
    {
        if ($this->fileRows !== null) {
            return $this->fileRows;
        }

        $links = app(CaseFileLinkService::class);
        $labels = $this->case->fileSlots->pluck('label', 'code');
        $limit = (int) config('mail.case_notifications.attachment_max_bytes');
        $total = 0;
        $rows = [];

        $files = $this->case->files
            ->sortBy(fn (DentalCaseFile $file): array => [
                $file->requirement_code_snapshot === DentalCaseFileZipService::PRESCRIPTION_CODE ? 0 : 1,
                $file->id,
            ]);

        foreach ($files as $file) {
            if (! Storage::disk($file->storage_disk)->exists($file->storage_path)) {
                continue;
            }

            $size = (int) $file->size_bytes;
            $attached = $total + $size <= $limit;

            if ($attached) {
                $total += $size;
            }

            $rows[] = [
                'file' => $file,
                'label' => $file->requirement_code_snapshot === DentalCaseFileZipService::PRESCRIPTION_CODE
                    ? 'Prescription'
                    : (string) ($labels[$file->requirement_code_snapshot]
                        ?? Str::headline($file->requirement_code_snapshot)),
                'size' => format_file_size($size),
                'url' => $links->fileUrl($file),
                'attached' => $attached,
            ];
        }

        return $this->fileRows = $rows;
    }
}
