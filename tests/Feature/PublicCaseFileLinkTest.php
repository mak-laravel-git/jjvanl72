<?php

use App\Models\DentalCase;
use App\Models\DentalCaseFile;
use App\Models\User;
use App\Services\CaseFileLinkService;
use App\Support\AppPermissions;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    Storage::fake('local');
});

function publicLinkFile(DentalCase $case, string $name, string $mime, string $contents = 'data'): DentalCaseFile
{
    $path = 'dental-cases/'.$case->id.'/'.$name;
    Storage::disk('local')->put($path, $contents);

    return DentalCaseFile::factory()->create([
        'case_id' => $case->id,
        'storage_path' => $path,
        'original_name' => $name,
        'mime_type' => $mime,
        'size_bytes' => strlen($contents),
    ]);
}

function publicLinkToken(string $url): string
{
    return basename(parse_url($url, PHP_URL_PATH));
}

it('round-trips a file link and reveals neither the case number nor the ids in the url', function () {
    $case = DentalCase::factory()->submitted()->create(['case_number' => 'ADX-77777']);
    $file = publicLinkFile($case, 'xray.png', 'image/png');

    $url = app(CaseFileLinkService::class)->fileUrl($file);
    $payload = app(CaseFileLinkService::class)->decode(publicLinkToken($url));

    expect($url)->toContain('/case-files/')
        ->and($url)->not->toContain('ADX-77777')
        ->and($url)->not->toContain('xray')
        ->and($payload)->toMatchArray([
            'type' => 'file',
            'case_id' => $case->id,
            'file_id' => $file->id,
        ])
        ->and($payload['expires_at'])->toBeGreaterThan(now()->addDays(29)->getTimestamp())
        ->and($payload['expires_at'])->toBeLessThanOrEqual(now()->addDays(30)->getTimestamp());
});

it('rejects tampered, truncated and garbage tokens', function (string $mutation) {
    $case = DentalCase::factory()->submitted()->create();
    $file = publicLinkFile($case, 'xray.png', 'image/png');
    $token = publicLinkToken(app(CaseFileLinkService::class)->fileUrl($file));

    $bad = match ($mutation) {
        'flipped' => substr($token, 0, 20).($token[20] === 'A' ? 'B' : 'A').substr($token, 21),
        'truncated' => substr($token, 0, -10),
        'garbage' => 'not-a-real-token',
        'padding' => $token.'%3D%3D',
    };

    expect(app(CaseFileLinkService::class)->decode($bad))->toBeNull();

    $this->get(route('public.case-files.show', ['token' => $bad]))->assertNotFound();
})->with(['flipped', 'truncated', 'garbage', 'padding']);

it('opens images and pdfs inline for a guest with security headers', function (string $name, string $mime) {
    $case = DentalCase::factory()->submitted()->create();
    $file = publicLinkFile($case, $name, $mime);

    $response = $this->get(app(CaseFileLinkService::class)->fileUrl($file))
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

    expect($response->headers->get('Content-Disposition'))->toStartWith('inline')
        ->and($response->headers->get('Content-Type'))->toStartWith($mime)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
})->with([
    'image' => ['xray.png', 'image/png'],
    'pdf' => ['Prescription.pdf', 'application/pdf'],
]);

it('downloads file types the browser cannot show', function () {
    $case = DentalCase::factory()->submitted()->create();
    $file = publicLinkFile($case, 'upper.stl', 'application/octet-stream');

    $response = $this->get(app(CaseFileLinkService::class)->fileUrl($file))->assertOk();

    expect($response->headers->get('Content-Disposition'))->toStartWith('attachment');
});

it('never serves active content inline even if it is stored with a script mime type', function () {
    $case = DentalCase::factory()->submitted()->create();
    $file = publicLinkFile($case, 'evil.svg', 'image/svg+xml', '<svg onload="alert(1)"/>');

    $response = $this->get(app(CaseFileLinkService::class)->fileUrl($file))->assertOk();

    expect($response->headers->get('Content-Disposition'))->toStartWith('attachment')
        ->and($response->headers->get('Content-Type'))->toStartWith('application/octet-stream');
});

it('downloads the whole case as a zip from the zip link', function () {
    $case = DentalCase::factory()->submitted()->create(['case_number' => 'ADX-55555']);
    publicLinkFile($case, 'xray.png', 'image/png');
    publicLinkFile($case, 'upper.stl', 'application/octet-stream');

    $response = $this->get(app(CaseFileLinkService::class)->zipUrl($case))->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('application/zip')
        ->and($response->headers->get('Content-Disposition'))->toContain('ADX-55555-files.zip')
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow');
});

it('returns 410 once the link has expired', function () {
    $case = DentalCase::factory()->submitted()->create();
    $file = publicLinkFile($case, 'xray.png', 'image/png');
    $url = app(CaseFileLinkService::class)->fileUrl($file);

    $this->travel(31)->days();

    $this->get($url)->assertStatus(410);
});

it('keeps working for the full lifetime', function () {
    $case = DentalCase::factory()->submitted()->create();
    $file = publicLinkFile($case, 'xray.png', 'image/png');
    $url = app(CaseFileLinkService::class)->fileUrl($file);

    $this->travel(29)->days();

    $this->get($url)->assertOk();
});

it('returns 404 when the file is missing from storage or the case was deleted', function () {
    $case = DentalCase::factory()->submitted()->create();
    $missing = publicLinkFile($case, 'gone.png', 'image/png');
    $kept = publicLinkFile($case, 'kept.png', 'image/png');
    Storage::disk('local')->delete($missing->storage_path);
    $missingUrl = app(CaseFileLinkService::class)->fileUrl($missing);
    $keptUrl = app(CaseFileLinkService::class)->fileUrl($kept);

    $this->get($missingUrl)->assertNotFound();

    $case->delete();

    $this->get($keptUrl)->assertNotFound();
});

it('does not hand out another case file even if a token is built for a mismatched pair', function () {
    $case = DentalCase::factory()->submitted()->create();
    $otherCase = DentalCase::factory()->submitted()->create();
    $foreign = publicLinkFile($otherCase, 'secret.png', 'image/png');

    $mismatched = tap(new DentalCaseFile, function (DentalCaseFile $file) use ($case, $foreign): void {
        $file->id = $foreign->id;
        $file->case_id = $case->id;
    });

    $this->get(app(CaseFileLinkService::class)->fileUrl($mismatched))->assertNotFound();
});

it('does not depend on the visitor session, so a logged-in dentist is not forbidden', function () {
    $case = DentalCase::factory()->submitted()->create();
    $file = publicLinkFile($case, 'xray.png', 'image/png');
    $dentist = User::factory()->create();
    $dentist->assignRole(AppPermissions::DENTIST_ROLE);

    $this->actingAs($dentist)
        ->get(app(CaseFileLinkService::class)->fileUrl($file))
        ->assertOk();
});
