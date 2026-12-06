<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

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

    /** Whose turn it is, without moving the turn on. */
    public function peek(): ?User
    {
        $members = $this->members();
        $last = (int) Cache::get(self::LAST_KEY, 0);

        return $members->firstWhere('id', '>', $last) ?? $members->first();
    }

    /** Whose turn it is, and move the turn on. Null when nobody takes leads. */
    public function next(): ?User
    {
        $user = $this->peek();
        if ($user) {
            Cache::forever(self::LAST_KEY, $user->id);
        }

        return $user;
    }
}
