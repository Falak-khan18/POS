<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Leads go only to people on shift.
 *
 * Each person has shift hours (institute clock, "HH:MM") and the days of the
 * week they work (ISO numbers, 1 Monday to 7 Sunday, as a string such as
 * "123456"). A shift that ends before it starts runs past midnight; one that
 * ends when it starts lasts all day.
 *
 * A lead that arrives while nobody is on shift waits, unassigned, with
 * queued_at set, and is handed out as soon as somebody comes on shift (see
 * leads:assign-queued). Its wait before contact is counted from then, not from
 * the middle of the night.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('shift_start', 5)->default('10:00');
            $table->string('shift_end', 5)->default('20:00');
            $table->string('shift_days', 7)->default('1234567');
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->timestamp('queued_at')->nullable()->after('assigned_at');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn('queued_at');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['shift_start', 'shift_end', 'shift_days']);
        });
    }
};
