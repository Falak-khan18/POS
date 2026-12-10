<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Services\LeadRotation;
use Illuminate\Console\Command;

/**
 * Share out the leads nobody has been given, oldest first, in turn.
 *
 * New leads are assigned as they arrive; this is for the ones that were already
 * here when assignment was introduced, and for any that arrived while nobody
 * was in the rotation. Only Unread leads by default: one somebody has already
 * worked is better handed over by a person who knows who worked it.
 * Only the people on shift now share them.
 */
class DistributeLeads extends Command
{
    protected $signature = 'leads:distribute
        {--all : Include unassigned leads in every stage, not only Unread}
        {--dry-run : Say how many each person would get, and change nothing}';

    protected $description = 'Share unassigned leads out among the staff who receive leads';

    public function handle(LeadRotation $rotation): int
    {
        if ($rotation->members()->isEmpty()) {
            $this->error('Nobody is set to receive leads. Switch somebody on under "Gets leads" on the super admin Staff page first.');

            return self::FAILURE;
        }
        // Handed to somebody off shift, a lead would sit until they are back and
        // count all that time against them.
        if ($rotation->onShift()->isEmpty()) {
            $this->error('Nobody in the rotation is on shift now. Run this during shift hours.');

            return self::FAILURE;
        }

        $query = Lead::whereNull('assigned_to')
            ->when(! $this->option('all'), fn ($q) => $q->where('stage', 'unread'));

        if ($this->option('dry-run')) {
            $total = $query->count();
            $people = $rotation->onShift();
            $this->info("{$total} leads would be shared between {$people->count()} people (about ".(int) ceil($total / $people->count()).' each):');
            $people->each(fn ($u) => $this->line('  '.$u->name));

            return self::SUCCESS;
        }

        $given = [];
        $query->orderBy('created_at')->orderBy('id')->select('id')->chunkById(500, function ($leads) use ($rotation, &$given) {
            foreach ($leads as $lead) {
                $user = $rotation->next();
                Lead::whereKey($lead->id)->update(['assigned_to' => $user->id, 'assigned_at' => now()]);
                $given[$user->name] = ($given[$user->name] ?? 0) + 1;
            }
        });

        foreach ($given as $name => $n) {
            $this->line("  {$name}: {$n}");
        }
        $this->info(array_sum($given).' leads shared out.');

        return self::SUCCESS;
    }
}
