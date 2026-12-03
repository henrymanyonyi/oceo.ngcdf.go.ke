<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Memo references (3 December 2026), additive only.
 *
 *  - `activities.own_reference`: the officer asked to raise a memo typed their own memo number (kept in
 *    `source_reference`) instead of leaving it to the system; such a memo is not given a system number.
 *  - The system format is now NG-CDF BOARD/{unit}/{fy}/{seq}, e.g. NG-CDF BOARD/ICT/2026-27/001. A Settings value
 *    still on the previous default is moved to the new one; a format the System Administrator customised is left
 *    alone. References already issued never change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->boolean('own_reference')->default(false)->after('memo_numbered_at');
        });

        DB::table('app_settings')->where('key', 'memo_reference_format')->where('value', 'NG-CDF BOARD/{unit}/{seq}/{fy}')
            ->update(['value' => 'NG-CDF BOARD/{unit}/{fy}/{seq}']);
    }

    public function down(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->dropColumn('own_reference');
        });
    }
};
