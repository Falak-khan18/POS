<?php

use App\Models\Lead;
use App\Models\User;
use App\Services\Audit;
use App\Services\LeadRotation;
use App\Services\Impersonation;
use App\Services\RecordRemoval;
use App\Support\Concerns\ConfirmsDangerously;
use App\Support\Format;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/**
 * Staff administration from outside the institute.
 *
 * Everything here bypasses the PrivilegeGuard that constrains admins on their
 * own Staff screen, deliberately. This is the break-glass identity whose whole
 * job is to repair an institute that has locked itself out (a last admin
 * deactivated, an officer who lost their phone). What replaces those guards is
 * the requirement that every action passes a fresh second factor and lands in
 * the append-only audit trail.
 */
new #[Layout('components.layouts.super')] class extends Component {
    use ConfirmsDangerously;

    public string $q = '';

    public bool $showRemoved = false;

    /** One-time display of a generated temporary password. */
    public string $issuedPassword = '';

    public string $issuedFor = '';

    /** The active state the open toggle dialog was opened against. */
    public bool $toggleFrom = false;

    /** Who is being switched off "Gets leads" while they still hold open leads. */
    public ?int $leadsOffId = null;

    private function actor(): User|\App\Models\SuperAdmin
    {
        return auth()->guard('superadmin')->user();
    }

    private function target(): ?User
    {
        return $this->dangerId ? User::withTrashed()->find($this->dangerId) : null;
    }

    public function with(): array
    {
        $users = User::withTrashed()
            ->with('role.permissions')
            ->when(! $this->showRemoved, fn ($q) => $q->whereNull('deleted_at'))
            ->when($this->q !== '', function ($q) {
                $term = '%'.Str::lower(trim($this->q)).'%';
                $q->where(fn ($w) => $w
                    ->whereRaw('LOWER(name) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(username) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(email) LIKE ?', [$term]));
            })
            ->orderBy('name')
            ->get();

        $leadsOff = $this->leadsOffId ? User::find($this->leadsOffId) : null;

        return [
            'users' => $users,
            'removal' => app(RecordRemoval::class),
            'leadsOff' => $leadsOff,
            'leadsOffOpen' => $leadsOff ? Lead::open()->where('assigned_to', $leadsOff->id)->count() : 0,
            // Everyone who would share the leads: the rotation without them.
            'leadsOffOthers' => $leadsOff
                ? app(LeadRotation::class)->members()->reject(fn ($m) => $m->id === $leadsOff->id)->pluck('name')
                : collect(),
        ];
    }

    // ---- Action launchers ---------------------------------------------------

    public function askResetPassword(int $id): void
    {
        $u = User::withTrashed()->findOrFail($id);
        $this->askDanger([
            'kind' => 'reset-password',
            'id' => $u->id,
            'title' => 'Reset password for '.$u->name,
            'body' => 'A new temporary password is generated and shown once. '.$u->name
                .' must change it at their next sign-in, and every "keep me signed in" cookie on their other devices is invalidated.',
            'confirmLabel' => 'Issue temporary password',
        ]);
    }

    public function askToggleActive(int $id): void
    {
        $u = User::withTrashed()->findOrFail($id);
        $on = ! $u->is_active;

        // The state we are acting against, so the confirm step can tell whether
        // the row moved underneath it.
        //
        // `doToggleActive` flips whatever it finds, so two confirmations
        // landing together flipped twice and left the account exactly as it
        // started, while the toast and the audit row both said it had changed.
        //
        // Recording the state we came FROM rather than the state we want keeps
        // the audit row's old_value derived from the row instead of asserted by
        // the client, and makes tampering with this property a refusal rather
        // than a way to steer the outcome.
        $this->toggleFrom = (bool) $u->is_active;

        $this->askDanger([
            'kind' => 'toggle-active',
            'id' => $u->id,
            'title' => ($on ? 'Reactivate ' : 'Deactivate ').$u->name,
            'body' => $on
                ? $u->name.' will be able to sign in again with their existing password.'
                : $u->name.' is signed out immediately and cannot sign in. Their admissions and audit trail are untouched.',
            'confirmLabel' => $on ? 'Reactivate' : 'Deactivate',
        ]);
    }

    public function askRemove(int $id): void
    {
        $u = User::findOrFail($id);
        $this->askDanger([
            'kind' => 'remove',
            'id' => $u->id,
            'title' => 'Remove '.$u->name,
            'body' => 'The account is hidden everywhere and signed out immediately. Admissions they signed keep their name, and the record can be restored later. This is reversible.',
            'phrase' => $u->username,
            'confirmLabel' => 'Remove account',
            'needsReason' => true,
        ]);
    }

    public function askRestore(int $id): void
    {
        $u = User::withTrashed()->findOrFail($id);
        $this->askDanger([
            'kind' => 'restore',
            'id' => $u->id,
            'title' => 'Restore '.$u->name,
            'body' => 'The record comes back, but sign-in stays disabled until you reactivate it explicitly. Recovering data and restoring access are separate decisions.',
            'confirmLabel' => 'Restore record',
        ]);
    }

    public function askPurge(int $id): void
    {
        $u = User::withTrashed()->findOrFail($id);
        $removal = app(RecordRemoval::class);

        if ($blocker = $removal->purgeBlocker($u)) {
            $this->dispatch('bbt-toast', tone: 'warn', title: 'Cannot purge', msg: $blocker);

            return;
        }

        $this->askDanger([
            'kind' => 'purge',
            'id' => $u->id,
            'title' => 'Permanently destroy '.$u->name,
            'body' => 'This deletes the account row outright. It cannot be undone and there is no backup unless you have taken one. A snapshot is written to the audit log first.',
            'phrase' => $u->username,
            'irreversible' => true,
            'confirmLabel' => 'Purge permanently',
            'needsReason' => true,
        ]);
    }

    public function impersonate(int $id): void
    {
        $u = User::findOrFail($id);

        try {
            app(Impersonation::class)->start($this->actor(), $u);
        } catch (\RuntimeException $e) {
            $this->dispatch('bbt-toast', tone: 'err', title: 'Cannot view as', msg: $e->getMessage());

            return;
        }

        $this->redirect(route('dashboard'), navigate: false);
    }

    // ---- The one confirmed entry point --------------------------------------

    public function confirmDanger(): void
    {
        if (! $this->dangerCleared($this->actor())) {
            return;
        }

        $u = $this->target();
        if (! $u) {
            $this->dangerError = 'That account no longer exists.';

            return;
        }

        $removal = app(RecordRemoval::class);
        $reason = trim($this->dangerReason);
        $kind = $this->dangerKind;

        match ($kind) {
            'reset-password' => $this->doResetPassword($u),
            'toggle-active' => $this->doToggleActive($u),
            'remove' => $removal->remove($u, $this->actor(), $reason),
            'restore' => $removal->restore($u, $this->actor()),
            'purge' => $removal->purge($u, $this->actor(), $reason),
            default => null,
        };

        $this->closeDanger();

        if ($kind !== 'reset-password') {
            $this->dispatch('bbt-toast',
                tone: $kind === 'purge' ? 'err' : 'ok',
                title: match ($kind) {
                    'toggle-active' => $u->fresh()?->is_active ? 'Account reactivated' : 'Account deactivated',
                    'remove' => 'Account removed',
                    'restore' => 'Account restored',
                    'purge' => 'Account destroyed',
                    default => 'Done',
                },
                msg: $u->name,
            );
        }
    }

    private function doResetPassword(User $u): void
    {
        // Generated, never chosen by the operator, an admin who picks the
        // temporary password knows a working credential for someone else's
        // account until they change it.
        $temp = Str::password(14, symbols: false);

        $u->forceFill([
            'password' => $temp,              // hashed by the model cast
            'must_reset_password' => true,
            // Kills every "keep me signed in" cookie. If the reset is happening
            // because the account is compromised, leaving those alive defeats it.
            'remember_token' => Str::random(60),
        ])->save();

        Audit::record('Password reset by super admin', $this->actor(), [
            'subject' => $u,
            'subject_label' => $u->username.' · '.$u->name,
            'field' => 'password',
            'context' => ['reason' => $this->dangerReason ?: null, 'sessions_invalidated' => true],
        ]);

        $this->issuedPassword = $temp;
        $this->issuedFor = $u->name;
    }

    private function doToggleActive(User $u): void
    {
        // The row moved since the dialog was opened — a second confirmation of
        // the same dialog, or another superadmin who got there first. Flipping
        // again would undo their work and append an audit row for a transition
        // that never happened.
        if ((bool) $u->is_active !== $this->toggleFrom) {
            return;
        }

        $on = ! $u->is_active;

        $u->forceFill([
            'is_active' => $on,
            'deactivated_at' => $on ? null : now(),
            'remember_token' => $on ? $u->remember_token : null,
        ])->save();

        Audit::record($on ? 'Account reactivated' : 'Account deactivated', $this->actor(), [
            'subject' => $u,
            'subject_label' => $u->username.' · '.$u->name,
            'field' => 'is_active',
            'old_value' => $on ? 'inactive' : 'active',
            'new_value' => $on ? 'active' : 'inactive',
        ]);
    }

    /**
     * Put somebody into the rotation for new leads, or take them out. Only
     * people whose role can work leads can take a turn; they join or leave on
     * the very next lead.
     */
    public function toggleLeads(int $id): void
    {
        $u = User::findOrFail($id);

        if (! $u->receives_leads && ! $u->hasPermission('leads.manage')) {
            $this->dispatch('bbt-toast', tone: 'warn', title: 'Cannot add '.$u->name,
                msg: 'Their role cannot open Leads. Give the role "Manage leads" first.');

            return;
        }

        // Switching off somebody who still holds open leads asks what becomes
        // of them: they can keep working them, or the leads can be shared out
        // among everyone else in the rotation.
        if ($u->receives_leads && Lead::open()->where('assigned_to', $u->id)->exists()) {
            $this->leadsOffId = $u->id;

            return;
        }

        $this->setLeads($u, ! $u->receives_leads);
        $this->dispatch('bbt-toast', tone: 'ok', title: $u->name,
            msg: $u->receives_leads ? 'Now gets new leads in turn.' : 'No longer gets new leads.');
    }

    /** Answer the switch-off question: share their open leads out, or leave them be. */
    public function switchOffLeads(bool $share): void
    {
        $u = $this->leadsOffId ? User::find($this->leadsOffId) : null;
        $this->leadsOffId = null;
        if (! $u || ! $u->receives_leads) {
            return;
        }

        $this->setLeads($u, false);

        $given = $share ? app(LeadRotation::class)->handOver($u) : [];
        if ($given) {
            Audit::record('Open leads shared out', $this->actor(), [
                'subject' => $u,
                'subject_label' => $u->username.' · '.$u->name,
                'field' => 'assigned_to',
                'context' => ['leads' => array_sum($given), 'given' => $given],
            ]);
        }

        $this->dispatch('bbt-toast', tone: 'ok', title: $u->name.' no longer gets new leads',
            msg: $given
                ? array_sum($given).' open leads shared out: '.collect($given)->map(fn ($n, $name) => "{$name} {$n}")->implode(', ').'.'
                : 'They keep the leads they already have.');
    }

    /**
     * Change when somebody's shift starts or ends ("HH:MM", institute clock).
     * New leads go only to people on shift; see LeadRotation.
     */
    public function setShift(int $id, string $which, string $value): void
    {
        abort_unless(in_array($which, ['start', 'end'], true), 422);
        $u = User::findOrFail($id);
        $value = substr(trim($value), 0, 5);
        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value)) {
            $this->dispatch('bbt-toast', tone: 'warn', title: $u->name, msg: 'That is not a time.');

            return;
        }

        $field = 'shift_'.$which;
        $old = (string) $u->{$field};
        if ($old === $value) {
            return;
        }
        $u->forceFill([$field => $value])->save();
        $this->auditShift($u, $field, $old, $value);

        $this->dispatch('bbt-toast', tone: 'ok', title: $u->name, msg: 'Shift is now '.$u->shiftLabel().'.');
    }

    /** Switch one day of the week on or off in somebody's shift. */
    public function toggleShiftDay(int $id, string $day): void
    {
        abort_unless(isset(User::SHIFT_DAYS[$day]), 422);
        $u = User::findOrFail($id);
        $old = (string) $u->shift_days;
        $days = str_contains($old, $day) ? str_replace($day, '', $old) : $old.$day;
        $days = implode('', array_intersect(array_keys(User::SHIFT_DAYS), str_split($days)));

        $u->forceFill(['shift_days' => $days])->save();
        $this->auditShift($u, 'shift_days', $old, $days);

        $this->dispatch('bbt-toast', tone: 'ok', title: $u->name, msg: 'Shift is now '.$u->shiftLabel().'.');
    }

    private function auditShift(User $u, string $field, string $old, string $new): void
    {
        Audit::record('Shift changed', $this->actor(), [
            'subject' => $u,
            'subject_label' => $u->username.' · '.$u->name,
            'field' => $field,
            'old_value' => $old,
            'new_value' => $new,
        ]);
    }

    public function cancelLeadsOff(): void
    {
        $this->leadsOffId = null;
    }

    private function setLeads(User $u, bool $on): void
    {
        $u->forceFill(['receives_leads' => $on])->save();

        Audit::record($on ? 'Added to the lead rotation' : 'Taken out of the lead rotation', $this->actor(), [
            'subject' => $u,
            'subject_label' => $u->username.' · '.$u->name,
            'field' => 'receives_leads',
            'old_value' => $on ? 'no' : 'yes',
            'new_value' => $on ? 'yes' : 'no',
        ]);
    }

    public function dismissIssued(): void
    {
        $this->reset('issuedPassword', 'issuedFor');
    }
}; ?>

