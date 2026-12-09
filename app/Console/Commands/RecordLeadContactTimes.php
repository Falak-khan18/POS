<?php

namespace App\Console\Commands;

use App\Services\LeadContactTimes;
use App\Support\Clock;
use Illuminate\Console\Command;

/**
 * Settle each person's average time to contact for recent days.
 *
 * The rows are kept up to date as leads are contacted; this catches anything
 * that changed leads without going through the model, and fills in earlier
 * days with --days.
 */
class RecordLeadContactTimes extends Command
{
    protected $signature = 'leads:record-contact-times
        {--days=2 : How many days to record, counting back from today (2 = yesterday and today)}';

    protected $description = "Record each person's average time to contact a lead, per day";

    public function handle(LeadContactTimes $times): int
    {
        $days = max(1, (int) $this->option('days'));
        $today = Clock::now()->startOfDay();

        for ($i = $days - 1; $i >= 0; $i--) {
            $day = $today->copy()->subDays($i);
            $people = $times->recordDay($day);
            if ($days <= 7 || $people > 0) {
                $this->line('  '.$day->format('d M Y').': '.$people.' '.($people === 1 ? 'person' : 'people'));
            }
        }

        $this->info('Recorded '.$days.' '.($days === 1 ? 'day' : 'days').'.');

        return self::SUCCESS;
    }
}
