<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When a lead was put on the list of the person it is assigned to. Set again
 * every time it is handed to somebody else (see Lead::booted()).
 *
 * Leads already assigned are given the time they arrived: most were assigned
 * the moment they came in, and nothing better is known for the rest.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->timestamp('assigned_at')->nullable()->after('assigned_to');
        });

        DB::table('leads')->whereNotNull('assigned_to')->update(['assigned_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn('assigned_at');
        });
    }
};
