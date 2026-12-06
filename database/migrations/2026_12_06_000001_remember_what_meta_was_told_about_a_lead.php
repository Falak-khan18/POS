<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What Meta has been told about a lead's outcome (see leads:report-meta).
 *
 * `meta_reported_stage` is the last stage Meta accepted for the lead, so a
 * lead moved from Won to Closed is reported again and one left alone is not.
 * `meta_report_error` is Meta's answer when it refused, shown to leads.all.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('meta_reported_stage', 30)->nullable();
            $table->timestamp('meta_reported_at')->nullable();
            $table->string('meta_report_error', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn(['meta_reported_stage', 'meta_reported_at', 'meta_report_error']);
        });
    }
};
