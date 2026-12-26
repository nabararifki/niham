<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('notify_eol')->default(false)->after('email_frequency');
            $table->unsignedSmallInteger('eol_reminder_days')->default(30)->after('notify_eol');
        });

        Schema::create('asset_eol_notification_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asset_id')->constrained('assets')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('eol_date');
            $table->unsignedSmallInteger('reminder_days');
            $table->timestamp('notified_at');

            $table->unique(['asset_id', 'user_id', 'eol_date'], 'asset_eol_notif_unique');
            $table->index(['user_id', 'notified_at'], 'asset_eol_notif_user_time_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_eol_notification_logs');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['notify_eol', 'eol_reminder_days']);
        });
    }
};
