<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * International rates (4 December 2026), additive only. A participant paid in a foreign currency (staff, a group by
 * number or an external participant) carries the rate as agreed and what it comes to in Kenya shillings:
 *
 *  - `rate_source` gains the value `international` (the column is a plain string, so nothing changes for the
 *    existing `dsa` and `custom` values, or for the NULL of an officer on the local DSA scale);
 *  - `rate_currency`: ISO code, e.g. USD;
 *  - `rate_foreign_amount`: the rate in that currency, per night, per day or once (`rate_unit`);
 *  - `rate_exchange`: the Kenya shillings one unit of that currency was taken at (the converted local rate divided
 *    by the foreign rate), kept so the memo can show how the figure was reached;
 *  - `rate_amount` (existing) holds the same rate converted to Kenya shillings, so everything that already pays a
 *    custom rate (the computed line, the memo, the budget) works from one figure.
 * Every existing row is unchanged and stays local.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_participants', function (Blueprint $table) {
            $table->string('rate_currency', 3)->nullable()->after('rate_amount');
            $table->decimal('rate_foreign_amount', 15, 2)->nullable()->after('rate_currency');
            $table->decimal('rate_exchange', 14, 6)->nullable()->after('rate_foreign_amount');
        });
    }

    public function down(): void
    {
        Schema::table('activity_participants', function (Blueprint $table) {
            $table->dropColumn(['rate_currency', 'rate_foreign_amount', 'rate_exchange']);
        });
    }
};
