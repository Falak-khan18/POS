<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per person per day: how many leads they moved to Contacted that day
 * (on the institute's clock), and on average how long each had waited since
 * reaching their list. Kept up to date as leads are contacted, and settled by
 * leads:record-contact-times (see App\Services\LeadContactTimes).
 *
 * Fill the days before this table existed with
 * `php artisan leads:record-contact-times --days=30`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lead_contact_averages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('date');
            $table->unsignedInteger('leads');
            $table->unsignedBigInteger('total_seconds');
            $table->unsignedInteger('average_seconds');
            $table->timestamps();

            $table->unique(['user_id', 'date']);
            $table->index('date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_contact_averages');
    }
};
