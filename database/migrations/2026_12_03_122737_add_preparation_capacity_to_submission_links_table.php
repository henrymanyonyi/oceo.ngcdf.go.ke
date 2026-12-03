<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * submission_links.preparation_capacity (3 December 2026), additive only: what the Head of Department said
 * when asking the officer, "on behalf of the Head" or "for the officer's own activity"
 * (App\Enums\PreparationCapacity). Null on every older link, which behaves as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('submission_links', function (Blueprint $table) {
            $table->string('preparation_capacity', 20)->nullable()->after('instructions');
        });
    }

    public function down(): void
    {
        Schema::table('submission_links', function (Blueprint $table) {
            $table->dropColumn('preparation_capacity');
        });
    }
};
