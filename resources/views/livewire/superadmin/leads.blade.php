<?php

use App\Models\Lead;
use App\Models\User;
use App\Services\LeadRotation;
use App\Support\Format;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * Every lead, whoever it is assigned to, with who it went to and which login
 * contacted it (first moved it out of Initial). Read-only: leads are worked from the staff portal.
 */
new #[Layout('components.layouts.super')] class extends Component {
    use WithPagination;

    public string $tab = 'unread';

    public string $q = '';

    /** '' everyone, 'none' unassigned, or a user id. */
    public string $owner = '';

    /** Each stage's pill colour. */
    public const STAGE_TONES = [
        'unread' => 'iris',
        'contacted' => 'orange',
        'not_answering' => 'overdue',
        'outline_shared' => 'unpaid',
        'demo' => 'unpaid',
        'interested' => 'paid',
        'low_cost' => 'unpaid',
        'not_interested' => 'overdue',
        'not_eligible' => 'cancelled',
        'won' => 'paid',
        'closed' => 'cancelled',
    ];

    public function setTab(string $tab): void
    {
        if (isset(Lead::TABS[$tab])) {
            $this->tab = $tab;
            $this->resetPage();
        }
    }

    /** Clicking the card already selected shows everyone again. */
    public function setOwner(string $owner): void
    {
        $this->owner = $this->owner === $owner ? '' : $owner;
        $this->resetPage();
    }

    public function updatedQ(): void
    {
        $this->resetPage();
    }

    public function updatedOwner(): void
    {
        $this->resetPage();
    }

    public function with(LeadRotation $rotation): array
    {
        $term = trim($this->q);

        $scoped = fn () => Lead::query()
            ->when($this->owner === 'none', fn ($q) => $q->whereNull('assigned_to'))
            ->when(ctype_digit($this->owner), fn ($q) => $q->where('assigned_to', (int) $this->owner));

        $counts = $scoped()->selectRaw('stage, count(*) as n')->groupBy('stage')->pluck('n', 'stage');

        $tabCounts = collect(Lead::TABS)->map(fn ($t) => (int) $counts->only($t[1])->sum());

        $leads = $scoped()->inTab($this->tab)
            ->with(['assignee:id,name', 'contacter:id,name', 'commenter:id,name'])
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', '%'.$term.'%')
                ->orWhere('phone', 'like', '%'.$term.'%')
                ->orWhere('email', 'like', '%'.$term.'%')
                ->orWhere('course_interest', 'like', '%'.$term.'%')))
            ->latest()
            ->paginate(50);

        // Per person: leads held and won, and leads they contacted (first moved out of Initial).
        $held = Lead::query()
            ->selectRaw("assigned_to, count(*) as n, sum(case when stage = 'won' then 1 else 0 end) as won")
            ->groupBy('assigned_to')->get()->keyBy(fn ($r) => (int) $r->assigned_to);
        $contacted = Lead::query()->whereNotNull('contacted_by')
            ->selectRaw('contacted_by, count(*) as n')->groupBy('contacted_by')->pluck('n', 'contacted_by');

        $members = $rotation->members();
        $shares = $rotation->shares($members);
        $recentWins = $rotation->wins();

        return [
            'leads' => $leads,
            'tones' => self::STAGE_TONES,
            'tabCounts' => $tabCounts,
            'total' => (int) $counts->sum(),
            'rota' => $members->map(fn (User $u) => [
                'user' => $u,
                'held' => (int) ($held[$u->id]->n ?? 0),
                'won' => (int) ($held[$u->id]->won ?? 0),
                'contacted' => (int) ($contacted[$u->id] ?? 0),
                'share' => (int) round(100 * $shares[$u->id] / array_sum($shares)),
                'recentWins' => (int) ($recentWins[$u->id] ?? 0),
            ]),
            'unassigned' => (int) ($held[0]->n ?? 0),
            'queued' => Lead::whereNull('assigned_to')->whereNotNull('queued_at')->count(),
            'nextId' => $rotation->peek()?->id,
            // Anyone who holds a lead, so a deactivated officer's can be found.
            'staff' => User::withTrashed()->whereIn('id', Lead::query()->select('assigned_to')->whereNotNull('assigned_to'))
                ->orderBy('name')->get(['id', 'name']),
        ];
    }
}; ?>

