<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A wrong attachment can be removed before the memo is submitted (4 Dec 2026). Nothing is permanently deleted:
 * the row is soft-deleted and the encrypted file stays in storage.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_documents', function (Blueprint $table) {
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        // Left as is: dropping the column would bring removed attachments back.
    }
};
