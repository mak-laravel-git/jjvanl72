<?php

use App\Console\Commands\DispatchPendingCaseEmails;
use App\Enums\CaseEmailStatus;
use App\Jobs\SendCaseSubmittedEmailJob;
use App\Mail\CaseSubmittedMail;
use App\Models\CaseEmailOutbox;
use App\Models\DentalCase;
use App\Models\DentalCaseFile;
use App\Models\DentalCaseFileSlot;
use App\Models\DentalClient;
use App\Models\DentalMaterial;
use App\Models\DentalProduct;
use App\Models\DentalProductGroup;
use App\Models\User;
use App\Services\CaseFileLinkService;
use App\Support\AppPermissions;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    config(['mail.case_notifications.to' => ['admin@example.com']]);
});

/**
 * @return array{user: User, material: DentalMaterial}
 */
function caseEmailSetup(): array
{
    $group = DentalProductGroup::factory()->create(['is_active' => true, 'sort_order' => 1]);
    DentalProduct::factory()->create([
        'code' => 'crown',
        'name' => 'Crown / Retainer',
        'is_active' => true,
        'dental_product_group_id' => $group->id,
    ]);
    $material = DentalMaterial::factory()->create(['name' => 'Zirconia', 'is_active' => true]);

    $client = DentalClient::factory()->create();
    $user = User::factory()->create(['client_id' => $client->id]);
    $user->assignRole(AppPermissions::DENTIST_ROLE);

    return compact('user', 'material');
}

/**
 * @return array<string, mixed>
 */
function caseEmailPayload(User $user, DentalMaterial $material, string $intent): array
{
    return [
        'intent' => $intent,
        'client_id' => $user->client_id,
        'patient_name' => 'Email Patient',
        'due_date' => now()->addDays(5)->toDateString(),
        'impression_type' => 'Intra Oral Scan',
        'items' => json_encode([
            [
                'product_key' => 'crown',
                'teeth' => [11],
                'arch' => 'upper',
                'quantity' => 1,
                'material_id' => $material->id,
                'material' => 'Zirconia',
                'shade' => 'A2',
                'config' => [],
                'kind' => 'tooth',
            ],
        ]),
    ];
}

function caseEmailOutboxFor(DentalCase $case, string $recipient = 'admin@example.com'): CaseEmailOutbox
{
    return CaseEmailOutbox::factory()->create([
        'dental_case_id' => $case->id,
        'recipient' => $recipient,
    ]);
}

it('queues one admin email when a draft case is first submitted', function () {
    Queue::fake();
    ['user' => $user, 'material' => $material] = caseEmailSetup();

    $this->actingAs($user)
        ->post(route('cases.store'), caseEmailPayload($user, $material, 'submit'))
        ->assertRedirect(route('cases.active'));

    $outbox = CaseEmailOutbox::query()->sole();

    expect($outbox->recipient)->toBe('admin@example.com')
        ->and($outbox->status)->toBe(CaseEmailStatus::Pending)
        ->and($outbox->type)->toBe(CaseEmailOutbox::TYPE_CASE_SUBMITTED);

    Queue::assertPushed(SendCaseSubmittedEmailJob::class, fn (SendCaseSubmittedEmailJob $job): bool => $job->outboxId === $outbox->id
        && $job->queue === 'emails');
});

it('does not queue an email for drafts or when an already submitted case is saved again', function () {
    Queue::fake();
    ['user' => $user, 'material' => $material] = caseEmailSetup();

    $this->actingAs($user)
        ->post(route('cases.store'), caseEmailPayload($user, $material, 'draft'))
        ->assertRedirect();

    expect(CaseEmailOutbox::query()->count())->toBe(0);

    $case = DentalCase::query()->sole();

    $this->actingAs($user)
        ->put(route('cases.update', $case), [...caseEmailPayload($user, $material, 'submit'), 'lock_version' => $case->fresh()->lock_version])
        ->assertRedirect();

    expect(CaseEmailOutbox::query()->count())->toBe(1);

    $this->actingAs($user)
        ->put(route('cases.update', $case), [...caseEmailPayload($user, $material, 'submit'), 'lock_version' => $case->fresh()->lock_version])
        ->assertRedirect();

    expect(CaseEmailOutbox::query()->count())->toBe(1);
    Queue::assertPushed(SendCaseSubmittedEmailJob::class, 1);
});