<div class="container-app anim-fade">
    <div style="display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;margin-bottom:18px">
        <div>
            <div style="font-size:var(--fs-lg);font-weight:800;color:var(--ink)">Leads</div>
            <div class="tnum" style="font-size:var(--fs-xs);color:var(--muted)">{{ number_format($total) }} in total · read-only, worked from the staff portal</div>
        </div>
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

    {{-- The rotation: who takes new leads, in turn order, and how each is doing. --}}
    <div class="lead-rota">
        @foreach ($rota as $row)
            @php $active = $owner === (string) $row['user']->id; @endphp
            <button type="button" wire:click="setOwner('{{ $row['user']->id }}')" class="lead-rota-card {{ $active ? 'is-active' : '' }}">
                <div style="display:flex;align-items:center;gap:10px">
                    <x-ui.avatar :name="$row['user']->name" :size="34" />
                    <div style="min-width:0;text-align:left">
                        <div style="font-weight:700;color:var(--ink);white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $row['user']->name }}</div>
                        @if ($nextId === $row['user']->id)
                            <x-ui.pill tone="paid" :dot="true" style="margin-top:3px">Next lead</x-ui.pill>
                        @elseif ($row['user']->onShift())
                            <div style="font-size:var(--fs-2xs);color:var(--paid);font-weight:600">On shift</div>
                        @else
                            <div style="font-size:var(--fs-2xs);color:var(--faint)" title="{{ $row['user']->shiftLabel() }}">Off shift · {{ $row['user']->shift_start }}–{{ $row['user']->shift_end }}</div>
                        @endif
                    </div>
                </div>
                <div class="lead-rota-stats tnum">
                    <div><b>{{ number_format($row['held']) }}</b><span>Leads</span></div>
                    <div><b>{{ number_format($row['contacted']) }}</b><span>Contacted</span></div>
                    <div><b>{{ number_format($row['won']) }}</b><span>Won</span></div>
                    <div title="Share of new leads when everyone is on shift: {{ $row['recentWins'] }} won in the last {{ LeadRotation::WON_DAYS }} days. More wins, more leads."><b>{{ $row['share'] }}%</b><span>New leads</span></div>
                </div>
            </button>
        @endforeach
        <button type="button" wire:click="setOwner('none')" class="lead-rota-card {{ $owner === 'none' ? 'is-active' : '' }}">
            <div style="display:flex;align-items:center;gap:10px">
                <div class="avatar" style="width:34px;height:34px;color:var(--muted)"><x-icon name="users" :size="16" /></div>
                <div style="text-align:left">
                    <div style="font-weight:700;color:var(--ink)">Not assigned</div>
                    <div style="font-size:var(--fs-2xs);color:var(--faint)">
                        @if ($queued)
                            {{ number_format($queued) }} waiting for the next shift
                        @else
                            Earlier leads, shared with all staff
                        @endif
                    </div>
                </div>
            </div>
            <div class="lead-rota-stats tnum">
                <div><b>{{ number_format($unassigned) }}</b><span>Leads</span></div>
            </div>
        </button>
    </div>

    <div style="display:flex;gap:8px;margin-bottom:16px;flex-wrap:wrap">
        @foreach (Lead::TABS as $key => [$label])
            <button wire:click="setTab('{{ $key }}')" data-tab="{{ $key }}"
                    class="btn btn-sm lead-tab {{ $tab === $key ? 'is-active' : '' }}">
                {{ $label }}
                <span class="tnum" style="opacity:.65;margin-left:4px">{{ number_format($tabCounts[$key]) }}</span>
            </button>
        @endforeach
    </div>

    <div class="panel" wire:loading.class="is-busy" wire:target="q,setTab,setOwner,owner,gotoPage,nextPage,previousPage">
        <div class="scroll-x">
            <table class="table table-cards">
                <thead>
                    <tr>
                        <th>Lead</th>
                        <th>Comment</th>
                        <th>Interested in</th>
                        <th>Received</th>
                        <th>Assigned to</th>
                        <th>Contacted by</th>
                        <th>Stage</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($leads as $lead)
                        <tr wire:key="lead-{{ $lead->id }}">
                            <td data-label="Lead">
                                <div style="min-width:0">
                                    <div style="font-weight:700;color:var(--ink)">{{ $lead->name }}</div>
                                    <div class="tnum" style="font-size:var(--fs-2xs);color:var(--muted);margin-top:2px">
                                        {{ $lead->phone ?? 'No phone' }}@if ($lead->email) · <span style="word-break:break-all">{{ $lead->email }}</span>@endif
                                    </div>
                                </div>
                            </td>
                            <td data-label="Comment" class="lead-comment-cell">
                                @if ($lead->comment)
                                    <div>
                                        <div class="clamp-2" title="{{ $lead->comment }}">{{ $lead->comment }}</div>
                                        <div style="font-size:var(--fs-2xs);color:var(--faint);margin-top:2px;white-space:nowrap">{{ $lead->commenter?->name ?? 'Removed staff' }} · {{ Format::dateTime($lead->commented_at) }}</div>
                                    </div>
                                @else
                                    <span style="font-size:var(--fs-xs);color:var(--faint)">—</span>
                                @endif
                            </td>
                            <td data-label="Interested in" class="lead-interest">
                                <div>
                                    <div class="clamp-2" title="{{ $lead->course_interest }}">{{ $lead->course_interest ?? '—' }}</div>
                                    <x-ui.pill :tone="match ($lead->source) { 'instagram' => 'orange', 'manual' => 'cancelled', default => 'iris' }" style="margin-top:4px">{{ ucfirst($lead->source) }}</x-ui.pill>
                                </div>
                            </td>
                            <td data-label="Received" class="tnum" style="white-space:nowrap" title="{{ Format::dateTime($lead->created_at) }}">
                                <div>
                                    <div>{{ Format::date($lead->created_at) }}</div>
                                    <div style="font-size:var(--fs-2xs);color:var(--faint)">{{ $lead->created_at->diffForHumans() }}</div>
                                </div>
                            </td>
                            <td data-label="Assigned to">
                                @if ($lead->assignee)
                                    <div class="lead-person">
                                        <x-ui.avatar :name="$lead->assignee->name" :size="26" />
                                        <div>
                                            <div>{{ $lead->assignee->name }}</div>
                                            @if ($lead->assigned_at)
                                                <div class="tnum" style="font-size:var(--fs-2xs);color:var(--muted)">{{ Format::dateTime($lead->assigned_at) }}</div>
                                            @endif
                                        </div>
                                    </div>
                                @else
                                    <x-ui.pill tone="cancelled">Unassigned</x-ui.pill>
                                @endif
                            </td>
                            <td data-label="Contacted by">
                                @if ($lead->contacter)
                                    <div class="lead-person">
                                        <x-ui.avatar :name="$lead->contacter->name" :size="26" variant="orange" />
                                        <div>
                                            <div style="font-weight:600">{{ $lead->contacter->name }}</div>
                                            <div class="tnum" style="font-size:var(--fs-2xs);color:var(--muted)">{{ Format::dateTime($lead->contacted_at) }}</div>
                                        </div>
                                    </div>
                                @else
                                    <span style="font-size:var(--fs-xs);color:var(--faint)">Not yet</span>
                                @endif
                            </td>
                            <td data-label="Stage">
                                <x-ui.pill :tone="$tones[$lead->stage] ?? 'iris'" :dot="true">{{ $lead->stageLabel() }}</x-ui.pill>
                            </td>
                        </tr>
                    @empty
                        <x-ui.table-empty :cols="7" target="q,setTab,setOwner,owner">No leads here.</x-ui.table-empty>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($leads->hasPages())
            <div style="padding:14px 18px;border-top:1px solid var(--border)">
                {{ $leads->links() }}
            </div>
        @endif
    </div>
</div>
