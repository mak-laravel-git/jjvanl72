<?php

use App\Enums\DentalCaseStatus;
use App\Models\DentalCase;
use App\Models\DentalCaseFile;
use App\Models\DentalCaseItem;
use App\Models\DentalClient;
use App\Models\DentalProduct;
use App\Models\DentalProductGroup;
use App\Models\User;
use App\Support\AppPermissions;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

function createAdminPanelUser(string $email = 'admin-panel@dev.com'): User
{
    test()->seed(RolePermissionSeeder::class);

    $admin = User::factory()->create([
        'name' => 'Dr. Nick Smith',
        'email' => $email,
    ]);

    $admin->assignRole(AppPermissions::SUPER_ADMIN_ROLE);

    return $admin;
}

test('authenticated admins can view user management', function () {
    $admin = createAdminPanelUser('users@dev.com');

    $this->actingAs($admin)
        ->get(route('admin.users.index'))
        ->assertOk()
        ->assertInertia(
            fn (Assert $page) => $page
                ->component('backend/Admin/UserManagement')
                ->has('users')
                ->has('tabs')
                ->where('activeTab', 'all')
        );
});

test('authenticated admins can view all cases', function () {
    $admin = createAdminPanelUser('cases@dev.com');
    $case = DentalCase::factory()->submitted()->create([
        'patient_name_snapshot' => 'Admin List Patient',
        'notes' => 'Shade A2',
        'configuration_json' => [
            'service' => 'manufacture',
            'shade' => 'A2',
            'impressionType' => 'Intra Oral Scan',
            'manufactureMethod' => 'mill',
            'output' => 'appliance',
            'modelService' => 'none',
        ],
    ]);

    $this->actingAs($admin)
        ->get(route('admin.cases.index'))
        ->assertOk()
        ->assertInertia(
            fn (Assert $page) => $page
                ->component('backend/Admin/AllCases')
                ->has('cases')
                ->has('pagination')
                ->has('statusOptions')
                ->has('clientOptions')
                ->where('total', 1)
                ->where('cases.0.id', $case->case_number)
                ->where('cases.0.customer_date', 'Admin List Patient')
                ->where('cases.0.service_type', 'Design + Manufacturing')
                ->where('cases.0.notes', 'Shade A2')
        );
});

