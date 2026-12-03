<?php

namespace Database\Factories;

use App\Enums\CaseEmailStatus;
use App\Models\CaseEmailOutbox;
use App\Models\DentalCase;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CaseEmailOutbox>
 */
class CaseEmailOutboxFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'dental_case_id' => DentalCase::factory()->submitted(),
            'type' => CaseEmailOutbox::TYPE_CASE_SUBMITTED,
            'recipient' => fake()->safeEmail(),
            'status' => CaseEmailStatus::Pending,
            'attempts' => 0,
        ];
    }

    public function sent(): static
    {
        return $this->state(fn (): array => [
            'status' => CaseEmailStatus::Sent,
            'sent_at' => now(),
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn (): array => [
            'status' => CaseEmailStatus::Failed,
            'attempts' => 1,
            'last_error' => 'SMTP connection failed',
            'available_at' => now()->subMinute(),
        ]);
    }
}
