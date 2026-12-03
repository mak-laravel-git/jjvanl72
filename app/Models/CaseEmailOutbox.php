<?php

namespace App\Models;

use App\Enums\CaseEmailStatus;
use Database\Factories\CaseEmailOutboxFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CaseEmailOutbox extends Model
{
    /** @use HasFactory<CaseEmailOutboxFactory> */
    use HasFactory;

    public const TYPE_CASE_SUBMITTED = 'case_submitted';

    /**
     * Total attempts (queue retries + scheduler re-dispatches, roughly 5 minutes apart once the queue retries are spent) before a row stays failed for good.
     */
    public const MAX_ATTEMPTS = 50;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'dental_case_id',
        'type',
        'recipient',
        'status',
        'attempts',
        'last_error',
        'available_at',
        'sent_at',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'pending',
        'attempts' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => CaseEmailStatus::class,
            'attempts' => 'integer',
            'available_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<DentalCase, $this>
     */
    public function dentalCase(): BelongsTo
    {
        return $this->belongsTo(DentalCase::class, 'dental_case_id');
    }
}
