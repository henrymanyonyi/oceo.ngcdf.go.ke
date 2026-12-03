<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `rate_source` was created as string(10), which fits `dsa` and `custom` but not `international` (13 characters):
 * MySQL refused the save (SQLSTATE 22001). Widening a column loses nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_participants', function (Blueprint $table) {
            $table->string('rate_source', 20)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Left as is: narrowing would truncate or refuse stored international rates.
    }
};
