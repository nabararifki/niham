<?php

namespace Tests\Feature;

use App\Jobs\ProcessImportJob;
use App\Models\Asset;
use App\Models\Category;
use App\Models\Department;
use App\Models\Property;
use App\Models\Role;
use App\Models\User;
use App\Services\AssetImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class SmartImportAndBulkManualV016Test extends TestCase
{
    use RefreshDatabase;

    private Property $property;
    private Department $department;
    private Category $category;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->property = Property::factory()->create(['name' => 'Gamma Hotel', 'code' => 'GAM']);
        $role = Role::factory()->create([
            'property_id' => $this->property->id,
            'name' => 'admin',
            'perm_assets' => 'full access',
        ]);
        $this->department = Department::factory()->create([
            'property_id' => $this->property->id,
            'name' => 'Engineering',
            'code' => 'ENG',
            'is_executive_oversight' => true,
        ]);
        $this->category = Category::factory()->create([
            'property_id' => $this->property->id,
            'name' => 'Machinery',
            'code' => 'MCH',
        ]);
        $this->user = User::factory()->create([
            'property_id' => $this->property->id,
            'role_id' => $role->id,
            'department_id' => $this->department->id,
        ]);
    }

    public function test_header_mapping_proposals_detect_bilingual_service_type_and_eol_date_without_conflicts(): void
    {
        $service = app(AssetImportService::class);
        $tempPath = tempnam(sys_get_temp_dir(), 'niham_csv_').'.csv';

        try {
            file_put_contents($tempPath, implode("\n", [
                'Tag,Nama Aset,Jenis Jasa,EOL Date,Service Status,Warranty Expiry',
                'GAM-01,Boiler,Maintenance,2029-05-01,In Service,2027-01-01',
            ]));

            $peekId = $service->peek($tempPath, 'csv');
            $this->assertSame('Jenis Jasa', $peekId['mapping_proposals']['service_type'] ?? null);
            $this->assertSame('EOL Date', $peekId['mapping_proposals']['eol_date'] ?? null);

            file_put_contents($tempPath, implode("\n", [
                'Tag,Asset Name,Service Type,Akhir Masa Pakai,Service Status,Warranty Expiry',
                'GAM-02,Chiller,Calibration,2030-10-10,In Service,2028-01-01',
            ]));

            $peekEn = $service->peek($tempPath, 'csv');
            $this->assertSame('Service Type', $peekEn['mapping_proposals']['service_type'] ?? null);
            $this->assertSame('Akhir Masa Pakai', $peekEn['mapping_proposals']['eol_date'] ?? null);

            // Conflict test: ONLY ambiguous headers should NOT map to service_type / eol_date
            file_put_contents($tempPath, implode("\n", [
                'Tag,Asset Name,Service Status,Warranty Expiry',
                'GAM-03,Pump,In Service,2028-01-01',
            ]));

            $peekConflict = $service->peek($tempPath, 'csv');
            $this->assertArrayNotHasKey('service_type', $peekConflict['mapping_proposals']);
            $this->assertArrayNotHasKey('eol_date', $peekConflict['mapping_proposals']);
        } finally {
            @unlink($tempPath);
        }
    }

    public function test_smart_importer_pipeline_persists_valid_fields_and_soft_warns_invalid_eol_date(): void
    {
        $this->actingAs($this->user);

        $csvContent = implode("\n", [
            'Tag,Name,Service Type,EOL Date',
            'IMP-001,Generator A,Annual Inspection,2028-09-30',
            'IMP-002,Generator B,Monthly Check,5 tahun',
        ]);

        $relPath = 'temp/import_'.substr(md5('v016test'), 0, 12).'.csv';
        Storage::disk('local')->put($relPath, $csvContent);

        $attemptId = (string) Str::uuid();
        Cache::put('import_state_'.$this->user->id, [
            'temp_file_path' => $relPath,
            'true_header' => ['Tag', 'Name', 'Service Type', 'EOL Date'],
            'header_columns' => [0 => 'Tag', 1 => 'Name', 2 => 'Service Type', 3 => 'EOL Date'],
            'property_id' => $this->property->id,
        ], 600);
        Cache::put('import_progress_'.$this->user->id, [
            'status' => 'processing',
            'percentage' => 0,
            'processed' => 0,
            'total' => 0,
            'error' => '',
            'import_id' => $attemptId,
        ], 600);

        $payload = [
            'mapping' => [
                'tag' => ['columns' => ['Tag'], 'separator' => ' '],
                'name' => ['columns' => ['Name'], 'separator' => ' '],
                'service_type' => ['columns' => ['Service Type'], 'separator' => ' '],
                'eol_date' => ['columns' => ['EOL Date'], 'separator' => ' '],
            ],
            'temp_file_path' => $relPath,
            'selected_sheet' => 0,
        ];

        (new ProcessImportJob($this->user->id, $relPath, $payload, 0, $attemptId))->handle();

        $rows = DB::table('temporary_asset_imports')
            ->where('user_id', $this->user->id)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $rows);

        // Assign category so validity reflects only required fields (not coercion notes)
        DB::table('temporary_asset_imports')
            ->where('user_id', $this->user->id)
            ->update(['category_id' => $this->category->id, 'is_invalid' => false]);

        $row1 = DB::table('temporary_asset_imports')->find($rows[0]->id);
        $row2 = DB::table('temporary_asset_imports')->find($rows[1]->id);

        $this->assertSame('Annual Inspection', $row1->service_type);
        $this->assertSame('2028-09-30', $row1->eol_date);
        $this->assertNull($row1->_coercion_notes);

        $this->assertSame('Monthly Check', $row2->service_type);
        $this->assertSame('5 tahun', $row2->eol_date);
        $this->assertFalse((bool) $row2->is_invalid);
        $notes = json_decode((string) $row2->_coercion_notes, true);
        $this->assertSame('5 tahun', $notes['eol_date'] ?? null);

        // Review page renders the EOL coercion note (NOT the purchase_cost note)
        $this->get(route('assets.import-review'))
            ->assertOk()
            ->assertSee(__('assets.coercion_note_eol_date', ['value' => '5 tahun']))
            ->assertDontSee(__('assets.coercion_note_cost', ['value' => '5 tahun']));

        // storeBatch persists valid EOL date and nulls unparseable one
        $this->postJson(route('assets.import-store-batch'), ['offset' => 0, 'limit' => 500])
            ->assertOk()
            ->assertJsonPath('is_completed', true);

        $asset1 = Asset::withoutGlobalScopes()->where('tag', 'IMP-001')->firstOrFail();
        $asset2 = Asset::withoutGlobalScopes()->where('tag', 'IMP-002')->firstOrFail();

        $this->assertSame('Annual Inspection', $asset1->service_type);
        $this->assertSame('2028-09-30', $asset1->eol_date?->toDateString());
        $this->assertSame('Monthly Check', $asset2->service_type);
        $this->assertNull($asset2->eol_date);
    }

    public function test_single_and_bulk_review_edits_recalculate_eol_date_coercion_notes(): void
    {
        $this->actingAs($this->user);

        $id1 = DB::table('temporary_asset_imports')->insertGetId([
            'user_id' => $this->user->id,
            'property_id' => $this->property->id,
            'tag' => 'REV-1',
            'name' => 'Unit 1',
            'category_id' => $this->category->id,
            'eol_date' => 'bad-date',
            '_coercion_notes' => json_encode(['eol_date' => 'bad-date']),
            'is_invalid' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $id2 = DB::table('temporary_asset_imports')->insertGetId([
            'user_id' => $this->user->id,
            'property_id' => $this->property->id,
            'tag' => 'REV-2',
            'name' => 'Unit 2',
            'category_id' => $this->category->id,
            'eol_date' => '',
            '_coercion_notes' => null,
            'is_invalid' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Single edit fixes bad eol_date → coercion note clears
        $this->postJson(route('assets.import.update-row'), [
            'row_id' => $id1,
            'field_name' => 'eol_date',
            'new_value' => '2029-04-01',
        ])->assertOk();
        $this->assertNull(DB::table('temporary_asset_imports')->where('id', $id1)->value('_coercion_notes'));

        // Bulk edit sets invalid eol_date → coercion note recorded on both
        $this->postJson(route('assets.import.bulk-update-rows'), [
            'row_ids' => [$id1, $id2],
            'field_name' => 'eol_date',
            'new_value' => 'bukan-tanggal',
        ])->assertOk();

        foreach ([$id1, $id2] as $id) {
            $decoded = json_decode((string) DB::table('temporary_asset_imports')->where('id', $id)->value('_coercion_notes'), true);
            $this->assertSame('bukan-tanggal', $decoded['eol_date'] ?? null);
        }

        // Bulk edit fixes eol_date → coercion notes cleared on both
        $this->postJson(route('assets.import.bulk-update-rows'), [
            'row_ids' => [$id1, $id2],
            'field_name' => 'eol_date',
            'new_value' => '2030-01-15',
        ])->assertOk();

        $this->assertNull(DB::table('temporary_asset_imports')->where('id', $id1)->value('_coercion_notes'));
        $this->assertNull(DB::table('temporary_asset_imports')->where('id', $id2)->value('_coercion_notes'));
    }

    public function test_bulk_manual_store_persists_location_service_type_and_eol_date_and_nulls_blanks(): void
    {
        $this->actingAs($this->user);

        $this->post(route('assets.bulk-manual.store'), [
            '_form_id' => (string) Str::uuid(),
            'assets' => [
                [
                    'tag' => 'BM-001',
                    'name' => 'Chiller A',
                    'category_id' => $this->category->id,
                    'department_id' => $this->department->id,
                    'location' => 'Rooftop',
                    'service_type' => 'HVAC Service',
                    'status' => 'in_service',
                    'eol_date' => '2031-03-22',
                ],
                [
                    'tag' => 'BM-002',
                    'name' => 'Chiller B',
                    'category_id' => $this->category->id,
                    'department_id' => $this->department->id,
                    'location' => '   ',
                    'service_type' => '',
                    'status' => 'in_service',
                    'eol_date' => '',
                ],
            ],
        ])->assertRedirect(route('assets.index'));

        $a1 = Asset::withoutGlobalScopes()->where('tag', 'BM-001')->firstOrFail();
        $a2 = Asset::withoutGlobalScopes()->where('tag', 'BM-002')->firstOrFail();

        $this->assertSame('Rooftop', $a1->location);
        $this->assertSame('HVAC Service', $a1->service_type);
        $this->assertSame('2031-03-22', $a1->eol_date?->toDateString());

        $this->assertNull($a2->location);
        $this->assertNull($a2->service_type);
        $this->assertNull($a2->eol_date);
    }
}
