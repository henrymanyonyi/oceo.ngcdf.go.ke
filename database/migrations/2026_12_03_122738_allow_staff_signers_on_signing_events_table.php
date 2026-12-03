<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * signing_events (3 December 2026), additive only: an officer who prepares a memo through a delegated link
 * has no account, so their signing is recorded against the staff record (`staff_id`) after a code sent to
 * their staff-list email or mobile, with `user_id` empty. Every existing record keeps its user.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('signing_events', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->change();
            $table->foreignId('staff_id')->nullable()->after('user_id')->constrained('staff')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('signing_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('staff_id');
            // user_id stays nullable: records signed by an officer without an account would otherwise be lost.
        });
    }
};
