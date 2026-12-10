<?php

use App\Services\LeadContactTimes;
use App\Support\Clock;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Work out every past day's average time to contact again, now that a wait
 * counts only from the start of the contacter's shift (Lead::waitSeconds()).
 *
 * Until now a lead that came in at night counted every hour until morning
 * against whoever it went to. The shift hours used are each person's current
 * ones (10:00 to 20:00 unless changed), since nothing older was recorded.
 *
 * Nothing to undo: the old figures were computed from the same leads and can
 * be recomputed the same way.
 */
return new class extends Migration
{
    public function up(): void
    {
        // From the earliest day anything was contacted or recorded, to today.
        $starts = collect([
            ($c = DB::table('leads')->whereNotNull('contacted_at')->min('contacted_at')) ? Clock::local(Carbon::parse($c))->format('Y-m-d') : null,
            DB::table('lead_contact_averages')->min('date'),
        ])->filter()->map(fn ($d) => substr((string) $d, 0, 10));
        if ($starts->isEmpty()) {
            return;
        }

        $times = app(LeadContactTimes::class);
        $today = Clock::now()->format('Y-m-d');
        for ($day = Carbon::parse($starts->min()); $day->format('Y-m-d') <= $today; $day->addDay()) {
            $times->recordDay($day->format('Y-m-d'));
        }
    }

    public function down(): void
    {
        // The figures stay as recomputed; see above.
    }
};
