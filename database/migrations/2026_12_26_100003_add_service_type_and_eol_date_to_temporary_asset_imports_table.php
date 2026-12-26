<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('temporary_asset_imports', function (Blueprint $table) {
            $table->string('service_type', 255)->nullable()->default('')->after('location');
            $table->string('eol_date', 32)->nullable()->default('')->after('purchase_date');
        });
    }

    public function down(): void
    {
        Schema::table('temporary_asset_imports', function (Blueprint $table) {
            $table->dropColumn(['service_type', 'eol_date']);
        });
    }
};
