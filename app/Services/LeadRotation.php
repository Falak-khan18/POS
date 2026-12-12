<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Hands new leads out one at a time, in turn.
 *
 * The people in the rotation are the active staff the super admin has
 * switched on for leads on the Staff page (`receives_leads`) and whose role
 * can work leads, in the order their accounts were created. All that is
 * remembered between leads is who got the last one; the next goes to the
 * person after them, and round again. Somebody added, deactivated or moved to
 * another role joins or leaves on the very next lead.
 *
 * The marker lives in the cache, as the Meta pull's cursor does. Losing it
 * costs nothing but the turn starting again from the first person.
 *
 * Only people on shift take a turn (User::onShift()). A lead that arrives when
 * nobody is on shift waits in a queue, unassigned, and assignQueued() hands it
 * out when the first person comes on, so its wait before contact starts then.
 */
class LeadRotation
{
    private const LAST_KEY = 'leads.rotation.last_user';

    /** @var Collection<int, User>|null */
    private ?Collection $members = null;

    /** Everyone taking a turn, in turn order. */
    public function members(): Collection
    {
        return $this->members ??= User::query()
            ->where('is_active', true)
            ->where('receives_leads', true)
            ->whereHas('role.permissions', fn ($q) => $q->where('permission_key', 'leads.manage'))
            ->orderBy('id')
            ->get();
    }

    /** Everyone taking a turn who is on shift now, in turn order. */
    public function onShift(): Collection
    {
        return $this->members()->filter(fn (User $u) => $u->onShift())->values();
    }

    /** Whose turn it is, without moving the turn on. Null when nobody is on shift. */
    public function peek(): ?User
    {
        $members = $this->onShift();
        $last = (int) Cache::get(self::LAST_KEY, 0);

        return $members->firstWhere('id', '>', $last) ?? $members->first();
    }

    /**
     * Who a lead arriving now goes to, as the columns to create it with: the
     * next person on shift, or the queue if nobody is. With nobody in the
     * rotation at all it is simply unassigned, shared with all staff.
     *
     * @return array{assigned_to: int|null, queued_at?: Carbon}
     */
    public function forNewLead(): array
    {
        if ($this->members()->isEmpty()) {
            return ['assigned_to' => null];
        }

        $user = $this->next();

        return $user ? ['assigned_to' => $user->id] : ['assigned_to' => null, 'queued_at' => now()];
    }

    /**
     * Hand the leads waiting for a shift to the people now on it, oldest
     * first, in turn. Each one's wait before contact is counted from now.
     *
     * @return array<string, int> How many each person got, by name.
     */
    public function assignQueued(): array
    {
        if ($this->onShift()->isEmpty()) {
            return [];
        }

        $given = [];
        Lead::whereNull('assigned_to')->whereNotNull('queued_at')
            ->orderBy('queued_at')->orderBy('id')->pluck('id')
            ->each(function (int $id) use (&$given) {
                $user = $this->next();
                if (! $user) {
                    return false; // The last shift ended part way; the rest keep waiting.
                }
                Lead::whereKey($id)->update(['assigned_to' => $user->id, 'assigned_at' => now(), 'queued_at' => null]);
                $given[$user->name] = ($given[$user->name] ?? 0) + 1;
            });

        return $given;
    }

    /** Whose turn it is, and move the turn on. Null when nobody on shift takes leads. */
    public function next(): ?User
    {
        $user = $this->peek();
        if ($user) {
            Cache::forever(self::LAST_KEY, $user->id);
        }

        return $user;
    }

    /**
     * Share somebody's open leads out among the people in the rotation, oldest
     * first, carrying on the turn from where it stands. Call it once they are
     * out of the rotation, or some come straight back to them. Finished leads
     * (won, closed, not interested, not eligible) stay with them as a record.
     * With nobody on shift, they wait in the queue for the next shift.
     *
     * @return array<string, int> How many each person got, by name.
     */
    public function handOver(User $from): array
    {
        if ($this->members()->isEmpty()) {
            return [];
        }

        $given = [];
        Lead::open()->where('assigned_to', $from->id)
            ->orderBy('created_at')->orderBy('id')->pluck('id')
            ->each(function (int $id) use (&$given) {
                $user = $this->next();
                if (! $user) {
                    Lead::whereKey($id)->update(['assigned_to' => null, 'assigned_at' => null, 'queued_at' => now()]);
                    $given['Waiting for the next shift'] = ($given['Waiting for the next shift'] ?? 0) + 1;

                    return;
                }
                Lead::whereKey($id)->update(['assigned_to' => $user->id, 'assigned_at' => now()]);
                $given[$user->name] = ($given[$user->name] ?? 0) + 1;
            });

        return $given;
    }

    /**
     * Share the unassigned leads in $leads out equally among $people, on shift
     * or not, carrying on the turn from where it stands. Going stage by stage,
     * oldest first, nobody gets more than one lead more than anybody else,
     * overall or in any one stage.
     *
     * The ids are read up front rather than with chunkById(), which pages by id
     * and so skips leads when they are in any other order: imported leads keep
     * the date they arrived, which does not follow their ids.
     *
     * @param  Builder<Lead>  $leads
     * @param  Collection<int, User>  $people
     * @return array<string, int> How many each person got, by name.
     */
    public function shareOut(Builder $leads, Collection $people): array
    {
        if ($people->isEmpty()) {
            return [];
        }

        $last = (int) Cache::get(self::LAST_KEY, 0);
        [$before, $after] = $people->sortBy('id')->partition(fn (User $u) => $u->id <= $last);
        $turns = $after->concat($before)->values();

        return DB::transaction(function () use ($leads, $turns) {
            $ids = $leads->whereNull('assigned_to')
                ->orderBy('stage')->orderBy('created_at')->orderBy('id')
                ->lockForUpdate()->pluck('id');
            if ($ids->isEmpty()) {
                return [];
            }

            $given = [];
            foreach ($turns as $i => $user) {
                $theirs = $ids->nth($turns->count(), $i);
                foreach ($theirs->chunk(500) as $chunk) {
                    Lead::whereIn('id', $chunk->all())
                        ->update(['assigned_to' => $user->id, 'assigned_at' => now(), 'queued_at' => null]);
                }
                $given[$user->name] = ($given[$user->name] ?? 0) + $theirs->count();
            }
            Cache::forever(self::LAST_KEY, $turns[($ids->count() - 1) % $turns->count()]->id);

            return $given;
        });
    }
}
