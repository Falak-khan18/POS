<?php

use App\Models\Lead;
use App\Models\Setting;
use App\Models\User;
use App\Services\Audit;
use App\Services\LeadRotation;
use App\Support\Format;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * Leads: enquiries and where each one stands.
 *
 * One tab per step of the work (Lead::TABS). A lead lands on New, Unread, and is
 * moved along by hand: first to Contacted, and from there to any other stage.
 *
 * Staff see the leads assigned to them, plus the earlier leads nobody has been
 * given yet; the first to move one of those takes it. `leads.all` sees everyone's, along with
 * who each lead is assigned to, and can hand a lead to somebody else. Everyone
 * sees when a lead was assigned, and who contacted it (first moved it out of
 * Initial) and when.
 */
new class extends Component {
    use WithPagination;

    public string $tab = 'unread';

    public string $q = '';

    /** '' everything visible, 'none' unassigned, 'mine' (staff), or a user id (leads.all). */
    public string $owner = '';

    /** How far back to look, by when a lead came in: '' any time, or a key of PERIODS. */
    public string $period = '';

    public const PERIODS = Lead::PERIODS;

    // ---- Add form -----------------------------------------------------------
    public bool $formOpen = false;

    public string $fName = '';

    public string $fPhone = '';

    public string $fEmail = '';

    public string $fCourse = '';

    public string $fNotes = '';

    public string $formError = '';

    // ---- Share equally ------------------------------------------------------
    public bool $shareOpen = false;

    /** Ids of the people the unassigned leads are shared between. */
    public array $sharePeople = [];

    /** Whether won, closed, not interested and not eligible leads are shared too. */
    public bool $shareFinished = true;

    // ---- News for earlier leads ---------------------------------------------
    public bool $newsOpen = false;

    public string $newsText = '';

    public function setTab(string $tab): void
    {
        if (Lead::tabLabel($tab) !== null) {
            $this->tab = $tab;
            $this->resetPage();
        }
    }

    public function updatedQ(): void
    {
        $this->resetPage();
    }

    public function updatedOwner(): void
    {
        $this->resetPage();
    }

    public function updatedPeriod(): void
    {
        $this->resetPage();
    }

    public function newLead(): void
    {
        abort_unless(auth()->user()->can('leads.manage'), 403);
        $this->reset('fName', 'fPhone', 'fEmail', 'fCourse', 'fNotes', 'formError');
        $this->formOpen = true;
    }

    public function save(): void
    {
        abort_unless(auth()->user()->can('leads.manage'), 403);

        if (trim($this->fName) === '') {
            $this->formError = 'A lead needs a name.';

            return;
        }

        $name = trim($this->fName);
        $user = auth()->user();

        // Whoever adds a lead keeps it. The exception is someone who oversees
        // leads without taking a turn at them: theirs goes into the rotation.
        $assignment = $user->can('leads.all') && ! $user->receives_leads
            ? app(LeadRotation::class)->forNewLead()
            : ['assigned_to' => $user->id];

        Lead::create([
            'name' => $name,
            'phone' => trim($this->fPhone) ?: null,
            'email' => trim($this->fEmail) ?: null,
            'course_interest' => trim($this->fCourse) ?: null,
            'notes' => trim($this->fNotes) ?: null,
            'source' => 'manual',
            'stage' => 'unread',
            'stage_changed_at' => now(),
            'created_by' => $user->id,
            ...$assignment,
        ]);

        $this->formOpen = false;
        $this->tab = 'unread';
        $this->dispatch('bbt-toast', tone: 'ok', title: 'Lead added', msg: $name.' is in New.');
    }

    public function move(int $id, string $stage): void
    {
        abort_unless(auth()->user()->can('leads.manage'), 403);
        abort_unless(isset(Lead::STAGES[$stage]), 422);

        $lead = Lead::visibleTo(auth()->user())->findOrFail($id);
        if ($lead->stage === $stage) {
            return;
        }
        if (! $lead->canMoveTo($stage)) {
            $this->dispatch('bbt-toast', tone: 'warn', title: $lead->name, msg: 'Move it to Contacted first, then to '.Lead::STAGES[$stage].'.');

            return;
        }

        // Moving a lead out of Initial (Unread) notes this login
        // as having contacted it (see Lead::booted), which is not always the
        // person it is assigned to.
        $changes = ['stage' => $stage, 'stage_changed_at' => now()];
        // An earlier lead nobody had been given belongs to whoever works it
        // first, so it leaves everyone else's list.
        if ($lead->assigned_to === null && ! auth()->user()->can('leads.all')) {
            $changes['assigned_to'] = auth()->id();
        }

        $lead->update($changes);

        $this->dispatch('bbt-toast', tone: 'ok', title: $lead->name, msg: 'Moved to '.Lead::STAGES[$stage].'.'
            .(in_array($stage, Lead::TABS['closed'][1], true) && blank($lead->comment) ? ' Add a comment to say why.' : ''));
    }

    /**
     * The WhatsApp button was pressed: the link has opened WhatsApp with the
     * message typed. A lead still in Initial (Unread) counts as contacted now,
     * by whoever pressed it; one further along stays where it is, followed up.
     */
    public function whatsappOpened(int $id): void
    {
        $lead = Lead::visibleTo(auth()->user())->findOrFail($id);
        if ($lead->stage === 'unread') {
            $this->move($id, 'contacted');
        } else {
            $lead->update(['followed_up_at' => now()]);
        }
    }

    /** Followed up some other way, such as a call: off the Follow up now list. */
    public function followedUp(int $id): void
    {
        abort_unless(auth()->user()->can('leads.manage'), 403);

        $lead = Lead::visibleTo(auth()->user())->findOrFail($id);
        $lead->update(['followed_up_at' => now()]);
        $this->dispatch('bbt-toast', tone: 'ok', title: $lead->name, msg: 'Marked as followed up.');
    }

    public function openNews(): void
    {
        $this->authorizeShare();
        $this->resetErrorBag();
        $this->newsText = (string) Setting::current()->lead_news_message;
        $this->newsOpen = true;
    }

    /** Put the earlier leads on the Follow up now list, with this message to send them. */
    public function announceNews(): void
    {
        $this->authorizeShare();
        $text = mb_substr(trim($this->newsText), 0, 2000);
        if ($text === '') {
            $this->addError('newsText', 'Write the message to send first.');

            return;
        }

        Setting::current()->update(['lead_news_message' => $text, 'lead_news_at' => now()]);
        Audit::record('News announced to earlier leads', auth()->user(), [
            'subject_label' => 'Leads', 'field' => 'lead_news_message', 'context' => ['message' => $text],
        ]);

        $this->newsOpen = false;
        $this->setTab(Lead::DUE_TAB);
        $this->dispatch('bbt-toast', tone: 'ok', title: 'News is ready to send', msg: 'Earlier leads are in '.Lead::DUE_LABEL.'.');
    }

    /** Stop sending the news; the list goes back to leads left quiet. */
    public function stopNews(): void
    {
        $this->authorizeShare();
        Setting::current()->update(['lead_news_message' => null, 'lead_news_at' => null]);
        Audit::record('News to earlier leads stopped', auth()->user(), ['subject_label' => 'Leads', 'field' => 'lead_news_message']);
        $this->newsOpen = false;
        $this->dispatch('bbt-toast', tone: 'ok', title: 'News stopped', msg: 'It is no longer offered to leads.');
    }

    /** Write, change or clear the lead's comment. */
    public function saveComment(int $id, string $text): void
    {
        abort_unless(auth()->user()->can('leads.manage'), 403);

        $lead = Lead::visibleTo(auth()->user())->findOrFail($id);
        $text = mb_substr(trim($text), 0, 1000);

        if ($text === (string) $lead->comment) {
            return;
        }

        $lead->update($text === ''
            ? ['comment' => null, 'commented_by' => null, 'commented_at' => null]
            : ['comment' => $text, 'commented_by' => auth()->id(), 'commented_at' => now()]);

        $this->dispatch('bbt-toast', tone: 'ok', title: $lead->name, msg: $text === '' ? 'Comment removed.' : 'Comment saved.');
    }

    /** Hand a lead to somebody else, or to nobody. */
    public function assign(int $id, string $userId): void
    {
        abort_unless(auth()->user()->can('leads.manage') && auth()->user()->can('leads.all'), 403);

        $lead = Lead::findOrFail($id);
        $to = $userId === '' ? null : User::where('is_active', true)->findOrFail((int) $userId);
        $lead->update(['assigned_to' => $to?->id]);

        $this->dispatch('bbt-toast', tone: 'ok', title: $lead->name,
            msg: $to ? 'Assigned to '.$to->name.'.' : 'No longer assigned to anyone.');
    }

    /** Ask who to share the unassigned leads between: everyone who gets leads, to start with. */
    public function openShare(LeadRotation $rotation): void
    {
        $this->authorizeShare();
        $this->sharePeople = $rotation->members()->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->shareFinished = true;
        $this->shareOpen = true;
    }

    /** Share every unassigned lead equally between the people ticked. */
    public function shareEqually(LeadRotation $rotation): void
    {
        $this->authorizeShare();

        $people = $rotation->members()->whereIn('id', array_map('intval', $this->sharePeople));
        if ($people->isEmpty()) {
            return;
        }

        $given = $rotation->shareOut($this->shareable(), $people);
        $this->shareOpen = false;

        if ($given) {
            Audit::record('Unassigned leads shared out', auth()->user(), [
                'subject_label' => array_sum($given).' leads',
                'field' => 'assigned_to',
                'context' => ['leads' => array_sum($given), 'given' => $given],
            ]);
        }

        $this->resetPage();
        $this->dispatch('bbt-toast', tone: $given ? 'ok' : 'warn',
            title: $given ? number_format(array_sum($given)).' leads shared out' : 'Nothing to share',
            msg: $given
                ? collect($given)->map(fn ($n, $name) => "{$name} {$n}")->implode(', ').'.'
                : 'Every lead is already assigned.');
    }

    private function authorizeShare(): void
    {
        abort_unless(auth()->user()->can('leads.manage') && auth()->user()->can('leads.all'), 403);
    }

    private function shareable(): Builder
    {
        return Lead::whereNull('assigned_to')->when(! $this->shareFinished, fn ($q) => $q->open());
    }

    public function with(): array
    {
        $term = trim($this->q);
        $user = auth()->user();
        $seeAll = $user->can('leads.all');

        // Everyone a lead can be handed to: whoever can open this page.
        $staff = $seeAll
            ? User::where('is_active', true)
                ->whereHas('role.permissions', fn ($q) => $q->where('permission_key', 'leads.manage'))
                ->orderBy('name')->get(['id', 'name'])
            : collect();

        $mine = fn () => Lead::filteredFor($user, $this->owner, $this->period);

        $counts = $mine()->selectRaw('stage, count(*) as n')->groupBy('stage')->pluck('n', 'stage');
        $tabCounts = collect(Lead::TABS)->map(fn ($t) => (int) $counts->only($t[1])->sum());

        $leads = $mine()->inTab($this->tab)
            ->with(['assignee:id,name', 'contacter:id,name,shift_start,shift_end,shift_days', 'commenter:id,name'])
            ->search($term)
            ->latest()
            ->paginate(50);

        $settings = Setting::current();

        return [
            'waTemplate' => $settings->leadWhatsappMessage(), 'institute' => (string) $settings->name,
            'waFrom' => $settings->leadWhatsappNumberLocal(),
            'followUpTemplate' => Setting::DEFAULT_LEAD_FOLLOW_UP,
            'news' => $settings->lead_news_message, 'newsAt' => $settings->lead_news_at,
            'dueCount' => $mine()->inTab(Lead::DUE_TAB)->count(),
            'leads' => $leads, 'tabCounts' => $tabCounts, 'total' => (int) $counts->sum(),
            'seeAll' => $seeAll, 'staff' => $staff,
            'unassigned' => $seeAll ? Lead::whereNull('assigned_to')->count() : 0,
            'shareCount' => $seeAll && $this->shareOpen ? $this->shareable()->count() : 0,
            'shareMembers' => $seeAll && $this->shareOpen ? app(LeadRotation::class)->members() : collect(),
            // Nobody has contacted a lead that is still unread.
            'showContacted' => $this->tab !== 'unread',
            // How long each lead waited, from reaching someone's list to being contacted.
            'showResponse' => $this->tab !== 'unread',
        ];
    }
}; ?>

