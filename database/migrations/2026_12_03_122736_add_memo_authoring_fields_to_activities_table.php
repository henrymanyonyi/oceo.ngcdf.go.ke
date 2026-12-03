<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Memo authoring (3 December 2026), additive only. Nothing already captured is changed or dropped:
 *
 *  - `target_audience` (the memo's Participants section) is widened from VARCHAR(255) to TEXT so it can hold
 *    formatted text like the other sections. Widening never loses data.
 *  - `preparation_capacity`: whether an officer prepared the memo on behalf of the Head of Department or for
 *    their own activity (App\Enums\PreparationCapacity); null on every older memo.
 *  - `memo_from` and `memo_prepared_by`: the FROM line and the PREPARED BY name an officer typed; null keeps
 *    the values the memo has always derived.
 *  - `officer_signs`: the officer signed as the preparer in their own name (true), or left it for the Head of
 *    Department to sign (false); null on older memos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->text('target_audience')->nullable()->change();
            $table->string('preparation_capacity', 20)->nullable()->after('prepared_by_staff_id');
            $table->string('memo_from')->nullable()->after('preparation_capacity');
            $table->string('memo_prepared_by')->nullable()->after('memo_from');
            $table->boolean('officer_signs')->nullable()->after('memo_prepared_by');
        });
    }

    public function down(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->dropColumn(['preparation_capacity', 'memo_from', 'memo_prepared_by', 'officer_signs']);
            // target_audience stays TEXT: narrowing it back could cut text off.
        });
    }
};