<div class="container-app anim-fade">

    {{-- One-time temporary password ------------------------------------- --}}
    @if ($issuedPassword)
        <div class="card" style="padding:20px 22px;margin-bottom:20px;border:1.5px solid var(--due);background:var(--due-bg)">
            <div style="display:flex;align-items:flex-start;gap:13px">
                <x-icon name="key" :size="20" style="color:var(--due);flex:none;margin-top:2px" />
                <div style="flex:1;min-width:0">
                    <div style="font-size:var(--fs-base);font-weight:800;color:var(--ink)">Temporary password for {{ $issuedFor }}</div>
                    <div style="font-size:var(--fs-xs);color:var(--ink2);margin:4px 0 12px;line-height:1.55">
                        Shown once and never stored in readable form. Give it to them directly, they must change it at next sign-in.
                    </div>
                    <div class="tnum" style="display:inline-block;padding:11px 16px;background:var(--surface);border:1px solid var(--border2);border-radius:10px;font-size:var(--fs-lg);font-weight:800;letter-spacing:.08em;color:var(--ink);user-select:all">{{ $issuedPassword }}</div>
                </div>
                <button class="btn-icon" wire:click="dismissIssued" title="Dismiss"><x-icon name="x" :size="17" /></button>
            </div>
        </div>
    @endif

    {{-- Toolbar ---------------------------------------------------------- --}}
    <div style="display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;margin-bottom:18px">
        <div class="search" style="width:340px;max-width:100%">
            <x-icon name="search" :size="15" />
            <input wire:model.live.debounce.200ms="q" placeholder="Search name, username or email…" class="input">
        </div>
        <label style="display:flex;align-items:center;gap:8px;font-size:var(--fs-sm);color:var(--ink2);cursor:pointer">
            <input type="checkbox" wire:model.live="showRemoved" style="width:16px;height:16px;accent-color:var(--iris)">
            Show removed accounts
        </label>
    </div>

    {{-- Table ------------------------------------------------------------ --}}
    <div class="panel">
        <div class="scroll-x">
            <table class="table">
                <thead>
                    <tr>
                        <th>Account</th><th>Role</th><th>Last sign-in</th><th>Status</th><th>Gets leads</th><th>Shift</th>
                        <th class="right actions-col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($users as $u)
                        <tr @style(['opacity:.5' => $u->trashed()])>
                            <td>
                                <div style="display:flex;align-items:center;gap:11px">
                                    <x-ui.avatar :name="$u->name" :variant="$u->role?->tone === 'orange' ? 'orange' : 'navy'" :size="34" />
                                    <div style="min-width:0">
                                        <div style="font-weight:600;color:var(--ink)">{{ $u->name }}</div>
                                        <div class="tnum" style="font-size:var(--fs-xs);color:var(--muted)">{{ $u->username }} · {{ $u->email }}</div>
                                    </div>
                                </div>
                            </td>
                            <td><x-ui.pill :tone="$u->role?->tone ?? 'iris'">{{ $u->roleLabel() }}</x-ui.pill></td>
                            <td class="tnum" style="color:var(--muted);white-space:nowrap">
                                {{ $u->last_login_at ? Format::date($u->last_login_at) : 'Never' }}
                            </td>
                            <td>
                                @if ($u->trashed())
                                    <x-ui.pill tone="cancelled">Removed</x-ui.pill>
                                @elseif ($u->is_active)
                                    <x-ui.pill tone="paid" :dot="true">Active</x-ui.pill>
                                @else
                                    <x-ui.pill tone="unpaid" :dot="true">Inactive</x-ui.pill>
                                @endif
                            </td>
                            <td>
                                @if ($u->trashed())
                                    <span style="color:var(--faint)">—</span>
                                @else
                                    @php $canWork = $u->hasPermission('leads.manage'); @endphp
                                    <label class="lead-switch" title="{{ $canWork ? 'Hand this person new leads in turn' : 'Their role cannot open Leads' }}">
                                        <input type="checkbox" @checked($u->receives_leads) @disabled(! $canWork && ! $u->receives_leads)
                                               wire:click.prevent="toggleLeads({{ $u->id }})">
                                        <span class="lead-switch-track"><span class="lead-switch-knob"></span></span>
                                        <span style="font-size:var(--fs-xs);color:{{ $u->receives_leads && $u->is_active ? 'var(--paid)' : 'var(--muted)' }};font-weight:600">
                                            {{ $u->receives_leads ? ($u->is_active ? 'Yes' : 'Yes, but inactive') : 'No' }}
                                        </span>
                                    </label>
                                @endif
                            </td>
                            <td>
                                {{-- New leads go only to people on shift; outside it they wait for the next one. --}}
                                @if ($u->trashed() || ! $u->receives_leads)
                                    <span style="color:var(--faint)">—</span>
                                @else
                                    <div class="shift-edit">
                                        <div style="display:flex;align-items:center;gap:6px">
                                            <input type="time" class="input tnum shift-time" value="{{ $u->shift_start }}" aria-label="Shift starts"
                                                   wire:change="setShift({{ $u->id }}, 'start', $event.target.value)">
                                            <span style="color:var(--muted)">to</span>
                                            <input type="time" class="input tnum shift-time" value="{{ $u->shift_end }}" aria-label="Shift ends"
                                                   wire:change="setShift({{ $u->id }}, 'end', $event.target.value)">
                                        </div>
                                        <div class="shift-days">
                                            @foreach (User::SHIFT_DAYS as $n => $day)
                                                <button type="button" wire:click="toggleShiftDay({{ $u->id }}, '{{ $n }}')"
                                                        class="{{ str_contains((string) $u->shift_days, (string) $n) ? 'is-on' : '' }}" title="{{ $day }}">{{ $day[0] }}</button>
                                            @endforeach
                                        </div>
                                        @if ($u->is_active)
                                            <div style="font-size:var(--fs-2xs);font-weight:600;color:{{ $u->onShift() ? 'var(--paid)' : 'var(--muted)' }}">{{ $u->onShift() ? 'On shift now' : 'Off shift now' }}</div>
                                        @endif
                                    </div>
                                @endif
                            </td>
                            <td class="right actions-col">
                                @if ($u->trashed())
                                    <button class="btn btn-ghost btn-sm" wire:click="askRestore({{ $u->id }})">
                                        <x-icon name="restore" :size="14" /> Restore
                                    </button>
                                    <button class="btn btn-ghost btn-sm" style="color:var(--over)" wire:click="askPurge({{ $u->id }})">
                                        <x-icon name="trash" :size="14" /> Purge
                                    </button>
                                @else
                                    <button class="btn btn-ghost btn-sm" wire:click="askResetPassword({{ $u->id }})" title="Issue a temporary password">
                                        <x-icon name="key" :size="14" />
                                    </button>
                                    @if ($u->is_active)
                                        <button class="btn btn-ghost btn-sm" wire:click="impersonate({{ $u->id }})" title="View the portal as this user">
                                            <x-icon name="eye" :size="14" />
                                        </button>
                                    @endif
                                    {{-- Icon-only with titles: five text buttons per row overflowed
                                         the table on a laptop viewport, and an action you have to
                                         scroll sideways to find is an action nobody uses. --}}
                                    <button class="btn btn-ghost btn-sm" wire:click="askToggleActive({{ $u->id }})"
                                            title="{{ $u->is_active ? 'Deactivate this account' : 'Reactivate this account' }}">
                                        <x-icon name="{{ $u->is_active ? 'lock' : 'restore' }}" :size="14" />
                                    </button>
                                    <button class="btn btn-ghost btn-sm" style="color:var(--over)"
                                            wire:click="askRemove({{ $u->id }})" title="Remove this account">
                                        <x-icon name="trash" :size="14" />
                                    </button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <x-ui.table-empty :cols="7" target="q,showRemoved">No accounts match.</x-ui.table-empty>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{-- Switching off "Gets leads" for someone who still holds open leads --}}
    @if ($leadsOff)
        <div class="drawer-backdrop" style="z-index:90" wire:click="cancelLeadsOff"></div>
        <div style="position:fixed;z-index:91;inset:0;display:flex;align-items:center;justify-content:center;padding:24px;pointer-events:none">
            <div class="card" style="width:100%;max-width:470px;pointer-events:auto;padding:0;overflow:hidden">
                <div style="padding:20px 22px;border-bottom:1px solid var(--border);background:var(--surface2)">
                    <div style="font-size:var(--fs-md);font-weight:800;color:var(--ink)">Stop new leads for {{ $leadsOff->name }}</div>
                </div>
                <div style="padding:20px 22px;font-size:var(--fs-sm);color:var(--ink2);line-height:1.6">
                    {{ $leadsOff->name }} still has <b>{{ number_format($leadsOffOpen) }}</b> open {{ \Illuminate\Support\Str::plural('lead', $leadsOffOpen) }}
                    (not won, closed, not interested or not eligible). What should happen to them?
                    @if ($leadsOffOthers->isEmpty())
                        <div style="margin-top:12px;color:var(--due)">Nobody else gets leads right now, so there is no one to share them with.</div>
                    @else
                        <div style="margin-top:12px;font-size:var(--fs-xs);color:var(--muted)">
                            Shared in turn between {{ $leadsOffOthers->implode(', ') }}. Finished leads stay with {{ $leadsOff->name }}.
                        </div>
                    @endif
                </div>
                <div style="display:flex;flex-direction:column;gap:8px;padding:16px 22px;border-top:1px solid var(--border);background:var(--surface2)">
                    <button class="btn btn-primary" wire:click="switchOffLeads(true)" wire:loading.attr="disabled" @disabled($leadsOffOthers->isEmpty())>
                        Share their open leads among the others
                    </button>
                    <button class="btn btn-ghost" wire:click="switchOffLeads(false)" wire:loading.attr="disabled">
                        Let them keep their leads
                    </button>
                    <button class="btn btn-ghost" wire:click="cancelLeadsOff">Cancel</button>
                </div>
            </div>
        </div>
    @endif

    @include('partials.danger-dialog')
</div>
