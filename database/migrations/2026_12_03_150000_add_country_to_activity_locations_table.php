<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * International venues (3 December 2026), additive only: `activity_locations.country`, typed by the user. A location
 * with a country has no region, county or constituency. Every existing location is a Kenyan one and is unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_locations', function (Blueprint $table) {
            $table->string('country', 100)->nullable()->after('constituency_id');
        });
    }

    public function down(): void
    {
        Schema::table('activity_locations', function (Blueprint $table) {
            $table->dropColumn('country');
        });
    }
};
