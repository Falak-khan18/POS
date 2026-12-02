<?php

use App\Models\Lead;
use App\Models\User;
use App\Support\Format;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/**
 * Every lead, whoever it is assigned to, with who it went to and which login
 * moved it to Contacted. Read-only: leads are worked from the staff portal.
 */
new #[Layout('components.layouts.super')] class extends Component {
    public string $tab = 'unread';

    public string $q = '';

    /** '' everyone, 'none' unassigned, or a user id. */
    public string $owner = '';

    public function setTab(string $tab): void
    {
        if (isset(Lead::TABS[$tab])) {
            $this->tab = $tab;
        }
    }

    public function with(): array
    {
        $term = trim($this->q);

        $scoped = fn () => Lead::query()
            ->when($this->owner === 'none', fn ($q) => $q->whereNull('assigned_to'))
            ->when(ctype_digit($this->owner), fn ($q) => $q->where('assigned_to', (int) $this->owner));

        $counts = $scoped()->selectRaw('stage, count(*) as n')->groupBy('stage')->pluck('n', 'stage');

        $leads = $scoped()->whereIn('stage', Lead::TABS[$this->tab][1])
            ->with(['assignee:id,name', 'contacter:id,name'])
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', '%'.$term.'%')
                ->orWhere('phone', 'like', '%'.$term.'%')
                ->orWhere('email', 'like', '%'.$term.'%')
                ->orWhere('course_interest', 'like', '%'.$term.'%')))
            ->latest()
            ->get();

        return [
            'leads' => $leads,
            'tabCounts' => collect(Lead::TABS)->map(fn ($t) => (int) $counts->only($t[1])->sum()),
            'total' => (int) $counts->sum(),
            // Anyone who holds a lead, so a deactivated officer's can be found.
            'staff' => User::withTrashed()->whereIn('id', Lead::query()->select('assigned_to')->whereNotNull('assigned_to'))
                ->orderBy('name')->get(['id', 'name']),
        ];
    }
}; ?>

<div class="container-app anim-fade">
    <div style="display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;margin-bottom:18px">
        <div class="tnum" style="font-size:var(--fs-sm);color:var(--muted)">{{ $total }} leads</div>
        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
            <div class="search" style="width:300px;max-width:100%">
                <x-icon name="search" :size="15" />
                <input wire:model.live.debounce.200ms="q" placeholder="Search name, phone, course…" class="input">
            </div>
            <select class="select" wire:model.live="owner" style="width:auto;min-width:170px" title="Whose leads to show">
                <option value="">Everyone's leads</option>
                @foreach ($staff as $person)
                    <option value="{{ $person->id }}">{{ $person->name }}</option>
                @endforeach
                <option value="none">Not assigned</option>
            </select>
        </div>
    </div>

    <div style="display:flex;gap:8px;margin-bottom:16px;flex-wrap:wrap">
        @foreach (Lead::TABS as $key => [$label])
            <button wire:click="setTab('{{ $key }}')"
                    class="btn btn-sm {{ $tab === $key ? 'btn-primary' : 'btn-ghost' }}">
                {{ $label }}
                <span class="tnum" style="opacity:.65;margin-left:4px">{{ $tabCounts[$key] }}</span>
            </button>
        @endforeach
    </div>

    <div class="panel scroll-x" wire:loading.class="is-busy" wire:target="q,setTab,owner">
        <table class="table table-cards">
            <thead>
                <tr>
                    <th>Lead</th>
                    <th>Contact</th>
                    <th>Interested in</th>
                    <th>Source</th>
                    <th>Received</th>
                    <th>Assigned to</th>
                    <th>Contacted by</th>
                    <th>Stage</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($leads as $lead)
                    <tr wire:key="lead-{{ $lead->id }}">
                        <td data-label="Lead"><div style="font-weight:700;color:var(--ink)">{{ $lead->name }}</div></td>
                        <td data-label="Contact" class="tnum">
                            <div>
                                <div style="white-space:nowrap">{{ $lead->phone ?? '—' }}</div>
                                @if ($lead->email)<div style="font-size:var(--fs-2xs);color:var(--muted);word-break:break-all">{{ $lead->email }}</div>@endif
                            </div>
                        </td>
                        <td data-label="Interested in" class="lead-interest">{{ $lead->course_interest ?? '—' }}</td>
                        <td data-label="Source"><x-ui.pill :tone="match ($lead->source) { 'instagram' => 'orange', 'manual' => 'cancelled', default => 'iris' }">{{ ucfirst($lead->source) }}</x-ui.pill></td>
                        <td data-label="Received" class="tnum" style="white-space:nowrap">{{ Format::date($lead->created_at) }}</td>
                        <td data-label="Assigned to" style="white-space:nowrap">{{ $lead->assignee?->name ?? '—' }}</td>
                        <td data-label="Contacted by">
                            @if ($lead->contacter)
                                <div>
                                    <div style="font-weight:600;color:var(--ink);white-space:nowrap">{{ $lead->contacter->name }}</div>
                                    <div class="tnum" style="font-size:var(--fs-2xs);color:var(--muted);white-space:nowrap">{{ Format::dateTime($lead->contacted_at) }}</div>
                                </div>
                            @else
                                —
                            @endif
                        </td>
                        <td data-label="Stage" style="white-space:nowrap">{{ $lead->stageLabel() }}</td>
                    </tr>
                @empty
                    <x-ui.table-empty :cols="8" target="q,setTab,owner">No leads here.</x-ui.table-empty>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
