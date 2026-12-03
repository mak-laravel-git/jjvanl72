<?php

namespace App\Console\Commands;

use App\Enums\CaseEmailStatus;
use App\Jobs\SendCaseSubmittedEmailJob;
use App\Models\CaseEmailOutbox;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class DispatchPendingCaseEmails extends Command
{
    /**
     * @var string
     */
    protected $signature = 'cases:dispatch-pending-emails';

    /**
     * @var string
     */
    protected $description = 'Re-dispatch case notification emails that were never sent (lost, stuck or failed).';

    public function handle(): int
    {
        $rows = CaseEmailOutbox::query()
            ->where('attempts', '<', CaseEmailOutbox::MAX_ATTEMPTS)
            ->where(function (Builder $query): void {
                $query
                    ->where(function (Builder $query): void {
                        $query->whereIn('status', [CaseEmailStatus::Pending->value, CaseEmailStatus::Failed->value])
                            ->where(function (Builder $query): void {
                                $query->where('available_at', '<=', now())
                                    ->orWhere(function (Builder $query): void {
                                        $query->whereNull('available_at')
                                            ->where('created_at', '<=', now()->subMinute());
                                    });
                            });
                    })
                    ->orWhere(function (Builder $query): void {
                        $query->where('status', CaseEmailStatus::Sending->value)
                            ->where('updated_at', '<=', now()->subMinutes(10));
                    });
            })
            ->orderBy('id')
            ->get();

        foreach ($rows as $outbox) {
            // Push the next sweep back so a backed-up queue is not flooded with duplicates.
            $outbox->forceFill(['available_at' => now()->addMinutes(5)])->save();

            SendCaseSubmittedEmailJob::dispatch($outbox->id);
        }

        $this->info("Dispatched {$rows->count()} pending case email(s).");

        return self::SUCCESS;
    }
}
