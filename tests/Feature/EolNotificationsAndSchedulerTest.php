<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Category;
use App\Models\Department;
use App\Models\Property;
use App\Models\Role;
use App\Models\User;
use App\Notifications\AssetEolReminderNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class EolNotificationsAndSchedulerTest extends TestCase
{
    use RefreshDatabase;

    private Property $propertyA;
    private Property $propertyB;
    private Department $execDeptA;
    private Department $deptA1;
    private Department $deptA2;
    private Department $deptB;
    private Category $catA;
    private Category $catB;
    private Role $adminRoleA;
    private Role $staffRoleA;
    private Role $noAccessRoleA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->propertyA = Property::factory()->create(['name' => 'Alpha', 'code' => 'ALP']);
        $this->propertyB = Property::factory()->create(['name' => 'Beta', 'code' => 'BET']);

        $this->adminRoleA = Role::factory()->create([
            'property_id' => $this->propertyA->id,
            'name' => 'admin',
            'perm_assets' => 'full access',
        ]);
        $this->staffRoleA = Role::factory()->create([
            'property_id' => $this->propertyA->id,
            'name' => 'staff',
            'perm_assets' => 'view only',
        ]);
        $this->noAccessRoleA = Role::factory()->create([
            'property_id' => $this->propertyA->id,
            'name' => 'restricted',
            'perm_assets' => 'no access',
        ]);

        $this->execDeptA = Department::factory()->create([
            'property_id' => $this->propertyA->id,
            'name' => 'Executive A',
            'code' => 'EXA',
            'is_executive_oversight' => true,
        ]);
        $this->deptA1 = Department::factory()->create([
            'property_id' => $this->propertyA->id,
            'name' => 'IT A',
            'code' => 'ITA',
            'is_executive_oversight' => false,
        ]);
        $this->deptA2 = Department::factory()->create([
            'property_id' => $this->propertyA->id,
            'name' => 'FO A',
            'code' => 'FOA',
            'is_executive_oversight' => false,
        ]);
        $this->deptB = Department::factory()->create([
            'property_id' => $this->propertyB->id,
            'name' => 'IT B',
            'code' => 'ITB',
            'is_executive_oversight' => false,
        ]);

        $this->catA = Category::factory()->create(['property_id' => $this->propertyA->id, 'name' => 'Cat A', 'code' => 'CA']);
        $this->catB = Category::factory()->create(['property_id' => $this->propertyB->id, 'name' => 'Cat B', 'code' => 'CB']);
    }

    private function makeAsset(Property $property, Department $dept, Category $cat, array $overrides = []): Asset
    {
        return Asset::create(array_merge([
            'tag' => $property->code.'-'.fake()->unique()->numerify('###'),
            'name' => 'Test Asset '.fake()->unique()->numerify('###'),
            'category_id' => $cat->id,
            'department_id' => $dept->id,
            'property_id' => $property->id,
            'status' => 'in_service',
            'eol_date' => today()->addDays(5)->toDateString(),
        ], $overrides));
    }

    public function test_update_notifications_enforces_scope_prerequisite_rbac_and_day_bounds(): void
    {
        $staff = User::factory()->create([
            'property_id' => $this->propertyA->id,
            'role_id' => $this->staffRoleA->id,
            'department_id' => $this->deptA1->id,
        ]);

        // Both scopes off forces notify_email & notify_eol to false
        $this->actingAs($staff)
            ->patch(route('profile.update.notifications'), [
                'notify_department' => '0',
                'notify_all_properties' => '0',
                'notify_email' => '1',
                'notify_eol' => '1',
                'eol_reminder_days' => '14',
            ])->assertRedirect();

        $staff->refresh();
        $this->assertFalse($staff->notify_department);
        $this->assertFalse($staff->notify_all_properties);
        $this->assertFalse($staff->notify_email);
        $this->assertFalse($staff->notify_eol);

        // Regular staff cannot elevate notify_all_properties via crafted payload
        $this->actingAs($staff)
            ->patch(route('profile.update.notifications'), [
                'notify_department' => '0',
                'notify_all_properties' => '1',
                'notify_eol' => '1',
            ])->assertRedirect();

        $staff->refresh();
        $this->assertFalse($staff->notify_all_properties);
        $this->assertFalse($staff->notify_eol);

        // Validation bounds for eol_reminder_days
        $this->actingAs($staff)
            ->patch(route('profile.update.notifications'), [
                'notify_department' => '1',
                'notify_eol' => '1',
                'eol_reminder_days' => 0,
            ])->assertSessionHasErrors('eol_reminder_days');

        $this->actingAs($staff)
            ->patch(route('profile.update.notifications'), [
                'notify_department' => '1',
                'notify_eol' => '1',
                'eol_reminder_days' => 366,
            ])->assertSessionHasErrors('eol_reminder_days');

        // Executive / Admin can save all properties + EOL days
        $admin = User::factory()->create([
            'property_id' => $this->propertyA->id,
            'role_id' => $this->adminRoleA->id,
            'department_id' => $this->execDeptA->id,
        ]);

        $this->actingAs($admin)
            ->patch(route('profile.update.notifications'), [
                'notify_all_properties' => '1',
                'notify_department' => '0',
                'notify_eol' => '1',
                'eol_reminder_days' => 14,
            ])->assertRedirect();

        $admin->refresh();
        $this->assertTrue($admin->notify_all_properties);
        $this->assertTrue($admin->notify_eol);
        $this->assertSame(14, $admin->eol_reminder_days);
    }

    public function test_eol_command_sends_single_asset_notification_with_uuid_url(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'property_id' => $this->propertyA->id,
            'role_id' => $this->staffRoleA->id,
            'department_id' => $this->deptA1->id,
            'notify_department' => true,
            'notify_all_properties' => false,
            'notify_eol' => true,
            'eol_reminder_days' => 30,
        ]);
        $asset = $this->makeAsset($this->propertyA, $this->deptA1, $this->catA, [
            'tag' => 'SINGLE-1',
            'eol_date' => today()->addDays(7)->toDateString(),
        ]);

        $this->artisan('app:send-eol-reminders')->assertExitCode(0);

        Notification::assertSentTo($user, AssetEolReminderNotification::class, function (AssetEolReminderNotification $n) use ($user, $asset) {
            $data = $n->toArray($user);

            return $data['count'] === 1
                && $data['asset_uuids'] === [$asset->uuid]
                && $data['url'] === route('assets.show', $asset->uuid);
        });
    }

    public function test_eol_command_sends_single_summary_notification_for_multiple_assets(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'property_id' => $this->propertyA->id,
            'role_id' => $this->staffRoleA->id,
            'department_id' => $this->deptA1->id,
            'notify_department' => true,
            'notify_all_properties' => false,
            'notify_eol' => true,
            'eol_reminder_days' => 20,
        ]);

        for ($i = 1; $i <= 4; $i++) {
            $this->makeAsset($this->propertyA, $this->deptA1, $this->catA, [
                'tag' => "SUM-{$i}",
                'eol_date' => today()->addDays($i)->toDateString(),
            ]);
        }

        $this->artisan('app:send-eol-reminders')->assertExitCode(0);

        Notification::assertSentToTimes($user, AssetEolReminderNotification::class, 1);
        Notification::assertSentTo($user, AssetEolReminderNotification::class, function (AssetEolReminderNotification $n) use ($user) {
            $data = $n->toArray($user);

            return $data['count'] === 4
                && $data['url'] === route('assets.index', ['eol_status' => 'upcoming', 'eol_days' => 20]);
        });
    }

    public function test_eol_command_date_boundaries_and_excludes_overdue_disposed_and_soft_deleted(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'property_id' => $this->propertyA->id,
            'role_id' => $this->staffRoleA->id,
            'department_id' => $this->deptA1->id,
            'notify_department' => true,
            'notify_all_properties' => false,
            'notify_eol' => true,
            'eol_reminder_days' => 10,
        ]);

        $todayAsset = $this->makeAsset($this->propertyA, $this->deptA1, $this->catA, ['eol_date' => today()->toDateString()]);
        $edgeAsset = $this->makeAsset($this->propertyA, $this->deptA1, $this->catA, ['eol_date' => today()->addDays(10)->toDateString()]);
        $this->makeAsset($this->propertyA, $this->deptA1, $this->catA, ['eol_date' => today()->subDay()->toDateString()]); // overdue
        $this->makeAsset($this->propertyA, $this->deptA1, $this->catA, ['eol_date' => today()->addDays(11)->toDateString()]); // beyond window
        $this->makeAsset($this->propertyA, $this->deptA1, $this->catA, ['eol_date' => today()->addDays(3)->toDateString(), 'status' => 'disposed']);
        $softDeleted = $this->makeAsset($this->propertyA, $this->deptA1, $this->catA, ['eol_date' => today()->addDays(2)->toDateString()]);
        $softDeleted->delete();

        $this->artisan('app:send-eol-reminders')->assertExitCode(0);

        Notification::assertSentTo($user, AssetEolReminderNotification::class, function (AssetEolReminderNotification $n) use ($todayAsset, $edgeAsset) {
            $uuids = array_column($n->assets, 'uuid');
            sort($uuids);
            $expected = [$todayAsset->uuid, $edgeAsset->uuid];
            sort($expected);

            $todayEntry = collect($n->assets)->firstWhere('uuid', $todayAsset->uuid);

            return $uuids === $expected && $todayEntry['days_remaining'] === 0;
        });
    }

    public function test_eol_command_enforces_strict_toggle_scoping_and_asset_view_permission(): void
    {
        Notification::fake();

        $assetA1 = $this->makeAsset($this->propertyA, $this->deptA1, $this->catA, ['tag' => 'SC-A1']);
        $assetA2 = $this->makeAsset($this->propertyA, $this->deptA2, $this->catA, ['tag' => 'SC-A2']);
        $assetB = $this->makeAsset($this->propertyB, $this->deptB, $this->catB, ['tag' => 'SC-B']);

        // Admin with ONLY notify_department=true → ONLY deptA1
        $adminDeptOnly = User::factory()->create([
            'property_id' => $this->propertyA->id,
            'role_id' => $this->adminRoleA->id,
            'department_id' => $this->deptA1->id,
            'notify_department' => true,
            'notify_all_properties' => false,
            'notify_eol' => true,
            'eol_reminder_days' => 30,
        ]);

        // Executive Oversight with ONLY notify_department=true → ONLY deptA1
        $execDeptOnly = User::factory()->create([
            'property_id' => $this->propertyA->id,
            'role_id' => $this->staffRoleA->id,
            'department_id' => $this->execDeptA->id,
            'notify_department' => true,
            'notify_all_properties' => false,
            'notify_eol' => true,
            'eol_reminder_days' => 30,
        ]);
        $assetExec = $this->makeAsset($this->propertyA, $this->execDeptA, $this->catA, ['tag' => 'SC-EXE']);

        // Admin with notify_all_properties=true → ALL departments in property A (NOT property B)
        $adminAllProp = User::factory()->create([
            'property_id' => $this->propertyA->id,
            'role_id' => $this->adminRoleA->id,
            'department_id' => $this->deptA1->id,
            'notify_department' => false,
            'notify_all_properties' => true,
            'notify_eol' => true,
            'eol_reminder_days' => 30,
        ]);

        // Super Admin with notify_all_properties=true → ALL properties
        $superAdmin = User::factory()->create([
            'is_super_admin' => true,
            'property_id' => null,
            'role_id' => null,
            'department_id' => null,
            'notify_department' => false,
            'notify_all_properties' => true,
            'notify_eol' => true,
            'eol_reminder_days' => 30,
        ]);

        // No-access user → NOTHING
        $noAccessUser = User::factory()->create([
            'property_id' => $this->propertyA->id,
            'role_id' => $this->noAccessRoleA->id,
            'department_id' => $this->deptA1->id,
            'notify_department' => true,
            'notify_all_properties' => false,
            'notify_eol' => true,
            'eol_reminder_days' => 30,
        ]);

        $this->artisan('app:send-eol-reminders')->assertExitCode(0);

        Notification::assertSentTo($adminDeptOnly, AssetEolReminderNotification::class, fn ($n) => array_column($n->assets, 'uuid') === [$assetA1->uuid]);
        Notification::assertSentTo($execDeptOnly, AssetEolReminderNotification::class, fn ($n) => array_column($n->assets, 'uuid') === [$assetExec->uuid]);
        Notification::assertSentTo($adminAllProp, AssetEolReminderNotification::class, function ($n) use ($assetA1, $assetA2, $assetExec, $assetB) {
            $uuids = array_column($n->assets, 'uuid');

            return in_array($assetA1->uuid, $uuids, true)
                && in_array($assetA2->uuid, $uuids, true)
                && in_array($assetExec->uuid, $uuids, true)
                && ! in_array($assetB->uuid, $uuids, true);
        });
        Notification::assertSentTo($superAdmin, AssetEolReminderNotification::class, fn ($n) => count($n->assets) === 4);
        Notification::assertNotSentTo($noAccessUser, AssetEolReminderNotification::class);
    }

    public function test_eol_command_deduplication_survives_clear_all_and_resets_when_eol_date_changes(): void
    {
        Mail::fake();

        $user = User::factory()->create([
            'property_id' => $this->propertyA->id,
            'role_id' => $this->staffRoleA->id,
            'department_id' => $this->deptA1->id,
            'notify_department' => true,
            'notify_all_properties' => false,
            'notify_eol' => true,
            'eol_reminder_days' => 30,
        ]);
        $asset = $this->makeAsset($this->propertyA, $this->deptA1, $this->catA, [
            'eol_date' => today()->addDays(5)->toDateString(),
        ]);

        $user->notifications()->delete(); // Clear fixture AssetChangedNotification from AssetObserver
        // Run 1 → 1 DB notification + 1 log row
        $this->artisan('app:send-eol-reminders')->assertExitCode(0);
        $this->assertSame(1, $user->notifications()->where('type', AssetEolReminderNotification::class)->count());
        $this->assertSame(1, DB::table('asset_eol_notification_logs')->count());

        // Simulate user pressing Clear All, then Run 2 → still 0 new notifications
        $user->notifications()->delete();
        $this->artisan('app:send-eol-reminders')->assertExitCode(0);
        $this->assertSame(0, $user->notifications()->where('type', AssetEolReminderNotification::class)->count());

        // Change asset EOL date to a new upcoming date → Run 3 sends again
        $asset->update(['eol_date' => today()->addDays(12)->toDateString()]);
        $this->artisan('app:send-eol-reminders')->assertExitCode(0);
        $this->assertSame(1, $user->notifications()->where('type', AssetEolReminderNotification::class)->count());
        $this->assertSame(2, DB::table('asset_eol_notification_logs')->count());
    }

    public function test_eol_notification_via_channel_respects_email_frequency(): void
    {
        $payload = [[
            'uuid' => '00000000-0000-0000-0000-000000000001',
            'tag' => 'T-1',
            'name' => 'Laptop',
            'eol_date' => today()->addDays(5)->toDateString(),
            'days_remaining' => 5,
            'location' => null,
            'department_name' => null,
            'property_name' => null,
        ]];
        $notification = new AssetEolReminderNotification($payload, 30);

        $immediate = User::factory()->make(['notify_department' => true, 'notify_email' => true, 'email_frequency' => 'immediate']);
        $daily = User::factory()->make(['notify_department' => true, 'notify_email' => true, 'email_frequency' => 'daily']);
        $emailOff = User::factory()->make(['notify_department' => true, 'notify_email' => false, 'email_frequency' => 'immediate']);

        $this->assertSame(['database', 'mail'], $notification->via($immediate));
        $this->assertSame(['database'], $notification->via($daily));
        $this->assertSame(['database'], $notification->via($emailOff));
    }

    public function test_eol_command_dry_run_sends_nothing_and_writes_no_logs(): void
    {
        User::factory()->create([
            'property_id' => $this->propertyA->id,
            'role_id' => $this->staffRoleA->id,
            'department_id' => $this->deptA1->id,
            'notify_department' => true,
            'notify_all_properties' => false,
            'notify_eol' => true,
            'eol_reminder_days' => 30,
        ]);
        $this->makeAsset($this->propertyA, $this->deptA1, $this->catA, [
            'eol_date' => today()->addDays(5)->toDateString(),
        ]);

        // Fake AFTER fixture creation so AssetObserver's creation notice doesn't pollute the assertion
        Notification::fake();

        $this->artisan('app:send-eol-reminders', ['--dry-run' => true])->assertExitCode(0);

        Notification::assertNothingSent();
        $this->assertSame(0, DB::table('asset_eol_notification_logs')->count());
    }
}
