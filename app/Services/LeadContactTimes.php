<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadContactAverage;
use App\Models\User;
use App\Support\Clock;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Each person's average time to contact a lead, day by day.
 *
 * A lead counts on the day (institute clock) it was moved to Contacted, for
 * the login that moved it, and its wait is the time from reaching somebody's
 * list (assigned_at), or from the start of their next shift if it reached
 * them off shift, to that move — Lead::waitSeconds(), the same figure as the
 * Time to contact pill on the Leads screen. A lead handed on after it was
 * contacted has no sensible wait and is left out, as the pill leaves it blank.
 *
 * Results are stored in lead_contact_averages, so earlier days stay as they
 * were even if a lead is later reassigned.
 */
class LeadContactTimes
{
    /** Recompute one person's row for one day; the row goes if they contacted nobody. */
    public function record(int $userId, CarbonInterface|string $day): ?LeadContactAverage
    {
        $date = $this->date($day);
        [$from, $to] = $this->bounds($date);

        $person = User::withTrashed()->find($userId);
        $waits = Lead::query()
            ->where('contacted_by', $userId)
            ->whereNotNull('assigned_at')
            ->where('contacted_at', '>=', $from)
            ->where('contacted_at', '<', $to)
            ->get(['assigned_at', 'contacted_at'])
            ->map(fn (Lead $l) => $l->waitSeconds($person))
            ->filter(fn (?int $s) => $s !== null);

        $existing = LeadContactAverage::where('user_id', $userId)->whereDate('date', $date)->first();

        if ($waits->isEmpty()) {
            $existing?->delete();

            return null;
        }

        $values = [
            'leads' => $waits->count(),
            'total_seconds' => $waits->sum(),
            'average_seconds' => (int) round($waits->sum() / $waits->count()),
        ];

        if ($existing) {
            $existing->update($values);

            return $existing;
        }

        return LeadContactAverage::create(['user_id' => $userId, 'date' => $date] + $values);
    }

    /**
     * Recompute everybody's row for one day: whoever contacted a lead that day,
     * and whoever already has a row for it (in case it should now go).
     *
     * @return int How many people have a row for the day afterwards.
     */
    public function recordDay(CarbonInterface|string $day): int
    {
        $date = $this->date($day);
        [$from, $to] = $this->bounds($date);

        $users = Lead::query()->whereNotNull('contacted_by')
            ->where('contacted_at', '>=', $from)->where('contacted_at', '<', $to)
            ->distinct()->pluck('contacted_by')
            ->merge(LeadContactAverage::whereDate('date', $date)->pluck('user_id'))
            ->unique();

        return $users->filter(fn ($id) => $this->record((int) $id, $date) !== null)->count();
    }

    /**
     * One combined average over a run of days, weighted by leads, so a day of
     * twenty leads counts for more than a day of one.
     *
     * @param  Collection<int, LeadContactAverage>  $rows
     * @return array{leads:int, average_seconds:int}|null
     */
    public static function combine(Collection $rows): ?array
    {
        $leads = (int) $rows->sum('leads');

        return $leads === 0 ? null : [
            'leads' => $leads,
            'average_seconds' => (int) round($rows->sum('total_seconds') / $leads),
        ];
    }

    /** The institute's calendar date a value means, as Y-m-d. */
    private function date(CarbonInterface|string $day): string
    {
        return $day instanceof CarbonInterface ? $day->format('Y-m-d') : Carbon::parse($day)->format('Y-m-d');
    }

    /** That local day's start and end, as UTC instants to compare stored timestamps against. */
    private function bounds(string $date): array
    {
        $start = Carbon::parse($date, Clock::tz())->startOfDay();

        return [$start->copy()->utc(), $start->copy()->addDay()->utc()];
    }
}
