<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assets', function (Blueprint $table) {
            $table->string('service_type', 255)->nullable()->after('location');
            $table->date('eol_date')->nullable()->after('warranty_date');

            $table->index(['property_id', 'service_type']);
            $table->index(['property_id', 'eol_date']);
        });
    }

    public function down(): void
    {
        Schema::table('assets', function (Blueprint $table) {
            $table->dropIndex(['property_id', 'service_type']);
            $table->dropIndex(['property_id', 'eol_date']);
            $table->dropColumn(['service_type', 'eol_date']);
        });
    }
};
