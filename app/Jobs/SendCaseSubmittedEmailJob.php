<?php

namespace App\Jobs;

use App\Enums\CaseEmailStatus;
use App\Mail\CaseSubmittedMail;
use App\Models\CaseEmailOutbox;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendCaseSubmittedEmailJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /**
     * @var list<int>
     */
    public array $backoff = [30, 120, 300, 900];

    public int $timeout = 120;

    /**
     * Sends the "case created" email for one outbox row. Safe to run more than
     * once: a row already marked sent is skipped, and WithoutOverlapping keeps
     * the original dispatch and a scheduler re-dispatch from sending together.
     */
    public function __construct(public int $outboxId)
    {
        $this->onQueue('emails');
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("case-email-{$this->outboxId}"))
                ->releaseAfter(30)
                ->expireAfter(180),
        ];
    }

    public function handle(): void
    {
        $outbox = $this->claim();

        if ($outbox === null) {
            return;
        }

        $case = $outbox->dentalCase;

        if ($case === null) {
            $outbox->update([
                'status' => CaseEmailStatus::Failed,
                'attempts' => CaseEmailOutbox::MAX_ATTEMPTS,
                'last_error' => 'The case no longer exists.',
            ]);

            return;
        }

        try {
            Mail::to($outbox->recipient)->send(new CaseSubmittedMail($case));
        } catch (Throwable $exception) {
            $outbox->update([
                'status' => CaseEmailStatus::Failed,
                'last_error' => $exception->getMessage(),
                'available_at' => now()->addMinutes(20),
            ]);

            Log::error('Case submitted email failed', [
                'outbox_id' => $outbox->id,
                'case_number' => $case->case_number,
                'recipient' => $outbox->recipient,
                'attempt' => $outbox->attempts,
                'exception' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        $outbox->update([
            'status' => CaseEmailStatus::Sent,
            'sent_at' => now(),
            'last_error' => null,
            'available_at' => null,
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        // Never downgrade a row that was already sent (e.g. an overlapping job
        // that ran out of tries), or the sweeper would send the email again.
        CaseEmailOutbox::query()
            ->whereKey($this->outboxId)
            ->where('status', '!=', CaseEmailStatus::Sent->value)
            ->update([
                'status' => CaseEmailStatus::Failed->value,
                'last_error' => $exception?->getMessage(),
                'available_at' => now()->addMinutes(5),
            ]);

        Log::error('SendCaseSubmittedEmailJob failed permanently', [
            'outbox_id' => $this->outboxId,
            'exception' => $exception?->getMessage(),
        ]);
    }

    /**
     * Lock the row, skip it if already sent, and mark it as being sent.
     */
    private function claim(): ?CaseEmailOutbox
    {
        return DB::transaction(function (): ?CaseEmailOutbox {
            $outbox = CaseEmailOutbox::query()->whereKey($this->outboxId)->lockForUpdate()->first();

            if ($outbox === null || $outbox->status === CaseEmailStatus::Sent) {
                return null;
            }

            $outbox->update([
                'status' => CaseEmailStatus::Sending,
                'attempts' => $outbox->attempts + 1,
            ]);

            return $outbox;
        });
    }
}