it('still submits the case when no notification address is configured', function () {
    Queue::fake();
    config(['mail.case_notifications.to' => []]);
    ['user' => $user, 'material' => $material] = caseEmailSetup();

    $this->actingAs($user)
        ->post(route('cases.store'), caseEmailPayload($user, $material, 'submit'))
        ->assertRedirect(route('cases.active'));

    expect(DentalCase::query()->sole()->isDraft())->toBeFalse()
        ->and(CaseEmailOutbox::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('sends the case email with the prescription and files attached and file links in the body', function () {
    Storage::fake('local');
    Mail::fake();
    config(['app.name' => 'Dental Clinic']);

    $case = DentalCase::factory()->submitted()->create(['case_number' => 'ADX-90001']);
    DentalCaseFileSlot::factory()->create(['case_id' => $case->id, 'code' => 'upperArch', 'label' => 'Upper Arch']);

    Storage::disk('local')->put('dental-cases/1/rx.pdf', 'pdf-bytes');
    Storage::disk('local')->put('dental-cases/1/upper.stl', 'stl-bytes');

    $prescription = DentalCaseFile::factory()->create([
        'case_id' => $case->id,
        'requirement_code_snapshot' => 'prescription',
        'storage_path' => 'dental-cases/1/rx.pdf',
        'original_name' => 'Prescription.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => 9,
    ]);
    $upper = DentalCaseFile::factory()->create([
        'case_id' => $case->id,
        'requirement_code_snapshot' => 'upperArch',
        'storage_path' => 'dental-cases/1/upper.stl',
        'original_name' => 'upper.stl',
        'size_bytes' => 9,
    ]);

    $outbox = caseEmailOutboxFor($case);

    (new SendCaseSubmittedEmailJob($outbox->id))->handle();

    Mail::assertSent(CaseSubmittedMail::class, function (CaseSubmittedMail $mail) use ($case, $prescription, $upper): bool {
        $html = $mail->render();

        return $mail->hasTo('admin@example.com')
            && in_array('Prescription.pdf', caseEmailAttachmentNames($mail), true)
            && in_array('upper.stl', caseEmailAttachmentNames($mail), true)
            && str_contains($html, 'ADX-90001')
            && str_contains($html, 'Upper Arch')
            && str_contains($html, 'RAD Dental Team')
            && str_contains($html, '>RAD Dental<')
            && ! str_contains($html, 'Dental Clinic')
            && ! str_contains($html, '/admin/cases/'.'ADX-90001/files')
            && caseEmailLinkedFileIds($html) === [$prescription->id, $upper->id]
            && caseEmailHasZipLink($html, $case->id);
    });

    $outbox->refresh();

    expect($outbox->status)->toBe(CaseEmailStatus::Sent)
        ->and($outbox->sent_at)->not->toBeNull()
        ->and($outbox->attempts)->toBe(1);
});

it('leaves files over the size cap as links only and skips files missing from storage', function () {
    Storage::fake('local');
    Mail::fake();
    config(['mail.case_notifications.attachment_max_bytes' => 10]);

    $case = DentalCase::factory()->submitted()->create();

    Storage::disk('local')->put('dental-cases/1/small.png', '12345');
    Storage::disk('local')->put('dental-cases/1/big.stl', '1234567890');

    DentalCaseFile::factory()->create([
        'case_id' => $case->id,
        'storage_path' => 'dental-cases/1/small.png',
        'original_name' => 'small.png',
        'size_bytes' => 5,
    ]);
    DentalCaseFile::factory()->create([
        'case_id' => $case->id,
        'storage_path' => 'dental-cases/1/big.stl',
        'original_name' => 'big.stl',
        'size_bytes' => 10,
    ]);
    DentalCaseFile::factory()->create([
        'case_id' => $case->id,
        'storage_path' => 'dental-cases/1/gone.stl',
        'original_name' => 'gone.stl',
        'size_bytes' => 1,
    ]);

    (new SendCaseSubmittedEmailJob(caseEmailOutboxFor($case)->id))->handle();

    Mail::assertSent(CaseSubmittedMail::class, function (CaseSubmittedMail $mail): bool {
        $html = $mail->render();

        return caseEmailAttachmentNames($mail) === ['small.png']
            && str_contains($html, 'big.stl')
            && str_contains($html, 'Too large to attach')
            && ! str_contains($html, 'gone.stl');
    });
});

it('does not send again once the outbox row is sent', function () {
    Mail::fake();

    $case = DentalCase::factory()->submitted()->create();
    $outbox = CaseEmailOutbox::factory()->sent()->create(['dental_case_id' => $case->id]);

    (new SendCaseSubmittedEmailJob($outbox->id))->handle();

    Mail::assertNothingSent();
});

it('records the error and rethrows when the SMTP send fails so the queue retries', function () {
    Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('SMTP connection failed'));

    $case = DentalCase::factory()->submitted()->create();
    $outbox = caseEmailOutboxFor($case);

    expect(fn () => (new SendCaseSubmittedEmailJob($outbox->id))->handle())
        ->toThrow(RuntimeException::class, 'SMTP connection failed');

    $outbox->refresh();

    expect($outbox->status)->toBe(CaseEmailStatus::Failed)
        ->and($outbox->last_error)->toBe('SMTP connection failed')
        ->and($outbox->attempts)->toBe(1)
        ->and($outbox->available_at)->not->toBeNull();
});

it('re-dispatches pending, stuck and retryable failed emails but not sent or exhausted ones', function () {
    Queue::fake();

    $case = DentalCase::factory()->submitted()->create();

    $stalePending = caseEmailOutboxFor($case, 'pending@example.com');
    $stalePending->forceFill(['created_at' => now()->subMinutes(5)])->save();

    $fresh = caseEmailOutboxFor($case, 'fresh@example.com');

    $failed = CaseEmailOutbox::factory()->failed()->create([
        'dental_case_id' => $case->id,
        'recipient' => 'failed@example.com',
    ]);

    $stuck = CaseEmailOutbox::factory()->create([
        'dental_case_id' => $case->id,
        'recipient' => 'stuck@example.com',
        'status' => CaseEmailStatus::Sending,
    ]);
    $stuck->forceFill(['updated_at' => now()->subMinutes(30)])->saveQuietly();

    CaseEmailOutbox::factory()->sent()->create(['dental_case_id' => $case->id, 'recipient' => 'sent@example.com']);
    CaseEmailOutbox::factory()->failed()->create([
        'dental_case_id' => $case->id,
        'recipient' => 'exhausted@example.com',
        'attempts' => CaseEmailOutbox::MAX_ATTEMPTS,
    ]);

    $this->artisan(DispatchPendingCaseEmails::class)->assertSuccessful();

    $dispatched = [];
    Queue::assertPushed(SendCaseSubmittedEmailJob::class, function (SendCaseSubmittedEmailJob $job) use (&$dispatched): bool {
        $dispatched[] = $job->outboxId;

        return true;
    });

    expect($dispatched)->toEqualCanonicalizing([$stalePending->id, $failed->id, $stuck->id])
        ->and($dispatched)->not->toContain($fresh->id);
});

/**
 * @return list<string>
 */
function caseEmailAttachmentNames(CaseSubmittedMail $mail): array
{
    return collect($mail->attachments())->map(fn ($attachment): ?string => $attachment->as)->values()->all();
}

it('never downgrades a sent row when an overlapping job later fails', function () {
    $case = DentalCase::factory()->submitted()->create();
    $sent = CaseEmailOutbox::factory()->sent()->create(['dental_case_id' => $case->id]);
    $pending = caseEmailOutboxFor($case, 'other@example.com');

    (new SendCaseSubmittedEmailJob($sent->id))->failed(new RuntimeException('exhausted'));
    (new SendCaseSubmittedEmailJob($pending->id))->failed(new RuntimeException('exhausted'));

    expect($sent->refresh()->status)->toBe(CaseEmailStatus::Sent)
        ->and($pending->refresh()->status)->toBe(CaseEmailStatus::Failed)
        ->and($pending->last_error)->toBe('exhausted');
});

it('keeps the submission and its outbox row when the queue is down', function () {
    ['user' => $user, 'material' => $material] = caseEmailSetup();

    $this->mock(Dispatcher::class, function ($mock): void {
        $mock->shouldIgnoreMissing();
        $mock->shouldReceive('dispatch')
            ->with(Mockery::type(SendCaseSubmittedEmailJob::class))
            ->once()
            ->andThrow(new RuntimeException('Redis is down'));
    });

    $this->actingAs($user)
        ->post(route('cases.store'), caseEmailPayload($user, $material, 'submit'))
        ->assertRedirect(route('cases.active'));

    expect(DentalCase::query()->sole()->isDraft())->toBeFalse()
        ->and(CaseEmailOutbox::query()->sole()->status)->toBe(CaseEmailStatus::Pending);
});

/**
 * File ids behind the public "View file" links, in the order they appear.
 *
 * @return list<int>
 */
function caseEmailLinkedFileIds(string $html): array
{
    preg_match_all('#/case-files/([A-Za-z0-9_-]+)#', $html, $matches);

    return collect($matches[1])
        ->map(fn (string $token): ?array => app(CaseFileLinkService::class)->decode($token))
        ->filter(fn (?array $payload): bool => $payload !== null && $payload['type'] === CaseFileLinkService::TYPE_FILE)
        ->map(fn (array $payload): int => $payload['file_id'])
        ->values()
        ->all();
}

function caseEmailHasZipLink(string $html, int $caseId): bool
{
    preg_match_all('#/case-files/([A-Za-z0-9_-]+)#', $html, $matches);

    return collect($matches[1])
        ->map(fn (string $token): ?array => app(CaseFileLinkService::class)->decode($token))
        ->contains(fn (?array $payload): bool => $payload !== null
            && $payload['type'] === CaseFileLinkService::TYPE_ZIP
            && $payload['case_id'] === $caseId);
}
