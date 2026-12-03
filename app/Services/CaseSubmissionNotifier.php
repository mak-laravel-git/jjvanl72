<?php

namespace App\Services;

use App\Jobs\SendCaseSubmittedEmailJob;
use App\Models\CaseEmailOutbox;
use App\Models\DentalCase;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class CaseSubmissionNotifier
{
    /**
     * Record one outbox row per configured admin address for a freshly
     * submitted case and queue each send once the surrounding transaction
     * commits. The unique (case, type, recipient) index makes repeated calls
     * harmless, and the scheduler re-dispatches anything the queue loses.
     * A queue outage must never fail the submission: the outbox row is
     * already committed, so the sweeper delivers it later.
     */
    public function queueFor(DentalCase $case): void
    {
        $recipients = $this->recipients();

        if ($recipients === []) {
            Log::warning('Case submitted but CASE_NOTIFICATION_EMAIL has no valid address; no email queued.', [
                'case_number' => $case->case_number,
            ]);

            return;
        }

        foreach ($recipients as $recipient) {
            $outbox = CaseEmailOutbox::query()->firstOrCreate([
                'dental_case_id' => $case->id,
                'type' => CaseEmailOutbox::TYPE_CASE_SUBMITTED,
                'recipient' => $recipient,
            ]);

            if ($outbox->wasRecentlyCreated) {
                $this->dispatchAfterCommit($outbox->id, $case->case_number);
            }
        }
    }

    /**
     * @return list<string>
     */
    public function recipients(): array
    {
        return collect((array) config('mail.case_notifications.to', []))
            ->map(fn (mixed $address): string => trim((string) $address))
            ->filter(fn (string $address): bool => filter_var($address, FILTER_VALIDATE_EMAIL) !== false)
            ->unique()
            ->values()
            ->all();
    }

    private function dispatchAfterCommit(int $outboxId, string $caseNumber): void
    {
        DB::afterCommit(function () use ($outboxId, $caseNumber): void {
            try {
                app(Dispatcher::class)->dispatch(new SendCaseSubmittedEmailJob($outboxId));
            } catch (Throwable $exception) {
                Log::error('Could not queue the case submitted email; the scheduler will retry it.', [
                    'outbox_id' => $outboxId,
                    'case_number' => $caseNumber,
                    'exception' => $exception->getMessage(),
                ]);
            }
        });
    }
}
