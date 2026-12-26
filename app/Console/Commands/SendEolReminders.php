<?php

namespace App\Console\Commands;

use App\Models\Asset;
use App\Models\Scopes\PropertyScope;
use App\Models\User;
use App\Notifications\AssetEolReminderNotification;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SendEolReminders extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:send-eol-reminders {--dry-run : Report candidate users and assets without logging or sending notifications}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Send hybrid per-user EOL reminder notifications for upcoming (non-overdue) active assets.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $today = Carbon::today(config('app.timezone'));
        $startDate = $today->toDateString();

        $users = User::with(['role', 'department'])
            ->where('notify_eol', true)
            ->where(function ($q): void {
                $q->where('notify_department', true)
                    ->orWhere('notify_all_properties', true);
            })
            ->orderBy('id')
            ->get();

        if ($users->isEmpty()) {
            $this->info($dryRun
                ? '[DRY-RUN] No users opted in to EOL reminders with an active scope.'
                : 'No users opted in to EOL reminders with an active scope.');

            return self::SUCCESS;
        }

        $usersNotified = 0;
        $assetsReported = 0;

        foreach ($users as $user) {
            if (! $user->isSuperAdmin() && ! $user->hasPermission('perm_assets', 'view')) {
                continue;
            }

            $days = max(1, min(365, (int) ($user->eol_reminder_days ?? 30)));
            $endDate = $today->copy()->addDays($days)->toDateString();

            $query = Asset::withoutGlobalScope(PropertyScope::class)
                ->with(['department:id,name', 'property:id,name'])
                ->where('status', '!=', 'disposed')
                ->whereNotNull('eol_date')
                ->whereDate('eol_date', '>=', $startDate)
                ->whereDate('eol_date', '<=', $endDate);

            // Strict toggle-based scope (independent of Executive Oversight/Admin status when only department is enabled)
            if ($user->notify_all_properties) {
                if ($user->isSuperAdmin()) {
                    // Super Admin sees all properties
                } elseif ($user->isRole('admin') || $user->hasExecutiveOversight()) {
                    if ($user->property_id === null) {
                        continue;
                    }
                    $query->where('property_id', $user->property_id);
                } else {
                    // Regular staff fallback: strictly own property & department
                    if ($user->property_id === null || $user->department_id === null) {
                        continue;
                    }
                    $query->where('property_id', $user->property_id)
                        ->where('department_id', $user->department_id);
                }
            } else {
                // Only notify_department is enabled — applies to ALL roles including Admin & Executive Oversight
                if ($user->department_id === null) {
                    continue;
                }
                if (! $user->isSuperAdmin() && $user->property_id === null) {
                    continue;
                }

                $query->where('department_id', $user->department_id);
                if ($user->property_id !== null) {
                    $query->where('property_id', $user->property_id);
                }
            }

            $candidates = $query
                ->orderBy('eol_date')
                ->orderBy('name')
                ->get();

            if ($candidates->isEmpty()) {
                continue;
            }

            $payloadItems = [];
            $claimedEntries = [];
            $now = now();

            foreach ($candidates as $asset) {
                $eolDateStr = $asset->eol_date->toDateString();

                if ($dryRun) {
                    $alreadySent = DB::table('asset_eol_notification_logs')
                        ->where('asset_id', $asset->id)
                        ->where('user_id', $user->id)
                        ->whereDate('eol_date', $eolDateStr)
                        ->exists();

                    if ($alreadySent) {
                        continue;
                    }
                } else {
                    $inserted = DB::table('asset_eol_notification_logs')->insertOrIgnore([
                        'asset_id' => $asset->id,
                        'user_id' => $user->id,
                        'eol_date' => $eolDateStr,
                        'reminder_days' => $days,
                        'notified_at' => $now,
                    ]);

                    if ($inserted !== 1) {
                        continue;
                    }

                    $claimedEntries[] = [
                        'asset_id' => $asset->id,
                        'eol_date' => $eolDateStr,
                    ];
                }

                $daysRemaining = (int) $today->diffInDays(Carbon::parse($eolDateStr)->startOfDay(), false);

                $payloadItems[] = [
                    'uuid' => (string) $asset->uuid,
                    'tag' => (string) $asset->tag,
                    'name' => (string) $asset->name,
                    'eol_date' => $eolDateStr,
                    'days_remaining' => max(0, $daysRemaining),
                    'location' => $asset->location,
                    'department_name' => $asset->department?->name,
                    'property_name' => $asset->property?->name,
                ];
            }

            if (empty($payloadItems)) {
                continue;
            }

            $count = count($payloadItems);

            if ($dryRun) {
                $mode = $count === 1 ? 'single' : 'summary';
                $this->line("[DRY-RUN] User #{$user->id} ({$user->email}): {$count} upcoming asset(s) within {$days} day(s) [{$mode}].");
                $usersNotified++;
                $assetsReported += $count;

                continue;
            }

            try {
                $user->notify(new AssetEolReminderNotification($payloadItems, $days));
                $usersNotified++;
                $assetsReported += $count;
                $this->info("Sent EOL reminder to {$user->email} ({$count} asset(s), window {$days} day(s)).");
            } catch (\Throwable $e) {
                foreach ($claimedEntries as $entry) {
                    DB::table('asset_eol_notification_logs')
                        ->where('asset_id', $entry['asset_id'])
                        ->where('user_id', $user->id)
                        ->whereDate('eol_date', $entry['eol_date'])
                        ->delete();
                }

                Log::error('Failed to send EOL reminder notification.', [
                    'user_id' => $user->id,
                    'email' => $user->email,
                    'asset_count' => $count,
                    'error' => $e->getMessage(),
                ]);

                $this->error("Failed to notify {$user->email}: {$e->getMessage()} (dedup logs rolled back).");
            }
        }

        $prefix = $dryRun ? '[DRY-RUN] ' : '';
        $this->info("{$prefix}EOL reminder scan completed: {$usersNotified} user(s), {$assetsReported} asset(s).");

        return self::SUCCESS;
    }
}