test('admins can download case files as a zip', function () {
    Storage::fake('local');

    $admin = createAdminPanelUser('cases-download@dev.com');
    $case = DentalCase::factory()->submitted()->create([
        'case_number' => 'ADX-44323',
    ]);
    $path = 'dental-cases/'.$case->id.'/upper.stl';
    Storage::disk('local')->put($path, 'upper-scan-bytes');

    DentalCaseFile::factory()->create([
        'case_id' => $case->id,
        'requirement_code_snapshot' => 'upperArch',
        'storage_disk' => 'local',
        'storage_path' => $path,
        'original_name' => 'upper.stl',
        'uploaded_by_user_id' => $admin->id,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.cases.files.download', $case->case_number))
        ->assertOk()
        ->assertDownload('ADX-44323-files.zip');
});

test('admin case zip puts the prescription in its own folder and skips missing case files', function () {
    Storage::fake('local');

    $admin = createAdminPanelUser('cases-prescription-zip@dev.com');
    $case = DentalCase::factory()->submitted()->create(['case_number' => 'ADX-55001']);
    $prescriptionPath = 'dental-cases/'.$case->id.'/rx.pdf';
    Storage::disk('local')->put($prescriptionPath, 'prescription-bytes');

    DentalCaseFile::factory()->create([
        'case_id' => $case->id,
        'requirement_code_snapshot' => 'prescription',
        'storage_disk' => 'local',
        'storage_path' => $prescriptionPath,
        'original_name' => 'ADX-55001-prescription.pdf',
        'uploaded_by_user_id' => $admin->id,
    ]);
    DentalCaseFile::factory()->create([
        'case_id' => $case->id,
        'requirement_code_snapshot' => 'upperArch',
        'storage_disk' => 'local',
        'storage_path' => 'dental-cases/'.$case->id.'/missing.stl',
        'original_name' => 'missing.stl',
        'uploaded_by_user_id' => $admin->id,
    ]);

    $response = $this->actingAs($admin)
        ->get(route('admin.cases.files.download', $case->case_number))
        ->assertOk()
        ->assertDownload('ADX-55001-files.zip');

    $zip = new ZipArchive;
    $zip->open($response->baseResponse->getFile()->getPathname());

    expect($zip->numFiles)->toBe(1)
        ->and($zip->getNameIndex(0))->toBe('prescription/ADX-55001-prescription.pdf');

    $zip->close();
});

test('admins can download the stored prescription pdf', function () {
    Storage::fake('local');

    $admin = createAdminPanelUser('cases-rx-stored@dev.com');
    $case = DentalCase::factory()->submitted()->create(['case_number' => 'ADX-56001']);
    $path = 'dental-cases/'.$case->id.'/rx.pdf';
    Storage::disk('local')->put($path, '%PDF-stored');

    DentalCaseFile::factory()->create([
        'case_id' => $case->id,
        'requirement_code_snapshot' => 'prescription',
        'storage_disk' => 'local',
        'storage_path' => $path,
        'original_name' => 'ADX-56001-prescription.pdf',
        'uploaded_by_user_id' => $admin->id,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.cases.prescription.show', $case->case_number))
        ->assertOk()
        ->assertDownload('ADX-56001-prescription.pdf');
});

test('admin prescription download returns 404 when none is stored or the file is missing', function () {
    Storage::fake('local');

    $admin = createAdminPanelUser('cases-rx-missing@dev.com');
    $case = DentalCase::factory()->submitted()->create();

    $this->actingAs($admin)
        ->get(route('admin.cases.prescription.show', $case->case_number))
        ->assertNotFound();

    DentalCaseFile::factory()->create([
        'case_id' => $case->id,
        'requirement_code_snapshot' => 'prescription',
        'storage_disk' => 'local',
        'storage_path' => 'dental-cases/'.$case->id.'/gone.pdf',
        'original_name' => 'gone.pdf',
        'uploaded_by_user_id' => $admin->id,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.cases.prescription.show', $case->case_number))
        ->assertNotFound();
});

test('admin prescription draft returns case data for a price-free pdf', function () {
    $admin = createAdminPanelUser('cases-rx-draft@dev.com');
    $client = DentalClient::factory()->create([
        'address' => '12 Clinic Road, Dhaka',
        'office_number' => '0155500000',
    ]);
    $case = DentalCase::factory()->configureFor($admin, $client)->submitted()->create(['case_number' => 'ADX-56002']);
    DentalCaseItem::factory()->create(['case_id' => $case->id]);

    $this->actingAs($admin)
        ->getJson(route('admin.cases.prescription.draft', $case->case_number))
        ->assertOk()
        ->assertJsonPath('caseReference', 'ADX-56002')
        ->assertJsonPath('draft.client', $client->name)
        ->assertJsonPath('draft.clientAddress', '12 Clinic Road, Dhaka')
        ->assertJsonPath('draft.clientOfficeNumber', '0155500000')
        ->assertJsonCount(1, 'draft.items')
        ->assertJsonStructure(['draft' => ['items'], 'catalog' => ['products']]);
});

test('admin prescription draft returns 404 when the case has no items', function () {
    $admin = createAdminPanelUser('cases-rx-empty@dev.com');
    $case = DentalCase::factory()->submitted()->create();

    $this->actingAs($admin)
        ->getJson(route('admin.cases.prescription.draft', $case->case_number))
        ->assertNotFound();
});

test('admins can regenerate the stored prescription pdf', function () {
    Storage::fake('local');

    $admin = createAdminPanelUser('cases-rx-regen@dev.com');
    $case = DentalCase::factory()->submitted()->create(['case_number' => 'ADX-56003']);
    DentalCaseItem::factory()->create(['case_id' => $case->id]);
    $oldPath = 'dental-cases/'.$case->id.'/old-rx.pdf';
    Storage::disk('local')->put($oldPath, '%PDF-old');
    DentalCaseFile::factory()->create([
        'case_id' => $case->id,
        'requirement_code_snapshot' => 'prescription',
        'storage_disk' => 'local',
        'storage_path' => $oldPath,
        'original_name' => 'old-rx.pdf',
        'uploaded_by_user_id' => $admin->id,
    ]);
    $otherFile = DentalCaseFile::factory()->create([
        'case_id' => $case->id,
        'requirement_code_snapshot' => 'upperArch',
        'storage_disk' => 'local',
        'storage_path' => 'dental-cases/'.$case->id.'/upper.stl',
        'uploaded_by_user_id' => $admin->id,
    ]);
    $lockVersion = $case->fresh()->lock_version;

    $this->actingAs($admin)
        ->postJson(route('admin.cases.prescription.regenerate', $case->case_number), [
            'prescription' => UploadedFile::fake()->create('ADX-56003-prescription.pdf', 12, 'application/pdf'),
        ])
        ->assertOk();

    $prescriptions = $case->files()->where('requirement_code_snapshot', 'prescription')->get();

    expect($prescriptions)->toHaveCount(1)
        ->and($prescriptions->first()->original_name)->toBe('ADX-56003-prescription.pdf')
        ->and($case->files()->whereKey($otherFile->id)->exists())->toBeTrue()
        ->and($case->fresh()->lock_version)->toBe($lockVersion);

    Storage::disk('local')->assertMissing($oldPath);
    Storage::disk('local')->assertExists($prescriptions->first()->storage_path);
});

test('admin prescription regenerate rejects a missing or non-pdf upload', function () {
    Storage::fake('local');

    $admin = createAdminPanelUser('cases-rx-regen-invalid@dev.com');
    $case = DentalCase::factory()->submitted()->create();
    DentalCaseItem::factory()->create(['case_id' => $case->id]);

    $this->actingAs($admin)
        ->postJson(route('admin.cases.prescription.regenerate', $case->case_number))
        ->assertJsonValidationErrors('prescription');

    $this->actingAs($admin)
        ->postJson(route('admin.cases.prescription.regenerate', $case->case_number), [
            'prescription' => UploadedFile::fake()->image('rx.png'),
        ])
        ->assertJsonValidationErrors('prescription');

    expect($case->files()->count())->toBe(0);
});

test('admin prescription regenerate returns 404 when the case has no items or does not exist', function () {
    Storage::fake('local');

    $admin = createAdminPanelUser('cases-rx-regen-empty@dev.com');
    $case = DentalCase::factory()->submitted()->create();
    $upload = fn () => UploadedFile::fake()->create('rx.pdf', 12, 'application/pdf');

    $this->actingAs($admin)
        ->postJson(route('admin.cases.prescription.regenerate', $case->case_number), ['prescription' => $upload()])
        ->assertNotFound();

    $this->actingAs($admin)
        ->postJson(route('admin.cases.prescription.regenerate', 'ADX-00000'), ['prescription' => $upload()])
        ->assertNotFound();

    expect($case->files()->count())->toBe(0);
});

test('users without case permissions cannot regenerate a prescription pdf', function () {
    Storage::fake('local');

    createAdminPanelUser('cases-rx-regen-owner@dev.com');
    $case = DentalCase::factory()->submitted()->create();
    DentalCaseItem::factory()->create(['case_id' => $case->id]);

    $this->actingAs(User::factory()->create())
        ->postJson(route('admin.cases.prescription.regenerate', $case->case_number), [
            'prescription' => UploadedFile::fake()->create('rx.pdf', 12, 'application/pdf'),
        ])
        ->assertForbidden();

    expect($case->files()->count())->toBe(0);
});

test('admin case list flags cases that have prescription items', function () {
    $admin = createAdminPanelUser('cases-rx-flag@dev.com');
    $case = DentalCase::factory()->submitted()->create();
    DentalCaseItem::factory()->create(['case_id' => $case->id]);

    $this->actingAs($admin)
        ->get(route('admin.cases.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('cases.0.has_prescription_items', true)
        );
});

test('admin case download returns 404 when a case has no files', function () {
    $admin = createAdminPanelUser('cases-no-files@dev.com');
    $case = DentalCase::factory()->submitted()->create();

    $this->actingAs($admin)
        ->get(route('admin.cases.files.download', $case->case_number))
        ->assertNotFound();
});

test('admins can search and filter all cases', function () {
    $admin = createAdminPanelUser('cases-filter@dev.com');
    $client = DentalClient::factory()->create(['name' => 'Alpha Dental']);
    $otherClient = DentalClient::factory()->create(['name' => 'Beta Dental']);

    $match = DentalCase::factory()->configureFor($admin, $client)->submitted()->create([
        'case_number' => 'ADX-SEARCH1',
        'patient_name_snapshot' => 'Searchable Patient',
        'status' => DentalCaseStatus::Submitted,
    ]);
    DentalCase::factory()->configureFor($admin, $otherClient)->submitted()->create([
        'case_number' => 'ADX-OTHER1',
        'patient_name_snapshot' => 'Other Patient',
        'status' => DentalCaseStatus::Completed,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.cases.index', [
            'search' => 'Searchable',
            'filters' => [
                'status' => 'submitted',
                'client_id' => $client->id,
            ],
        ]))
        ->assertOk()
        ->assertInertia(
            fn (Assert $page) => $page
                ->component('backend/Admin/AllCases')
                ->has('cases', 1)
                ->where('cases.0.id', $match->case_number)
                ->where('search', 'Searchable')
                ->where('filters.status', 'submitted')
                ->where('filters.client_id', (string) $client->id)
        );
});

test('admins can edit any case via admin routes', function () {
    $admin = createAdminPanelUser('cases-edit@dev.com');
    $dentist = User::factory()->create();
    $dentist->assignRole(AppPermissions::DENTIST_ROLE);
    $case = DentalCase::factory()->configureFor($dentist)->submitted()->create([
        'patient_name_snapshot' => 'Admin Edit Patient',
        'lock_version' => 1,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.cases.edit', $case))
        ->assertOk()
        ->assertInertia(
            fn (Assert $page) => $page
                ->component('backend/User/CreateCase')
                ->where('adminMode', true)
                ->where('draftCase.patientName', 'Admin Edit Patient')
                ->where('draftCase.databaseId', $case->id)
        );

    $this->actingAs($admin)
        ->put(route('admin.cases.update', $case), [
            'intent' => 'draft',
            'client_id' => $case->client_id,
            'patient_name' => 'Admin Updated Patient',
            'lock_version' => 1,
        ])
        ->assertRedirect(route('admin.cases.index'));

    $case->refresh();

    expect($case->patient_name_snapshot)->toBe('Admin Updated Patient')
        ->and($case->status)->toBe(DentalCaseStatus::Submitted)
        ->and($case->lock_version)->toBe(2);
});

test('admin case update enforces the bridge rule and service enums on submit', function () {
    $admin = createAdminPanelUser('cases-bridge-rule@dev.com');
    $dentist = User::factory()->create();
    $dentist->assignRole(AppPermissions::DENTIST_ROLE);
    $case = DentalCase::factory()->configureFor($dentist)->submitted()->create(['lock_version' => 1]);

    $group = DentalProductGroup::factory()->create(['is_active' => true]);
    DentalProduct::factory()->create([
        'code' => 'crown',
        'name' => 'Crown / Retainer',
        'is_active' => true,
        'dental_product_group_id' => $group->id,
    ]);

    $crown = fn (int $tooth): array => [
        'product_key' => 'crown',
        'teeth' => [$tooth],
        'quantity' => 1,
        'kind' => 'tooth',
        'config' => [],
    ];
    $payload = [
        'intent' => 'submit',
        'client_id' => $case->client_id,
        'patient_name' => 'Admin Bridge Rule',
        'due_date' => now()->addDays(5)->toDateString(),
        'lock_version' => 1,
        'service' => 'design',
        'items' => json_encode([
            $crown(11),
            $crown(12),
            [...$crown(11), 'teeth' => [11, 12], 'quantity' => 2, 'kind' => 'bridge', 'bridge_from' => 11, 'bridge_to' => 12],
        ]),
    ];

    $this->actingAs($admin)
        ->put(route('admin.cases.update', $case), $payload)
        ->assertSessionHasErrors('items.2.kind');

    $this->actingAs($admin)
        ->put(route('admin.cases.update', $case), [...$payload, 'service' => 'teleport', 'items' => json_encode([$crown(11)])])
        ->assertSessionHasErrors('service');

    expect($case->fresh()->lock_version)->toBe(1);
});

test('all cases index includes database_id for Load', function () {
    $admin = createAdminPanelUser('cases-load-id@dev.com');
    $case = DentalCase::factory()->submitted()->create();

    $this->actingAs($admin)
        ->get(route('admin.cases.index'))
        ->assertOk()
        ->assertInertia(
            fn (Assert $page) => $page
                ->where('cases.0.database_id', $case->id)
        );
});

test('assignment center provides role-grouped assignment data', function () {
    $admin = createAdminPanelUser('assign-designer@dev.com');

    $this->actingAs($admin)
        ->get(route('admin.assignments.index'))
        ->assertOk()
        ->assertInertia(
            fn (Assert $page) => $page
                ->component('backend/Admin/AssignmentCenter')
                ->has('roles')
                ->has('unassignedQueue')
                ->has('assignableUsers')
                ->has('designerQueue')
        );
});

test('authenticated admins can view remaining admin pages', function (string $routeName, string $component) {
    $admin = createAdminPanelUser($routeName.'@dev.com');

    $this->actingAs($admin)
        ->get(route($routeName))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component($component));
})->with([
    'assignments' => ['admin.assignments.index', 'backend/Admin/AssignmentCenter'],
    'design reviews' => ['admin.design-reviews.index', 'backend/Admin/DesignReviews'],
    'manufacturing' => ['admin.manufacturing.index', 'backend/Admin/ManufacturingOrders'],
    'products' => ['admin.products.index', 'backend/Admin/ProductsServices'],
    'billing' => ['admin.billing.index', 'backend/Admin/BillingFinance'],
    'reports' => ['admin.reports.index', 'backend/Admin/ReportsAnalytics'],
    'notifications' => ['admin.notifications.index', 'backend/Admin/Notifications'],
    'settings' => ['admin.settings.index', 'backend/Admin/SystemSettings'],
]);
