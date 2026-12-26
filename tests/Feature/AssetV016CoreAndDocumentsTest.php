<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetDocument;
use App\Models\Attachment;
use App\Models\Category;
use App\Models\Department;
use App\Models\Property;
use App\Models\Role;
use App\Models\User;
use App\Services\AssetDocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class AssetV016CoreAndDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private Property $propertyA;
    private Property $propertyB;
    private Department $deptA1;
    private Department $deptA2;
    private Department $execDeptA;
    private Category $catA;
    private User $adminA;
    private User $staffA1;
    private User $staffA2;
    private User $adminB;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');

        $this->propertyA = Property::factory()->create(['name' => 'Alpha Hotel', 'code' => 'ALP']);
        $this->propertyB = Property::factory()->create(['name' => 'Beta Hotel', 'code' => 'BET']);

        $adminRoleA = Role::factory()->create([
            'property_id' => $this->propertyA->id,
            'name' => 'admin',
            'perm_assets' => 'full access',
        ]);
        $staffRoleA = Role::factory()->create([
            'property_id' => $this->propertyA->id,
            'name' => 'staff',
            'perm_assets' => 'full access',
        ]);
        $adminRoleB = Role::factory()->create([
            'property_id' => $this->propertyB->id,
            'name' => 'admin',
            'perm_assets' => 'full access',
        ]);

        $this->execDeptA = Department::factory()->create([
            'property_id' => $this->propertyA->id,
            'name' => 'Executive',
            'code' => 'EXE',
            'is_executive_oversight' => true,
        ]);
        $this->deptA1 = Department::factory()->create([
            'property_id' => $this->propertyA->id,
            'name' => 'IT',
            'code' => 'IT',
            'is_executive_oversight' => false,
        ]);
        $this->deptA2 = Department::factory()->create([
            'property_id' => $this->propertyA->id,
            'name' => 'Housekeeping',
            'code' => 'HK',
            'is_executive_oversight' => false,
        ]);
        $deptB = Department::factory()->create([
            'property_id' => $this->propertyB->id,
            'name' => 'IT Beta',
            'code' => 'ITB',
            'is_executive_oversight' => true,
        ]);

        $this->catA = Category::factory()->create([
            'property_id' => $this->propertyA->id,
            'name' => 'Equipment',
            'code' => 'EQP',
        ]);

        $this->adminA = User::factory()->create([
            'property_id' => $this->propertyA->id,
            'role_id' => $adminRoleA->id,
            'department_id' => $this->execDeptA->id,
        ]);
        $this->staffA1 = User::factory()->create([
            'property_id' => $this->propertyA->id,
            'role_id' => $staffRoleA->id,
            'department_id' => $this->deptA1->id,
        ]);
        $this->staffA2 = User::factory()->create([
            'property_id' => $this->propertyA->id,
            'role_id' => $staffRoleA->id,
            'department_id' => $this->deptA2->id,
        ]);
        $this->adminB = User::factory()->create([
            'property_id' => $this->propertyB->id,
            'role_id' => $adminRoleB->id,
            'department_id' => $deptB->id,
        ]);
    }

    private function createFakePdf(string $name = 'manual.pdf'): UploadedFile
    {
        $pdfContent = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";

        return UploadedFile::fake()->createWithContent($name, $pdfContent);
    }

    private function makeAsset(array $overrides = []): Asset
    {
        return Asset::create(array_merge([
            'tag' => 'ALP-'.Str::upper(Str::random(5)),
            'name' => 'Core Asset',
            'category_id' => $this->catA->id,
            'department_id' => $this->deptA1->id,
            'property_id' => $this->propertyA->id,
            'status' => 'in_service',
        ], $overrides));
    }

    public function test_create_and_update_asset_with_service_type_eol_date_and_documents_compresses_images_to_local_disk(): void
    {
        $this->actingAs($this->adminA);

        $png = UploadedFile::fake()->image('evidence.png', 2400, 1200);
        $pdf = $this->createFakePdf('contract.pdf');

        $this->post(route('assets.store'), [
            'tag' => 'SVC-001',
            'name' => 'Server Rack',
            'category_id' => $this->catA->id,
            'department_id' => $this->deptA1->id,
            'location' => 'Data Center',
            'service_type' => 'Preventive Maintenance',
            'status' => 'in_service',
            'warranty_duration' => 'none',
            'eol_date' => '2028-06-15',
            'documents' => [$png, $pdf],
        ])->assertRedirect();

        $asset = Asset::withoutGlobalScopes()->where('tag', 'SVC-001')->firstOrFail();
        $this->assertSame('Preventive Maintenance', $asset->service_type);
        $this->assertSame('2028-06-15', $asset->eol_date?->toDateString());

        $docs = $asset->documents()->get();
        $this->assertCount(2, $docs);

        $imgDoc = $docs->firstWhere('mime_type', 'image/jpeg');
        $pdfDoc = $docs->firstWhere('mime_type', 'application/pdf');

        $this->assertNotNull($imgDoc, 'Uploaded PNG should be compressed to image/jpeg');
        $this->assertStringEndsWith('.jpg', $imgDoc->path);
        $this->assertStringEndsWith('.jpg', $imgDoc->original_name);
        Storage::disk('local')->assertExists($imgDoc->path);
        Storage::disk('public')->assertMissing($imgDoc->path);

        $dimensions = getimagesizefromstring(Storage::disk('local')->get($imgDoc->path));
        $this->assertNotFalse($dimensions);
        $this->assertLessThanOrEqual(1920, $dimensions[0]);

        $this->assertNotNull($pdfDoc);
        Storage::disk('local')->assertExists($pdfDoc->path);
        Storage::disk('public')->assertMissing($pdfDoc->path);

        // Update asset with new service_type, eol_date, and one additional image
        $secondImage = UploadedFile::fake()->image('label.png', 800, 600);
        $this->put(route('assets.update', $asset), [
            'tag' => 'SVC-001',
            'name' => 'Server Rack Updated',
            'category_id' => $this->catA->id,
            'department_id' => $this->deptA1->id,
            'service_type' => 'Annual Calibration',
            'status' => 'in_service',
            'warranty_duration' => 'none',
            'eol_date' => '2029-01-20',
            'documents' => [$secondImage],
        ])->assertRedirect();

        $asset->refresh();
        $this->assertSame('Annual Calibration', $asset->service_type);
        $this->assertSame('2029-01-20', $asset->eol_date?->toDateString());
        $this->assertCount(3, $asset->documents()->get());
    }

    public function test_partial_update_without_service_type_or_eol_date_preserves_existing_values(): void
    {
        $this->actingAs($this->adminA);

        $asset = $this->makeAsset([
            'tag' => 'PART-001',
            'service_type' => 'On-Site Support',
            'eol_date' => '2027-12-31',
        ]);

        $this->put(route('assets.update', $asset), [
            'tag' => 'PART-001',
            'name' => $asset->name,
            'category_id' => $this->catA->id,
            'status' => 'out_of_service',
            'warranty_duration' => 'none',
        ])->assertRedirect();

        $asset->refresh();
        $this->assertSame('out_of_service', $asset->status);
        $this->assertSame('On-Site Support', $asset->service_type);
        $this->assertSame('2027-12-31', $asset->eol_date?->toDateString());
    }

    public function test_index_filters_for_service_type_and_eol_date(): void
    {
        $this->actingAs($this->adminA);

        $overdue = $this->makeAsset([
            'tag' => 'EOL-OVERDUE',
            'name' => 'Old Switch',
            'service_type' => 'Network Care',
            'eol_date' => today()->subDays(5)->toDateString(),
        ]);
        $in10Days = $this->makeAsset([
            'tag' => 'EOL-10D',
            'name' => 'Mid Router',
            'service_type' => 'Network Care',
            'eol_date' => today()->addDays(10)->toDateString(),
        ]);
        $in25Days = $this->makeAsset([
            'tag' => 'EOL-25D',
            'name' => 'Near Firewall',
            'service_type' => 'Security Audit',
            'eol_date' => today()->addDays(25)->toDateString(),
        ]);
        $in60Days = $this->makeAsset([
            'tag' => 'EOL-60D',
            'name' => 'Future UPS',
            'service_type' => 'Power Maintenance',
            'eol_date' => today()->addDays(60)->toDateString(),
        ]);

        $this->get(route('assets.index', ['service_type' => 'Security Audit']))
            ->assertOk()
            ->assertSee('Near Firewall')
            ->assertDontSee('Old Switch');

        $this->get(route('assets.index', ['eol_status' => 'overdue']))
            ->assertOk()
            ->assertSee('Old Switch')
            ->assertDontSee('Mid Router');

        $this->get(route('assets.index', ['eol_status' => 'upcoming_30']))
            ->assertOk()
            ->assertSee('Mid Router')
            ->assertSee('Near Firewall')
            ->assertDontSee('Old Switch')
            ->assertDontSee('Future UPS');

        $this->get(route('assets.index', ['eol_status' => 'upcoming', 'eol_days' => 15]))
            ->assertOk()
            ->assertSee('Mid Router')
            ->assertDontSee('Near Firewall')
            ->assertDontSee('Old Switch');
    }

    public function test_overdue_highlight_boundary_marks_yesterday_but_not_today(): void
    {
        $this->actingAs($this->adminA);

        $yesterday = today()->subDay();
        $today = today();

        $overdueAsset = $this->makeAsset([
            'tag' => 'BND-YEST',
            'name' => 'Yesterday Asset',
            'eol_date' => $yesterday->toDateString(),
        ]);
        $todayAsset = $this->makeAsset([
            'tag' => 'BND-TODAY',
            'name' => 'Today Asset',
            'eol_date' => $today->toDateString(),
        ]);

        // Show page checks
        $this->get(route('assets.show', $overdueAsset))
            ->assertOk()
            ->assertSee('bg-red-100 text-red-800 dark:bg-red-900/60 dark:text-red-200', false)
            ->assertSee(__('messages.overdue'));

        $this->get(route('assets.show', $todayAsset))
            ->assertOk()
            ->assertDontSee('bg-red-100 text-red-800 dark:bg-red-900/60 dark:text-red-200', false)
            ->assertDontSee('· '.__('messages.overdue'));

        // Index page checks (isolated via eol_status or search)
        $this->get(route('assets.index', ['search' => 'BND-YEST']))
            ->assertOk()
            ->assertSee('bg-red-100 text-red-800 dark:bg-red-900/60 dark:text-red-200', false);

        $this->get(route('assets.index', ['search' => 'BND-TODAY']))
            ->assertOk()
            ->assertDontSee('bg-red-100 text-red-800 dark:bg-red-900/60 dark:text-red-200', false);
    }

    public function test_documents_rbac_isolation_and_anti_idor(): void
    {
        $asset1 = $this->makeAsset(['tag' => 'DOC-A1', 'department_id' => $this->deptA1->id]);
        $asset2 = $this->makeAsset(['tag' => 'DOC-A2', 'department_id' => $this->deptA2->id]);

        $service = app(AssetDocumentService::class);
        $doc1 = $service->storeUploadedFiles($asset1, [$this->createFakePdf('doc1.pdf')], $this->staffA1->id)->first();
        $doc2 = $service->storeUploadedFiles($asset2, [$this->createFakePdf('doc2.pdf')], $this->staffA2->id)->first();

        // Authorized staff in own department can preview inline (with nosniff), download, upload, delete
        $this->actingAs($this->staffA1);
        $preview = $this->get(route('assets.documents.preview', [$asset1, $doc1]));
        $preview->assertOk();
        $this->assertSame('nosniff', $preview->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('inline', (string) $preview->headers->get('Content-Disposition'));

        $this->get(route('assets.documents.download', [$asset1, $doc1]))->assertOk();

        // Anti-IDOR: mismatched asset + document returns 404
        $this->get(route('assets.documents.preview', [$asset1, $doc2]))->assertNotFound();
        $this->get(route('assets.documents.download', [$asset1, $doc2]))->assertNotFound();
        $this->delete(route('assets.documents.destroy', [$asset1, $doc2]))->assertNotFound();

        // Cross-department non-executive staff receives 403
        $this->actingAs($this->staffA2);
        $this->get(route('assets.documents.preview', [$asset1, $doc1]))->assertForbidden();
        $this->get(route('assets.documents.download', [$asset1, $doc1]))->assertForbidden();
        $this->post(route('assets.documents.store', $asset1), ['documents' => [$this->createFakePdf('x.pdf')]])->assertForbidden();
        $this->delete(route('assets.documents.destroy', [$asset1, $doc1]))->assertForbidden();

        // Cross-property admin is blocked by PropertyScope (404)
        $this->actingAs($this->adminB);
        $this->get(route('assets.documents.preview', [$asset1, $doc1]))->assertNotFound();
        $this->get(route('assets.documents.download', [$asset1, $doc1]))->assertNotFound();
        $this->delete(route('assets.documents.destroy', [$asset1, $doc1]))->assertNotFound();

        // Authorized upload & delete succeed
        $this->actingAs($this->staffA1);
        $this->post(route('assets.documents.store', $asset1), [
            'documents' => [$this->createFakePdf('added.pdf')],
        ])->assertRedirect();
        $this->assertCount(2, $asset1->documents()->get());

        $this->delete(route('assets.documents.destroy', [$asset1, $doc1]))->assertRedirect();
        $this->assertDatabaseMissing('asset_documents', ['id' => $doc1->id]);
        Storage::disk('local')->assertMissing($doc1->path);
    }

    public function test_zero_orphan_storage_across_document_delete_asset_force_delete_and_property_destroy(): void
    {
        $service = app(AssetDocumentService::class);

        // 1. Asset forceDelete cleans both public primary photo and local documents
        $asset = $this->makeAsset(['tag' => 'DEL-001']);
        $photoPath = 'attachments/primary_del.jpg';
        Storage::disk('public')->put($photoPath, 'photo bytes');
        Attachment::create([
            'uuid' => (string) Str::uuid(),
            'asset_id' => $asset->id,
            'path' => $photoPath,
            'type' => 'image/jpeg',
            'original_name' => 'primary_del.jpg',
        ]);
        $doc = $service->storeUploadedFiles($asset, [$this->createFakePdf('keep.pdf')], $this->adminA->id)->first();
        $docPath = $doc->path;

        $asset->forceDelete();

        Storage::disk('public')->assertMissing($photoPath);
        Storage::disk('local')->assertMissing($docPath);
        $this->assertDatabaseMissing('attachments', ['path' => $photoPath]);
        $this->assertDatabaseMissing('asset_documents', ['path' => $docPath]);

        // 2. Property destroy cleans both active AND soft-deleted asset files across public & local disks
        $activeAsset = $this->makeAsset(['tag' => 'PDEL-ACT']);
        $trashedAsset = $this->makeAsset(['tag' => 'PDEL-TRASH']);

        $activePhoto = 'attachments/active_prop.jpg';
        $trashedPhoto = 'attachments/trashed_prop.jpg';
        Storage::disk('public')->put($activePhoto, 'a');
        Storage::disk('public')->put($trashedPhoto, 't');

        Attachment::create([
            'uuid' => (string) Str::uuid(),
            'asset_id' => $activeAsset->id,
            'path' => $activePhoto,
            'type' => 'image/jpeg',
        ]);
        Attachment::create([
            'uuid' => (string) Str::uuid(),
            'asset_id' => $trashedAsset->id,
            'path' => $trashedPhoto,
            'type' => 'image/jpeg',
        ]);

        $activeDoc = $service->storeUploadedFiles($activeAsset, [$this->createFakePdf('a.pdf')], $this->adminA->id)->first();
        $trashedDoc = $service->storeUploadedFiles($trashedAsset, [$this->createFakePdf('t.pdf')], $this->adminA->id)->first();
        $trashedAsset->delete(); // soft delete

        $superAdmin = User::factory()->create([
            'is_super_admin' => true,
            'property_id' => null,
            'role_id' => null,
            'department_id' => null,
        ]);

        $this->actingAs($superAdmin)
            ->delete(route('properties.destroy', $this->propertyA), [
                'confirm_code' => $this->propertyA->code,
            ])->assertRedirect(route('properties.index'));

        Storage::disk('public')->assertMissing($activePhoto);
        Storage::disk('public')->assertMissing($trashedPhoto);
        Storage::disk('local')->assertMissing($activeDoc->path);
        Storage::disk('local')->assertMissing($trashedDoc->path);
        $this->assertDatabaseMissing('asset_documents', ['path' => $activeDoc->path]);
        $this->assertDatabaseMissing('asset_documents', ['path' => $trashedDoc->path]);
    }

    public function test_purchase_cost_supports_large_values_and_validates_overflow_bounds(): void
    {
        $this->actingAs($this->adminA);

        $basePayload = [
            'tag' => 'COST-001',
            'name' => 'Core Server Cluster',
            'category_id' => $this->catA->id,
            'department_id' => $this->deptA1->id,
            'status' => 'in_service',
            'warranty_duration' => 'none',
        ];

        $this->post(route('assets.store'), array_merge($basePayload, [
            'purchase_cost' => '321321321412',
        ]))->assertRedirect();

        $this->assertDatabaseHas('assets', [
            'tag' => 'COST-001',
            'purchase_cost' => '321321321412.00',
        ]);

        $this->post(route('assets.store'), array_merge($basePayload, [
            'tag' => 'COST-OVER',
            'purchase_cost' => '9999999999999999',
        ]))->assertSessionHasErrors(['purchase_cost']);

        $this->post(route('assets.store'), array_merge($basePayload, [
            'tag' => 'COST-NEG',
            'purchase_cost' => '-100',
        ]))->assertSessionHasErrors(['purchase_cost']);

        $this->assertDatabaseMissing('assets', ['tag' => 'COST-OVER']);
        $this->assertDatabaseMissing('assets', ['tag' => 'COST-NEG']);

        $this->post(route('assets.bulk-manual.store'), [
            'assets' => [[
                'tag' => 'COST-BULK-OK',
                'name' => 'Bulk High Value Asset',
                'category_id' => $this->catA->id,
                'department_id' => $this->deptA1->id,
                'status' => 'in_service',
                'purchase_cost' => '321321321412',
            ]],
        ])->assertRedirect();

        $this->assertDatabaseHas('assets', [
            'tag' => 'COST-BULK-OK',
            'purchase_cost' => '321321321412.00',
        ]);

        $this->post(route('assets.bulk-manual.store'), [
            'assets' => [[
                'tag' => 'COST-BULK-OVER',
                'name' => 'Bulk Overflow Asset',
                'category_id' => $this->catA->id,
                'department_id' => $this->deptA1->id,
                'status' => 'in_service',
                'purchase_cost' => '9999999999999999',
            ]],
        ])->assertSessionHasErrors(['assets.0.purchase_cost']);

        $this->assertDatabaseMissing('assets', ['tag' => 'COST-BULK-OVER']);
    }
}
