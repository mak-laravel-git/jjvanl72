<?php

use App\Models\DentalCase;
use App\Models\DentalCaseFile;
use App\Models\User;
use App\Support\AppPermissions;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    Storage::fake('local');
});

function viewerAdmin(): User
{
    $admin = User::factory()->create();
    $admin->assignRole(AppPermissions::SUPER_ADMIN_ROLE);

    return $admin;
}

function viewerFile(DentalCase $case, string $name, string $mime, string $contents = 'data'): DentalCaseFile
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

it('shows images and pdfs inline in the web viewer', function (string $name, string $mime, string $kind) {
    $case = DentalCase::factory()->submitted()->create();
    $file = viewerFile($case, $name, $mime);

    $this->actingAs(viewerAdmin())
        ->get(route('admin.cases.files.show', ['case' => $case->case_number, 'file' => $file->id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('backend/Admin/CaseFileViewer')
            ->where('caseNumber', $case->case_number)
            ->where('file.name', $name)
            ->where('file.kind', $kind)
            ->where('file.previewable', true));
})->with([
    'image' => ['xray.png', 'image/png', 'image'],
    'pdf' => ['report.pdf', 'application/pdf', 'pdf'],
]);

it('tells the admin to download file types the browser cannot show', function () {
    $case = DentalCase::factory()->submitted()->create();
    $file = viewerFile($case, 'upper.stl', 'application/octet-stream');

    $this->actingAs(viewerAdmin())
        ->get(route('admin.cases.files.show', ['case' => $case->case_number, 'file' => $file->id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('file.kind', 'other')
            ->where('file.previewable', false)
            ->where('file.downloadUrl', route('admin.cases.files.raw', [
                'case' => $case->case_number,
                'file' => $file->id,
                'download' => 1,
            ])));
});

it('streams viewable files inline and everything else as an attachment', function () {
    $case = DentalCase::factory()->submitted()->create();
    $image = viewerFile($case, 'xray.png', 'image/png');
    $stl = viewerFile($case, 'upper.stl', 'application/octet-stream');
    $admin = viewerAdmin();

    $inline = $this->actingAs($admin)
        ->get(route('admin.cases.files.raw', ['case' => $case->case_number, 'file' => $image->id]))
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($inline->headers->get('Content-Disposition'))->toStartWith('inline')
        ->and($inline->headers->get('Content-Type'))->toStartWith('image/png');

    $forced = $this->actingAs($admin)
        ->get(route('admin.cases.files.raw', ['case' => $case->case_number, 'file' => $image->id, 'download' => 1]))
        ->assertOk();

    expect($forced->headers->get('Content-Disposition'))->toStartWith('attachment');

    $other = $this->actingAs($admin)
        ->get(route('admin.cases.files.raw', ['case' => $case->case_number, 'file' => $stl->id]))
        ->assertOk();

    expect($other->headers->get('Content-Disposition'))->toStartWith('attachment');
});

it('returns 404 for a file that belongs to another case or is missing from storage', function () {
    $case = DentalCase::factory()->submitted()->create();
    $otherCase = DentalCase::factory()->submitted()->create();
    $foreign = viewerFile($otherCase, 'xray.png', 'image/png');
    $missing = viewerFile($case, 'gone.png', 'image/png');
    Storage::disk('local')->delete($missing->storage_path);
    $admin = viewerAdmin();

    $this->actingAs($admin)
        ->get(route('admin.cases.files.show', ['case' => $case->case_number, 'file' => $foreign->id]))
        ->assertNotFound();

    $this->actingAs($admin)
        ->get(route('admin.cases.files.raw', ['case' => $case->case_number, 'file' => $foreign->id]))
        ->assertNotFound();

    $this->actingAs($admin)
        ->get(route('admin.cases.files.show', ['case' => $case->case_number, 'file' => $missing->id]))
        ->assertNotFound();
});

it('sends guests to login and blocks non-admin users', function () {
    $case = DentalCase::factory()->submitted()->create();
    $file = viewerFile($case, 'xray.png', 'image/png');
    $url = route('admin.cases.files.show', ['case' => $case->case_number, 'file' => $file->id]);

    $this->get($url)->assertRedirect(route('login'));

    $dentist = User::factory()->create();
    $dentist->assignRole(AppPermissions::DENTIST_ROLE);

    $this->actingAs($dentist)->get($url)->assertForbidden();
});
