<?php

namespace Tests\Feature;

use App\Exports\AssetsExport;
use App\Models\Asset;
use App\Models\Attachment;
use App\Models\Category;
use App\Models\Department;
use App\Models\Property;
use App\Models\Role;
use App\Models\User;
use App\Services\TenantBackupService;
use App\Services\TenantRestoreService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

class ExportAndBackupV016Test extends TestCase
{
    use RefreshDatabase;

    private Property $propertyA;
    private Property $propertyB;
    private Department $deptA;
    private Category $catA;
    private User $adminA;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');

        $this->propertyA = Property::factory()->create(['name' => 'Alpha Property', 'code' => 'ALP']);
        $this->propertyB = Property::factory()->create(['name' => 'Beta Property', 'code' => 'BET']);

        $adminRole = Role::factory()->create([
            'property_id' => $this->propertyA->id,
            'name' => 'admin',
            'perm_assets' => 'full access',
            'perm_users' => 'full access',
        ]);
        $this->deptA = Department::factory()->create([
            'property_id' => $this->propertyA->id,
            'name' => 'IT Dept',
            'code' => 'IT',
            'is_executive_oversight' => true,
        ]);
        $this->catA = Category::factory()->create([
            'property_id' => $this->propertyA->id,
            'name' => 'Hardware',
            'code' => 'HW',
        ]);
        $this->adminA = User::factory()->create([
            'property_id' => $this->propertyA->id,
            'role_id' => $adminRole->id,
            'department_id' => $this->deptA->id,
        ]);
    }

    public function test_assets_and_users_index_render_200_with_zero_cls_toolbar(): void
    {
        $this->assertFalse(Route::has('assets.bulk-update'));
        $this->assertFalse(Route::has('users.bulk-update'));
        $this->assertTrue(Route::has('assets.bulk-delete'));
        $this->assertTrue(Route::has('users.bulk-delete'));
        $this->assertTrue(Route::has('assets.import.bulk-update-rows'));

        Asset::create([
            'tag' => 'IDX-01',
            'name' => 'Display Unit',
            'category_id' => $this->catA->id,
            'department_id' => $this->deptA->id,
            'property_id' => $this->propertyA->id,
            'status' => 'in_service',
            'service_type' => 'Warranty Care',
            'eol_date' => today()->addDays(20)->toDateString(),
        ]);

        User::factory()->create([
            'name' => 'Regular Member',
            'property_id' => $this->propertyA->id,
            'role_id' => $this->adminA->role_id,
            'department_id' => $this->deptA->id,
            'is_super_admin' => false,
        ]);

        $this->actingAs($this->adminA)
            ->get(route('assets.index'))
            ->assertOk()
            ->assertSee('min-h-[42px]', false)
            ->assertSee('Warranty Care')
            ->assertSee('nihamDataGrid', false)
            ->assertSee('toggleRow', false)
            ->assertSee('bulk-delete', false)
            ->assertDontSee('bulkUpdate(', false)
            ->assertDontSee('/bulk-update', false)
            ->assertDontSee('bulkHintText', false);

        $this->actingAs($this->adminA)
            ->get(route('users.index'))
            ->assertOk()
            ->assertSee('min-h-[42px]', false)
            ->assertSee('Regular Member')
            ->assertSee('nihamDataGrid', false)
            ->assertSee('toggleRow', false)
            ->assertSee('bulk-delete', false)
            ->assertDontSee('bulkUpdate(', false)
            ->assertDontSee('/bulk-update', false)
            ->assertDontSee('bulkHintText', false);
    }

    public function test_assets_export_has_16_columns_and_pdf_renders_15_columns_with_overdue_highlight(): void
    {
        $overdue = Asset::create([
            'tag' => 'EXP-1',
            'name' => 'Expired Core',
            'category_id' => $this->catA->id,
            'department_id' => $this->deptA->id,
            'property_id' => $this->propertyA->id,
            'location' => 'Rack 1',
            'service_type' => 'Gold Support',
            'status' => 'in_service',
            'eol_date' => today()->subDays(3)->toDateString(),
        ]);
        $upcoming = Asset::create([
            'tag' => 'EXP-2',
            'name' => 'Fresh Core',
            'category_id' => $this->catA->id,
            'department_id' => $this->deptA->id,
            'property_id' => $this->propertyA->id,
            'location' => 'Rack 2',
            'service_type' => 'Silver Support',
            'status' => 'in_service',
            'eol_date' => today()->addDays(90)->toDateString(),
        ]);

        $collection = Asset::with(['category', 'department'])->orderBy('tag')->get();
        $export = new AssetsExport($collection, [], 'Alpha Property');
        $headings = $export->headings();
        $columnRow = end($headings);

        $this->assertCount(16, $columnRow);
        $this->assertSame('Location', $columnRow[5]);
        $this->assertSame('Service Type', $columnRow[6]);
        $this->assertSame('Warranty Date', $columnRow[11]);
        $this->assertSame('EOL Date', $columnRow[12]);

        $mapped = $export->map($overdue);
        $this->assertCount(16, $mapped);
        $this->assertSame('Gold Support', $mapped[6]);
        $this->assertSame($overdue->eol_date->format('Y-m-d'), $mapped[12]);

        // PDF Blade rendering
        $html = view('assets.pdf', [
            'assets' => $collection,
            'propertyName' => 'Alpha Property',
            'filters' => [],
        ])->render();

        $this->assertSame(15, substr_count($html, '<th '));
        $this->assertStringContainsString('Gold Support', $html);
        $this->assertStringContainsString('class="eol-overdue"', $html);
        $this->assertSame(1, substr_count($html, 'class="eol-overdue"'));
    }

    public function test_backup_and_restore_v016_round_trip_isolates_private_media_on_local_disk(): void
    {
        $asset = Asset::create([
            'tag' => 'BKP-001',
            'name' => 'Core Switch',
            'category_id' => $this->catA->id,
            'department_id' => $this->deptA->id,
            'property_id' => $this->propertyA->id,
            'location' => 'IDF-1',
            'service_type' => 'Managed SLA',
            'eol_date' => '2029-11-30',
            'status' => 'in_service',
        ]);

        $photoPath = 'attachments/switch_main.jpg';
        Storage::disk('public')->put($photoPath, 'public-photo-bytes');
        Attachment::create([
            'uuid' => (string) Str::uuid(),
            'asset_id' => $asset->id,
            'path' => $photoPath,
            'type' => 'image/jpeg',
            'original_name' => 'switch_main.jpg',
        ]);

        $doc1Path = "asset-documents/{$this->propertyA->id}/{$asset->id}/doc1.pdf";
        $doc2Path = "asset-documents/{$this->propertyA->id}/{$asset->id}/doc2.jpg";
        Storage::disk('local')->put($doc1Path, 'private-pdf-bytes');
        Storage::disk('local')->put($doc2Path, 'private-jpg-bytes');

        $asset->documents()->create([
            'uuid' => (string) Str::orderedUuid(),
            'property_id' => $this->propertyA->id,
            'path' => $doc1Path,
            'original_name' => 'contract.pdf',
            'mime_type' => 'application/pdf',
            'size' => 17,
            'uploaded_by' => $this->adminA->id,
        ]);
        $asset->documents()->create([
            'uuid' => (string) Str::orderedUuid(),
            'property_id' => $this->propertyA->id,
            'path' => $doc2Path,
            'original_name' => 'photo.jpg',
            'mime_type' => 'image/jpeg',
            'size' => 17,
            'uploaded_by' => $this->adminA->id,
        ]);

        $zipPath = (new TenantBackupService($this->propertyA))->build();

        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($zipPath) === true);

            $data = json_decode((string) $zip->getFromName('data.json'), true);
            $this->assertSame('Managed SLA', $data['assets'][0]['service_type']);
            $this->assertSame('2029-11-30', substr((string) $data['assets'][0]['eol_date'], 0, 10));
            $this->assertCount(2, $data['assets'][0]['documents']);

            // Verify private media isolation in ZIP
            $this->assertNotFalse($zip->locateName("media/{$photoPath}"));
            $this->assertNotFalse($zip->locateName("private-media/{$doc1Path}"));
            $this->assertNotFalse($zip->locateName("private-media/{$doc2Path}"));
            $this->assertFalse($zip->locateName("media/{$doc1Path}"));
            $this->assertFalse($zip->locateName("media/{$doc2Path}"));
            $zip->close();

            // Fresh fake disks before restore to prove exact disk targeting
            Storage::fake('public');
            Storage::fake('local');

            (new TenantRestoreService($this->propertyB, $zipPath))->restore();

            $restored = Asset::withoutGlobalScopes()
                ->where('property_id', $this->propertyB->id)
                ->where('tag', 'BKP-001')
                ->firstOrFail();

            $this->assertSame('Managed SLA', $restored->service_type);
            $this->assertSame('2029-11-30', $restored->eol_date?->toDateString());

            $docs = $restored->documents()->get();
            $this->assertCount(2, $docs);
            foreach ($docs as $doc) {
                $this->assertSame($this->propertyB->id, $doc->property_id);
                $this->assertNull($doc->uploaded_by);
                Storage::disk('local')->assertExists($doc->path);
                Storage::disk('public')->assertMissing($doc->path);
            }

            Storage::disk('public')->assertExists($photoPath);
        } finally {
            @unlink($zipPath);
        }
    }

    public function test_restore_is_backward_compatible_with_v015_archive(): void
    {
        $zipPath = storage_path('app/test-v015-'.Str::uuid().'.zip');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);

        $catUuid = (string) Str::uuid();
        $deptUuid = (string) Str::uuid();
        $assetUuid = (string) Str::uuid();

        $zip->addFromString('manifest.json', json_encode([
            'niham_schema_version' => 1,
            'exported_at' => now()->toIso8601String(),
            'property_uuid' => $this->propertyA->uuid,
            'property_name' => 'Legacy Property',
            'property_code' => 'LEG',
        ]));

        // v0.15.0 payload: NO service_type, NO eol_date, NO documents key
        $zip->addFromString('data.json', json_encode([
            'property' => ['name' => 'Legacy Property', 'code' => 'LEG', 'address' => 'Street 1', 'accent_color' => '#4f46e5'],
            'roles' => [],
            'departments' => [['uuid' => $deptUuid, 'name' => 'Legacy Dept', 'code' => 'LGD', 'notes' => null, 'is_executive_oversight' => false]],
            'categories' => [['uuid' => $catUuid, 'name' => 'Legacy Cat', 'code' => 'LGC', 'notes' => null]],
            'assets' => [[
                'uuid' => $assetUuid,
                'tag' => 'LEG-001',
                'name' => 'Legacy Server',
                'category_uuid' => $catUuid,
                'department_uuid' => $deptUuid,
                'location' => 'Room 1',
                'status' => 'in_service',
                'serial_number' => 'SN-LEG',
                'model' => 'Gen8',
                'purchase_date' => '2022-01-10',
                'warranty_date' => '2024-01-10',
                'purchase_cost' => 1000,
                'vendor' => 'HP',
                'desc' => null,
                'remarks' => 'Legacy row',
                'attachment' => null,
                'histories' => [],
            ]],
        ]));
        $zip->close();

        try {
            (new TenantRestoreService($this->propertyB, $zipPath))->restore();

            $restored = Asset::withoutGlobalScopes()
                ->where('property_id', $this->propertyB->id)
                ->where('tag', 'LEG-001')
                ->firstOrFail();

            $this->assertSame('Legacy Server', $restored->name);
            $this->assertNull($restored->service_type);
            $this->assertNull($restored->eol_date);
            $this->assertCount(0, $restored->documents()->get());
        } finally {
            @unlink($zipPath);
        }
    }
}