<div class="container-app anim-fade">
    <div style="display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;margin-bottom:18px">
        <div>
            <h1 style="font-size:var(--fs-xl);font-weight:800;color:var(--ink);margin:0;letter-spacing:-.01em">Leads</h1>
            <div class="tnum" style="font-size:var(--fs-sm);color:var(--muted);margin-top:3px">{{ number_format($total) }} {{ $seeAll ? 'total' : 'yours and earlier shared leads' }}</div>
        </div>
        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
            <div class="search" style="width:300px;max-width:100%">
                <x-icon name="search" :size="15" />
                <input wire:model.live.debounce.200ms="q" placeholder="Search name, phone, course…" class="input">
            </div>
            @if ($seeAll)
                <select class="select" wire:model.live="owner" style="width:auto;min-width:170px" title="Whose leads to show">
                    <option value="">Everyone's leads</option>
                    @foreach ($staff as $person)
                        <option value="{{ $person->id }}">{{ $person->name }}</option>
                    @endforeach
                    <option value="none">Not assigned</option>
                </select>
            @else
                <select class="select" wire:model.live="owner" style="width:auto;min-width:170px" title="Which leads to show">
                    <option value="">My leads and earlier leads</option>
                    <option value="mine">Only mine</option>
                    <option value="none">Only earlier leads</option>
                </select>
            @endif
            <select class="select" wire:model.live="period" style="width:auto;min-width:140px" title="Sort by">
                <option value="">Sort by</option>
                @foreach ($this::PERIODS as $key => $label)
                    <option value="{{ $key }}">{{ $label }}</option>
                @endforeach
            </select>
            <x-ui.busy target="q,owner,period" label="Searching…" />
            @if ($seeAll && $unassigned > 0)
                <button class="btn btn-ghost" wire:click="openShare" title="Share the leads nobody has been given"><x-icon name="users" :size="16" />Share equally <span class="tnum" style="opacity:.65">{{ number_format($unassigned) }}</span></button>
            @endif
            @if ($seeAll)
                <button class="btn btn-ghost" wire:click="openNews" title="Tell earlier leads about a new course, batch or discount"><x-icon name="plus" :size="16" />Announce news</button>
            @endif
            {{-- The leads in this tab, with the search and filters above. --}}
            <a href="{{ route('leads.export', array_filter(['tab' => $tab, 'q' => trim($q), 'owner' => $owner, 'period' => $period], fn ($v) => $v !== '')) }}"
               class="btn btn-ghost" title="Download the leads in this tab, with the search and filters you have chosen">
                <x-icon name="download" :size="16" />Export CSV
            </a>
            <button class="btn btn-accent" wire:click="newLead"><x-icon name="plus" :size="16" />Add lead</button>
        </div>
    </div>

    <div style="display:flex;gap:8px;margin-bottom:16px;flex-wrap:wrap">
        <button wire:click="setTab('{{ Lead::DUE_TAB }}')" data-tab="{{ Lead::DUE_TAB }}"
                class="btn btn-sm lead-tab {{ $tab === Lead::DUE_TAB ? 'is-active' : '' }}"
                title="Follow-up leads left quiet for {{ Lead::FOLLOW_UP_DAYS }} days, and earlier leads who have not been told the latest news">
            {{ Lead::DUE_LABEL }}
            <span class="tnum" style="opacity:.65;margin-left:4px">{{ number_format($dueCount) }}</span>
        </button>
        @foreach (Lead::TABS as $key => [$label])
            <button wire:click="setTab('{{ $key }}')" data-tab="{{ $key }}"
                    class="btn btn-sm lead-tab {{ $tab === $key ? 'is-active' : '' }}">
                {{ $label }}
                <span class="tnum" style="opacity:.65;margin-left:4px">{{ number_format($tabCounts[$key]) }}</span>
            </button>
        @endforeach
    </div>

    <div class="panel scroll-x" wire:loading.class="is-busy" wire:target="q,setTab,owner,period,gotoPage,nextPage,previousPage">
        @if ($leads->isEmpty())
            <div class="empty-state" style="padding:40px">
                {{ $q !== '' ? 'No leads match that search.' : 'No leads in '.Lead::tabLabel($tab).($period !== '' ? ' for '.strtolower($this::PERIODS[$period] ?? '') : '').'.' }}
            </div>
        @else
            <table class="table table-cards">
                <thead>
                    <tr>
                        <th>Lead</th>
                        <th>Comment</th>
                        <th>Contact</th>
                        <th>Interested in</th>
                        <th>Source</th>
                        <th>Received</th>
                        @if ($seeAll)<th>Assigned to</th>@endif
                        @if ($showContacted)<th>Contacted by</th>@endif
                        @if ($showResponse)<th>Time to contact</th>@endif
                        <th>Stage</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($leads as $lead)
                        <tr wire:key="lead-{{ $lead->id }}">
                            <td data-label="Lead">
                                <div>
                                    <div style="font-weight:700;color:var(--ink)">{{ $lead->name }}</div>
                                    @if ($seeAll && $lead->assigned_to === null && $lead->queued_at)
                                        <x-ui.pill tone="unpaid" style="margin-top:3px" title="Came in while nobody was on shift. Goes to whoever comes on shift first.">Waiting for shift</x-ui.pill>
                                    @endif
                                    @if (! $seeAll && $lead->assigned_to === null)
                                        <x-ui.pill tone="cancelled" style="margin-top:3px" title="From before the rotation. Moving it makes it yours.">Earlier lead</x-ui.pill>
                                    @endif
                                    @if ($lead->notes)
                                        <div class="clamp-2" style="font-size:var(--fs-2xs);color:var(--muted);margin-top:2px" title="{{ $lead->notes }}">{{ \Illuminate\Support\Str::limit($lead->notes, 70) }}</div>
                                    @endif
                                </div>
                            </td>
                            <td data-label="Comment" class="lead-comment-cell">
                                <div style="width:100%">
                                    <textarea class="input lead-comment" rows="2" maxlength="1000"
                                              placeholder="Add a comment…"
                                              wire:key="comment-{{ $lead->id }}-{{ optional($lead->commented_at)->timestamp }}"
                                              wire:change="saveComment({{ $lead->id }}, $event.target.value)">{{ $lead->comment }}</textarea>
                                    @if ($lead->comment && $lead->commenter)
                                        <div style="font-size:var(--fs-2xs);color:var(--faint);margin-top:3px;white-space:nowrap">
                                            {{ $lead->commenter->name }} · {{ Format::dateTime($lead->commented_at) }}
                                        </div>
                                    @endif
                                </div>
                            </td>
                            <td data-label="Contact" class="tnum">
                                <div>
                                    <div style="white-space:nowrap">{{ $lead->phone ?? '—' }}</div>
                                    @if ($lead->email)<div style="font-size:var(--fs-2xs);color:var(--muted);word-break:break-all">{{ $lead->email }}</div>@endif
                                    @php $waUrl = $lead->whatsappUrl($tab !== Lead::DUE_TAB ? $waTemplate : ($news && $lead->awaitsNews($newsAt) ? $news : $followUpTemplate), $institute, auth()->user()->name); @endphp
                                    @if ($waUrl)
                                        {{-- Opens WhatsApp with the message typed; staff press Send there. WhatsApp Web on a PC, the app on a phone. --}}
                                        <a href="{{ $waUrl }}" target="_blank" rel="noopener" class="btn btn-sm btn-whatsapp"
                                           data-web="{{ Lead::whatsappWebUrl($waUrl) }}"
                                           @click="if (! /Android|iPhone|iPad|Mobile/i.test(navigator.userAgent)) $el.href = $el.dataset.web; $wire.whatsappOpened({{ $lead->id }})"
                                           title="{{ ($waFrom ? 'Send from '.$waFrom.': check that is the WhatsApp open on this device. ' : '').($lead->stage === 'unread' ? 'Opens your WhatsApp with the message typed and moves the lead to Contacted under your name' : 'Opens your WhatsApp with the message typed') }}">
                                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M17.47 14.38c-.3-.15-1.76-.87-2.03-.97-.27-.1-.47-.15-.67.15-.2.3-.77.97-.94 1.17-.17.2-.35.22-.65.07-.3-.15-1.26-.46-2.4-1.48-.89-.79-1.49-1.77-1.66-2.07-.17-.3-.02-.46.13-.61.13-.13.3-.35.45-.52.15-.17.2-.3.3-.5.1-.2.05-.37-.02-.52-.08-.15-.67-1.62-.92-2.22-.24-.58-.49-.5-.67-.51h-.57c-.2 0-.52.07-.8.37-.27.3-1.04 1.02-1.04 2.48s1.07 2.88 1.21 3.08c.15.2 2.1 3.2 5.08 4.49.71.31 1.27.49 1.7.63.71.23 1.36.2 1.88.12.57-.09 1.76-.72 2-1.41.25-.7.25-1.29.17-1.41-.07-.13-.27-.2-.57-.35zM12.05 21.5h-.01a9.4 9.4 0 0 1-4.8-1.31l-.34-.2-3.57.94.95-3.48-.22-.36a9.4 9.4 0 0 1-1.44-5.02c0-5.2 4.24-9.44 9.44-9.44a9.38 9.38 0 0 1 9.43 9.45c0 5.2-4.23 9.43-9.44 9.43zm8.03-17.47A11.3 11.3 0 0 0 12.05.7C5.79.7.7 5.79.7 12.05c0 2 .52 3.95 1.52 5.67L.6 23.3l5.72-1.5a11.3 11.3 0 0 0 5.72 1.46h.01c6.26 0 11.35-5.09 11.35-11.35 0-3.03-1.18-5.88-3.32-8.02z"/></svg>
                                            WhatsApp
                                        </a>
                                        @if ($waFrom)<div class="tnum" style="font-size:var(--fs-2xs);color:var(--muted);margin-top:3px;white-space:nowrap">from {{ $waFrom }}</div>@endif
                                    @endif
                                    @if ($tab === Lead::DUE_TAB)
                                        <button class="btn btn-sm btn-ghost" style="margin-top:4px" wire:click="followedUp({{ $lead->id }})" title="Called them, or reached them another way">Followed up</button>
                                    @endif
                                    @if ($lead->followed_up_at)
                                        <div style="font-size:var(--fs-2xs);color:var(--muted);margin-top:3px;white-space:nowrap">Followed up {{ Format::dateTime($lead->followed_up_at) }}</div>
                                    @endif
                                </div>
                            </td>
                            <td data-label="Interested in" class="lead-interest">{{ $lead->course_interest ?? '—' }}</td>
                            <td data-label="Source"><x-ui.pill :tone="match ($lead->source) { 'instagram' => 'orange', 'manual' => 'cancelled', default => 'iris' }">{{ ucfirst($lead->source) }}</x-ui.pill></td>
                            <td data-label="Received" class="tnum" style="white-space:nowrap">
                                <div>
                                    <div>{{ Format::date($lead->created_at) }}</div>
                                    {{-- Staff have no Assigned column, so when it reached them shows here. --}}
                                    @if (! $seeAll && $lead->assigned_to && $lead->assigned_at)
                                        <div style="font-size:var(--fs-2xs);color:var(--muted);margin-top:2px">Assigned {{ Format::dateTime($lead->assigned_at) }}</div>
                                    @endif
                                </div>
                            </td>
                            @if ($seeAll)
                                <td data-label="Assigned to">
                                    <select class="select lead-stage" wire:change="assign({{ $lead->id }}, $event.target.value)">
                                        <option value="">Nobody</option>
                                        {{-- Somebody deactivated since still has to show as the owner. --}}
                                        @if ($lead->assignee && ! $staff->contains('id', $lead->assigned_to))
                                            <option value="{{ $lead->assigned_to }}" selected disabled>{{ $lead->assignee->name }}</option>
                                        @endif
                                        @foreach ($staff as $person)
                                            <option value="{{ $person->id }}" @selected($lead->assigned_to === $person->id)>{{ $person->name }}</option>
                                        @endforeach
                                    </select>
                                    @if ($lead->assigned_to && $lead->assigned_at)
                                        <div class="tnum" style="font-size:var(--fs-2xs);color:var(--muted);margin-top:4px;white-space:nowrap">{{ Format::dateTime($lead->assigned_at) }}</div>
                                    @endif
                                </td>
                            @endif
                            @if ($showContacted)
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
                            @endif
                            @if ($showResponse)
                                {{-- Blank if it was handed on after being contacted: that gap means nothing. --}}
                                @php
                                    // Counted from the start of the contacter's shift, as their average is.
                                    $seconds = $lead->waitSeconds();
                                    $gap = $seconds === null ? '' : Format::duration($seconds);
                                    $waited = $seconds === null ? null : intdiv($seconds, 60);
                                @endphp
                                <td data-label="Time to contact" class="tnum" style="white-space:nowrap">
                                    {{-- Green within 15 minutes, amber within the hour, red after that. --}}
                                    @if ($waited === null)
                                        —
                                    @else
                                        <x-ui.pill :tone="Lead::contactTone($waited)">{{ $gap }}</x-ui.pill>
                                    @endif
                                </td>
                            @endif
                            <td data-label="Stage">
                                <select class="select lead-stage" wire:change="move({{ $lead->id }}, $event.target.value)">
                                    @foreach (Lead::TABS as [$group, $stages])
                                        <optgroup label="{{ $group }}">
                                            @foreach ($stages as $key)
                                                <option value="{{ $key }}" @selected($lead->stage === $key) @disabled(! $lead->canMoveTo($key))>{{ Lead::STAGES[$key] }}</option>
                                            @endforeach
                                        </optgroup>
                                    @endforeach
                                </select>
                                {{-- Whether Meta has been told how this lead turned out. --}}
                                @if ($seeAll && isset(\App\Console\Commands\ReportLeadsToMeta::EVENTS[$lead->stage]) && \App\Console\Commands\ReportLeadsToMeta::metaLeadId($lead))
                                    <div style="font-size:var(--fs-2xs);margin-top:4px;white-space:nowrap">
                                        @if ($lead->meta_reported_stage === $lead->stage)
                                            <span style="color:var(--muted)" title="{{ Format::dateTime($lead->meta_reported_at) }}">Sent to Meta</span>
                                        @elseif ($lead->meta_report_error)
                                            <span style="color:var(--over);font-weight:600" title="{{ $lead->meta_report_error }}">Meta refused, retrying</span>
                                        @else
                                            <span style="color:var(--muted)">Sending to Meta…</span>
                                        @endif
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @if ($leads->hasPages())
                <div style="padding:14px 18px;border-top:1px solid var(--border)">
                    {{ $leads->links() }}
                </div>
            @endif
        @endif
    </div>

    {{-- News to tell earlier leads --}}
    @if ($seeAll && $newsOpen)
        <div class="drawer-backdrop" style="z-index:90" wire:click="$set('newsOpen', false)"></div>
        <div style="position:fixed;z-index:91;inset:0;display:flex;align-items:center;justify-content:center;padding:24px;pointer-events:none">
            <div class="card" style="width:100%;max-width:520px;max-height:100%;overflow:auto;pointer-events:auto;padding:0">
                <div style="padding:20px 22px;border-bottom:1px solid var(--border);background:var(--surface2)">
                    <div style="font-size:var(--fs-md);font-weight:800;color:var(--ink)">Announce news to earlier leads</div>
                </div>
                <div style="padding:20px 22px;font-size:var(--fs-sm);color:var(--ink2);line-height:1.6">
                    <label class="label" for="lead-news">Message</label>
                    <textarea id="lead-news" class="input" rows="6" maxlength="2000" wire:model="newsText" placeholder="Assalam o Alaikum {name}! A new batch is starting at {institute}…"></textarea>
                    @error('newsText')<div style="font-size:var(--fs-xs);color:var(--over);margin-top:6px">{{ $message }}</div>@enderror
                    <div style="margin-top:10px;font-size:var(--fs-xs);color:var(--muted)">
                        Every lead in Follow-up or marked Not eligible goes on the {{ Lead::DUE_LABEL }} list of whoever it is assigned to, with this message typed in WhatsApp. Nothing is sent until they press Send.
                        <b>{name}</b>, <b>{course}</b>, <b>{institute}</b> and <b>{officer}</b> are filled in.
                    </div>
                </div>
                <div style="display:flex;gap:8px;padding:16px 22px;border-top:1px solid var(--border);background:var(--surface2)">
                    <button class="btn btn-ghost" wire:click="$set('newsOpen', false)">Cancel</button>
                    @if ($newsAt)<button class="btn btn-ghost" wire:click="stopNews">Stop current news</button>@endif
                    <button class="btn btn-accent" style="margin-left:auto" wire:click="announceNews" wire:loading.attr="disabled">Announce</button>
                </div>
            </div>
        </div>
    @endif

    {{-- Sharing the unassigned leads out equally --}}
    @if ($seeAll && $shareOpen)
        @php $picked = $shareMembers->whereIn('id', array_map('intval', $sharePeople))->count(); @endphp
        <div class="drawer-backdrop" style="z-index:90" wire:click="$set('shareOpen', false)"></div>
        <div style="position:fixed;z-index:91;inset:0;display:flex;align-items:center;justify-content:center;padding:24px;pointer-events:none">
            <div class="card" style="width:100%;max-width:470px;max-height:100%;overflow:auto;pointer-events:auto;padding:0">
                <div style="padding:20px 22px;border-bottom:1px solid var(--border);background:var(--surface2)">
                    <div style="font-size:var(--fs-md);font-weight:800;color:var(--ink)">Share unassigned leads equally</div>
                </div>
                <div style="padding:20px 22px;font-size:var(--fs-sm);color:var(--ink2);line-height:1.6">
                    @if ($shareMembers->isEmpty())
                        <div style="color:var(--due)">Nobody gets leads right now. Switch people on under “Gets leads” on the super admin Staff page first.</div>
                    @else
                        <div style="margin-bottom:10px">Share between:</div>
                        @foreach ($shareMembers as $person)
                            <label wire:key="share-{{ $person->id }}" style="display:flex;align-items:center;gap:10px;padding:6px 0;cursor:pointer">
                                <input type="checkbox" value="{{ $person->id }}" wire:model.live="sharePeople">
                                <span style="font-weight:600;color:var(--ink)">{{ $person->name }}</span>
                            </label>
                        @endforeach
                        <label style="display:flex;align-items:center;gap:10px;padding:12px 0 0;margin-top:8px;border-top:1px solid var(--border);cursor:pointer">
                            <input type="checkbox" wire:model.live="shareFinished">
                            <span>Include finished leads (won, closed, not interested, not eligible)</span>
                        </label>
                        <div class="tnum" style="margin-top:14px">
                            @if ($picked === 0)
                                Tick at least one person.
                            @else
                                <b>{{ number_format($shareCount) }}</b> {{ \Illuminate\Support\Str::plural('lead', $shareCount) }} between {{ $picked }}:
                                <b>{{ number_format(intdiv($shareCount, $picked)) }}{{ $shareCount % $picked ? ' or '.number_format(intdiv($shareCount, $picked) + 1) : '' }}</b> each.
                            @endif
                        </div>
                        <div style="margin-top:6px;font-size:var(--fs-xs);color:var(--muted)">Leads already assigned stay where they are. This cannot be undone in one go.</div>
                    @endif
                </div>
                <div style="display:flex;gap:8px;padding:16px 22px;border-top:1px solid var(--border);background:var(--surface2)">
                    <button class="btn btn-ghost" wire:click="$set('shareOpen', false)">Cancel</button>
                    <button class="btn btn-accent" style="margin-left:auto" wire:click="shareEqually" wire:loading.attr="disabled" @disabled($picked === 0 || $shareCount === 0)>Share equally</button>
                </div>
            </div>
        </div>
    @endif

    <div x-data="{ open: @entangle('formOpen') }">
        <template x-if="open">
            <div>
                <div class="drawer-backdrop" @click="open=false"></div>
                <div class="drawer">
                    <div class="drawer-head">
                        <div class="drawer-head-icon"><x-icon name="users" :size="19" /></div>
                        <div class="drawer-head-text">
                            <div class="drawer-head-title">Add lead</div>
                            <div class="drawer-head-sub">It starts in New.</div>
                        </div>
                        <button class="btn-icon" @click="open=false"><x-icon name="x" :size="18" /></button>
                    </div>

                    <div class="drawer-body">
                        @if ($formError)
                            <div style="padding:11px 14px;background:var(--over-bg);border:1px solid var(--over-br);border-radius:11px;font-size:var(--fs-xs);color:var(--over);font-weight:600;margin-bottom:16px">
                                {{ $formError }}
                            </div>
                        @endif

                        <label class="label">Name</label>
                        <input wire:model="fName" class="input" style="margin-bottom:14px">

                        <div class="grid-2" style="margin-bottom:14px">
                            <div>
                                <label class="label">Phone</label>
                                <input wire:model="fPhone" class="input tnum">
                            </div>
                            <div>
                                <label class="label">Email</label>
                                <input type="email" wire:model="fEmail" class="input">
                            </div>
                        </div>

                        <label class="label">Interested in</label>
                        <input wire:model="fCourse" class="input" placeholder="Course or topic" style="margin-bottom:14px">

                        <label class="label">Notes</label>
                        <textarea wire:model="fNotes" class="input" rows="3"></textarea>
                    </div>

                    <div class="drawer-foot">
                        <button class="btn btn-ghost" @click="open=false">Cancel</button>
                        <button class="btn btn-accent" style="margin-left:auto" wire:click="save">Add lead</button>
                    </div>
                </div>
            </div>
        </template>
    </div>
</div>
