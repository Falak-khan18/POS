<?php

namespace App\Console\Commands;

use App\Services\LeadRotation;
use Illuminate\Console\Command;

/**
 * Hand the leads that arrived while nobody was on shift to the people now on
 * it. Runs every minute, so a lead that came in overnight reaches somebody's
 * list the minute the first shift starts, and its wait is counted from then.
 */
class AssignQueuedLeads extends Command
{
    protected $signature = 'leads:assign-queued';

    protected $description = 'Hand leads waiting for a shift to the people now on shift';

    public function handle(LeadRotation $rotation): int
    {
        $given = $rotation->assignQueued();

        foreach ($given as $name => $n) {
            $this->line("  {$name}: {$n}");
        }
        if ($given) {
            $this->info(array_sum($given).' waiting leads handed out.');
        }

        return self::SUCCESS;
    }
}
