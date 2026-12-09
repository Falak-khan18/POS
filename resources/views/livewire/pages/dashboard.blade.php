<?php

use App\Models\Admission;
use App\Models\LeadContactAverage;
use App\Models\User;
use App\Services\LeadContactTimes;
use App\Services\LeadRotation;
use App\Services\Ledger;
use App\Support\Clock;
use App\Support\Format;
use Livewire\Volt\Component;

new class extends Component {
    /** Whose daily time-to-contact history is shown: 0 for the viewer's own. */
    public int $contactFor = 0;

    /** How many days of that history are shown. */
    public int $contactDays = 14;

    /** Clicking the person already selected goes back to the viewer's own. */
    public function showContactFor(int $userId): void
    {
        abort_unless(auth()->user()->can('leads.all'), 403);
        $this->contactFor = $this->contactFor === $userId ? 0 : $userId;
        $this->contactDays = 14;
    }

    public function moreContactDays(): void
    {
        $this->contactDays = min(365, $this->contactDays + 30);
    }

    /**
     * Average time to contact a lead: the viewer's own (today, the last 7 and
     * 30 days, and day by day), and for `leads.all` everyone's side by side.
     * Read from lead_contact_averages, which is kept up to date as leads are
     * contacted (see App\Services\LeadContactTimes).
     */
    private function contactTimes(User $user): ?array
    {
        $seeAll = $user->can('leads.all');
        if (! $user->can('leads.manage')) {
            return null;
        }

        $today = Clock::now()->startOfDay();
        $since30 = $today->copy()->subDays(29)->format('Y-m-d');
        $since7 = $today->copy()->subDays(6)->format('Y-m-d');
        $todayKey = $today->format('Y-m-d');

        $summary = function ($rows) use ($since7, $todayKey) {
            return [
                'today' => LeadContactTimes::combine($rows->filter(fn ($r) => $r->date->format('Y-m-d') === $todayKey)),
                'week' => LeadContactTimes::combine($rows->filter(fn ($r) => $r->date->format('Y-m-d') >= $since7)),
                'month' => LeadContactTimes::combine($rows),
            ];
        };

        $recent = LeadContactAverage::whereDate('date', '>=', $since30)->get();

        $team = null;
        if ($seeAll) {
            $ids = app(LeadRotation::class)->members()->pluck('id')
                ->merge($recent->pluck('user_id'))->unique();
            $team = User::withTrashed()->whereIn('id', $ids)->orderBy('name')->get(['id', 'name'])
                ->map(fn (User $u) => ['user' => $u] + $summary($recent->where('user_id', $u->id)));
        }

        $forId = $seeAll && $this->contactFor ? $this->contactFor : $user->id;
        $forName = $forId === $user->id ? null : User::withTrashed()->find($forId)?->name;

        // Someone who neither gets leads nor has contacted any has nothing to show.
        $hasOwn = $user->receives_leads || LeadContactAverage::where('user_id', $user->id)->exists();
        if (! $hasOwn && ! $seeAll) {
            return null;
        }

        $historyQuery = LeadContactAverage::where('user_id', $forId);

        return [
            'own' => $hasOwn ? $summary($recent->where('user_id', $user->id)) : null,
            'team' => $team,
            'forName' => $forName,
            'history' => (clone $historyQuery)->orderByDesc('date')->limit($this->contactDays)->get(),
            'historyMore' => (clone $historyQuery)->count() > $this->contactDays,
        ];
    }

    /**
     * The things this user can start from here, in one click.
     *
     * An Admission Officer holds neither `revenue.view` nor `reports.view`, so
     * both money rows and both charts are correctly hidden from them — which
     * left the front door of the application as three tiles above half a screen
     * of nothing. Rather than show them figures the permission model says are
     * not theirs, give them the jobs that are: the dashboard is the first screen
     * after sign-in, and starting work from it should not mean navigating to a
     * list to look for a button.
     *
     * Permission-gated per tile, so an Administrator sees the same row and a
     * future read-only role sees none of it and the section disappears.
     *
     * @return list<array{href:string,icon:string,label:string,sub:string}>
     */
    private function quickActions($user): array
    {
        $all = [
            ['perm' => 'registrations.create', 'route' => route('registrations', ['new' => 1]),
                'icon' => 'registrations', 'label' => 'New registration', 'sub' => 'Enrol a student on a course'],
            ['perm' => 'attendance.manage', 'route' => route('attendance'),
                'icon' => 'check-circle', 'label' => 'Take the register', 'sub' => 'Mark today’s class'],
            ['perm' => 'registrations.create', 'route' => route('walkins', ['new' => 1]),
                'icon' => 'students', 'label' => 'Add a student', 'sub' => 'Record a walk-in, no course yet'],
        ];

        return array_values(array_map(
            fn ($a) => ['href' => $a['route'], 'icon' => $a['icon'], 'label' => $a['label'], 'sub' => $a['sub']],
            array_filter($all, fn ($a) => $user->can($a['perm']))
        ));
    }

    public function with(): array
    {
        $user = auth()->user();
        $L = app(Ledger::class);
        $canRevenue = $user->can('revenue.view');
        $canAll = $user->can('scope.all');

        // Revenue trend bar heights (relative to the max bar).
        $trend = $L->revenueTrend($user);
        $maxTrend = max(1, ...array_column($trend, 'amount'));
        $trend = array_map(fn ($m) => $m + ['h' => max(4, round($m['amount'] / $maxTrend * 100))], $trend);

        // Revenue-by-course bar widths.
        $byCourse = $L->revenueByCourse($user);
        $maxCourse = max(1, ...(array_column($byCourse, 'amount') ?: [1]));
        $byCourse = array_map(fn ($c) => $c + ['w' => max(3, round($c['amount'] / $maxCourse * 100))], $byCourse);

        // Needs attention: overdue (all scopes) + near-full courses (admin only).
        $attention = [];
        foreach ($L->overdueChallans($user) as $ch) {
            $attention[] = [
                'kind' => 'overdue', 'badge' => '!', 'bg' => 'var(--over-bg)', 'col' => 'var(--over)',
                // Through the invoice, not through its admission. An overdue
                // charge has none, and reaching for it 500s the whole dashboard.
                'title' => $ch->student->name,
                'sub' => $ch->challan_no.' · '.$ch->subject(),
                'meta' => Format::money($ch->net_amount), 'metaColor' => 'var(--over)',
                'href' => route('challans', ['open' => $ch->id]),
            ];
        }
        foreach ($L->nearFullCourses($user) as $nf) {
            $attention[] = [
                'kind' => 'capacity', 'badge' => '▲', 'bg' => 'var(--due-bg)', 'col' => 'var(--due)',
                'title' => $nf['course']->title,
                'sub' => $nf['used'].' of '.$nf['course']->capacity.' seats filled',
                'meta' => $nf['left'].' left', 'metaColor' => 'var(--due)',
                'href' => route('courses'),
            ];
        }

        return [
            'canRevenue' => $canRevenue,
            'billed' => Format::money($L->billed($user)),
            'received' => Format::money($L->received($user)),
            'outstanding' => Format::money($L->outstanding($user)),
            'receivedPct' => $L->receivedPct($user).'%',
            'challanCount' => $L->challanCount($user),
            'activeStudents' => $L->activeStudentsCount($user),
            'studentsLabel' => $canAll ? 'Active students' : 'My active students',
            'regsThisMonth' => $L->regsThisMonth($user),
            'regsMonthLabel' => 'Registrations · '.Clock::today()->format('M'),
            'overdue' => $L->overdueCount($user),
            'trend' => $trend,
            'byCourse' => $byCourse,
            'attention' => $attention,
            'quickActions' => $this->quickActions($user),
            'contact' => $this->contactTimes($user),
            // Scoped through visibleTo, so an officer sees their own enrolments
            // and an admin sees the institute's. Money is deliberately left off
            // these rows: the fee belongs on the challan, and this panel has to
            // be safe for a viewer without `revenue.view`.
            // Ordered by created_at, matching the Registrations screen exactly.
            // `latest('id')` looked equivalent and is not: the seed backdates
            // created_at independently of insertion order, so the two screens
            // listed "most recent" in opposite orders against the same data.
            // Two surfaces answering one question differently is the defect
            // this codebase has already been burned by three times.
            'recent' => $user->can('registrations.view')
                ? Admission::visibleTo($user)->active()->with(['student', 'course'])
                    ->latest()->limit(5)->get()
                : collect(),
        ];
    }
}; ?>

<div class="container-app anim-fade">
    @if ($canRevenue)
        {{-- Revenue KPI row (spec §9.1) --}}
        <div class="grid-3" style="margin-bottom:16px">
            <div style="background:linear-gradient(135deg,var(--navy),var(--navy2));border-radius:16px;padding:20px 22px;color:#fff;box-shadow:var(--sh2)">
                <div style="font-size:var(--fs-xs);color:#b9bcdd;font-weight:600;letter-spacing:.02em;margin-bottom:8px">TOTAL BILLED</div>
                <div class="tnum" style="font-size:var(--fs-3xl);font-weight:800;letter-spacing:-.02em">{{ $billed }}</div>
                <div style="font-size:var(--fs-xs);color:#9599c4;margin-top:6px">Net of {{ $challanCount }} challans issued</div>
            </div>
            <div class="card" style="padding:20px 22px">
                <div style="display:flex;align-items:center;gap:7px;margin-bottom:8px"><span style="width:9px;height:9px;border-radius:2px;background:var(--paid)"></span><span style="font-size:var(--fs-xs);color:var(--muted);font-weight:600;letter-spacing:.02em">RECEIVED</span></div>
                <div class="tnum" style="font-size:var(--fs-3xl);font-weight:800;color:var(--paid);letter-spacing:-.02em">{{ $received }}</div>
                <div style="font-size:var(--fs-xs);color:var(--muted);margin-top:6px">{{ $receivedPct }} of billed collected</div>
            </div>
            <div class="card" style="padding:20px 22px">
                <div style="display:flex;align-items:center;gap:7px;margin-bottom:8px"><span style="width:9px;height:9px;border-radius:2px;background:var(--due)"></span><span style="font-size:var(--fs-xs);color:var(--muted);font-weight:600;letter-spacing:.02em">OUTSTANDING</span></div>
                <div class="tnum" style="font-size:var(--fs-3xl);font-weight:800;color:var(--due);letter-spacing:-.02em">{{ $outstanding }}</div>
                <div style="font-size:var(--fs-xs);color:var(--muted);margin-top:6px">Billed − Received · reconciled</div>
            </div>
        </div>
        <div style="display:flex;align-items:center;gap:10px;padding:11px 16px;background:var(--paid-bg);border:1px solid var(--paid-br);border-radius:12px;margin-bottom:22px">
            <x-icon name="check-circle" :size="17" style="color:var(--paid)" />
            <span class="tnum" style="font-size:var(--fs-sm);color:var(--paid);font-weight:500">Ledger reconciles: {{ $billed }} billed = {{ $received }} received + {{ $outstanding }} outstanding.</span>
        </div>
    @endif

    {{-- Ops KPI row (always) --}}
    <div class="grid-3" style="margin-bottom:22px">
        <div class="kpi" style="display:flex;align-items:center;gap:14px">
            <div style="width:42px;height:42px;flex:0 0 auto;border-radius:11px;background:var(--info-bg);display:flex;align-items:center;justify-content:center;color:var(--info)"><x-icon name="users" :size="21" /></div>
            <div><div class="kpi-num tnum">{{ $activeStudents }}</div><div class="kpi-label">{{ $studentsLabel }}</div></div>
        </div>
        <div class="kpi" style="display:flex;align-items:center;gap:14px">
            <div style="width:42px;height:42px;flex:0 0 auto;border-radius:11px;background:var(--iris-bg);display:flex;align-items:center;justify-content:center;color:var(--iris)"><x-icon name="spark" :size="21" /></div>
            <div><div class="kpi-num tnum">{{ $regsThisMonth }}</div><div class="kpi-label">{{ $regsMonthLabel }}</div></div>
        </div>
        <div class="kpi" style="display:flex;align-items:center;gap:14px">
            <div style="width:42px;height:42px;flex:0 0 auto;border-radius:11px;background:var(--over-bg);display:flex;align-items:center;justify-content:center;color:var(--over)"><x-icon name="alert" :size="21" /></div>
            <div><div class="kpi-num tnum">{{ $overdue }}</div><div class="kpi-label">Overdue challans</div></div>
        </div>
    </div>

    @if ($canRevenue)
        {{-- Charts --}}
        <div class="split" style="margin-bottom:22px">
            <div class="card" style="padding:20px 22px">
                <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:20px"><h3 class="panel-title">Revenue received</h3><span style="font-size:var(--fs-xs);color:var(--muted);background:var(--surface3);padding:4px 10px;border-radius:8px">2026 · monthly</span></div>
                <div style="display:flex;align-items:flex-end;gap:14px;height:170px;padding-top:10px">
                    @foreach ($trend as $m)
                        <div style="flex:1;display:flex;flex-direction:column;align-items:center;gap:8px;height:100%;justify-content:flex-end">
                            <div class="bar" style="width:100%;max-width:34px;height:{{ $m['h'] }}%;border-radius:7px 7px 0 0;background:linear-gradient(180deg,var(--orange2),var(--orange));transform-origin:bottom;animation:bbtBar .5s ease-out" title="{{ Format::money($m['amount']) }}"></div>
                            <div style="font-size:var(--fs-2xs);color:var(--faint);font-weight:600">{{ $m['mon'] }}</div>
                        </div>
                    @endforeach
                </div>
            </div>
            <div class="card" style="padding:20px 22px">
                <h3 class="panel-title" style="margin-bottom:18px">Revenue by course</h3>
                <div style="display:flex;flex-direction:column;gap:14px">
                    @forelse ($byCourse as $c)
                        <div>
                            <div style="display:flex;justify-content:space-between;margin-bottom:6px"><span style="font-size:var(--fs-xs);color:var(--ink2);font-weight:500">{{ $c['title'] }}</span><span class="tnum" style="font-size:var(--fs-xs);color:var(--muted);font-weight:600">{{ Format::money($c['amount']) }}</span></div>
                            <div class="bar"><span style="width:{{ $c['w'] }}%;background:linear-gradient(90deg,var(--navy2),var(--navy))"></span></div>
                        </div>
                    @empty
                        <div style="font-size:var(--fs-sm);color:var(--faint)">No revenue recorded yet.</div>
                    @endforelse
                </div>
            </div>
        </div>
    @endif

    {{-- Quick actions --}}
    @if ($quickActions)
        <div class="grid-3" style="margin-bottom:22px">
            @foreach ($quickActions as $qa)
                <a href="{{ $qa['href'] }}" wire:navigate class="quick-action">
                    <div class="quick-action-icon"><x-icon :name="$qa['icon']" :size="20" /></div>
                    <div style="flex:1;min-width:0">
                        <div style="font-size:var(--fs-sm);font-weight:700;color:var(--ink)">{{ $qa['label'] }}</div>
                        <div style="font-size:var(--fs-xs);color:var(--muted)">{{ $qa['sub'] }}</div>
                    </div>
                    <x-icon name="chevron-right" :size="16" style="color:var(--faint);flex:none" />
                </a>
            @endforeach
        </div>
    @endif

    {{-- Average time to contact a lead: from reaching someone's list to being
         moved to Contacted, per day. Green within 15 min, amber within the hour. --}}
    @if ($contact)
        @php
            $tone = fn ($a) => App\Models\Lead::contactTone(intdiv($a['average_seconds'], 60));
            $leadsWord = fn (int $n) => $n.' '.($n === 1 ? 'lead' : 'leads');
        @endphp
        <div class="panel" style="margin-bottom:22px">
            <div class="panel-head"><x-icon name="clock" :size="18" style="color:var(--orange)" /><h3 class="panel-title">Average time to contact leads</h3></div>

            @if ($contact['own'])
                <div class="grid-3" style="padding:16px 22px;border-bottom:1px solid var(--surface3)">
                    @foreach (['today' => 'Today', 'week' => 'Last 7 days', 'month' => 'Last 30 days'] as $key => $label)
                        @php $a = $contact['own'][$key]; @endphp
                        <div>
                            <div style="font-size:var(--fs-xs);color:var(--muted);font-weight:600;letter-spacing:.02em;margin-bottom:6px">{{ $key === 'today' ? 'YOUR AVERAGE TODAY' : strtoupper($label) }}</div>
                            @if ($a)
                                <x-ui.pill :tone="$tone($a)" class="tnum" style="font-size:var(--fs-md);font-weight:800">{{ Format::duration($a['average_seconds']) }}</x-ui.pill>
                                <div class="tnum" style="font-size:var(--fs-xs);color:var(--muted);margin-top:6px">over {{ $leadsWord($a['leads']) }}</div>
                            @else
                                <div style="font-size:var(--fs-sm);color:var(--faint)">No leads contacted</div>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif

            @if ($contact['team'] !== null)
                <div style="padding:14px 22px 4px;font-size:var(--fs-xs);color:var(--muted);font-weight:600;letter-spacing:.02em">EVERYONE · click a name for their day-by-day averages</div>
                <div class="scroll-x">
                    <table class="table table-cards">
                        <thead><tr><th>Member</th><th>Today</th><th>Last 7 days</th><th>Last 30 days</th></tr></thead>
                        <tbody>
                            @forelse ($contact['team'] as $row)
                                <tr wire:click="showContactFor({{ $row['user']->id }})" style="cursor:pointer;{{ $contactFor === $row['user']->id ? 'background:var(--surface2)' : '' }}">
                                    <td data-label="Member" style="font-weight:600;color:var(--ink)">{{ $row['user']->name }}</td>
                                    @foreach (['today' => 'Today', 'week' => 'Last 7 days', 'month' => 'Last 30 days'] as $key => $label)
                                        <td data-label="{{ $label }}" class="tnum" style="white-space:nowrap">
                                            @if ($row[$key])
                                                <x-ui.pill :tone="$tone($row[$key])">{{ Format::duration($row[$key]['average_seconds']) }}</x-ui.pill>
                                                <span style="font-size:var(--fs-2xs);color:var(--muted)">{{ $leadsWord($row[$key]['leads']) }}</span>
                                            @else
                                                —
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @empty
                                <tr><td colspan="4" class="empty-state">Nobody gets leads yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @endif

            <div style="padding:14px 22px 4px;display:flex;align-items:center;gap:10px">
                <div style="flex:1;font-size:var(--fs-xs);color:var(--muted);font-weight:600;letter-spacing:.02em">
                    {{ $contact['forName'] ? strtoupper($contact['forName']).'’S' : 'YOUR' }} DAILY AVERAGES
                </div>
                @if ($contact['forName'])
                    <button type="button" class="btn btn-ghost btn-sm" wire:click="showContactFor({{ $contactFor }})">Show mine</button>
                @endif
            </div>
            <div class="scroll-x">
                <table class="table table-cards">
                    <thead><tr><th>Day</th><th>Leads contacted</th><th>Average time to contact</th></tr></thead>
                    <tbody>
                        @forelse ($contact['history'] as $day)
                            <tr>
                                <td data-label="Day" class="tnum" style="white-space:nowrap">{{ Format::calendarDate($day->date) }}{{ $day->date->format('Y-m-d') === Clock::now()->format('Y-m-d') ? ' · today' : '' }}</td>
                                <td data-label="Leads contacted" class="tnum">{{ $day->leads }}</td>
                                <td data-label="Average time to contact" class="tnum">
                                    <x-ui.pill :tone="App\Models\Lead::contactTone(intdiv($day->average_seconds, 60))">{{ Format::duration($day->average_seconds) }}</x-ui.pill>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="empty-state">No leads contacted yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($contact['historyMore'])
                <div style="padding:12px 22px">
                    <button type="button" class="btn btn-ghost btn-sm" wire:click="moreContactDays">Show earlier days</button>
                </div>
            @endif
        </div>
    @endif

    {{-- Needs attention --}}
    <div class="panel" style="margin-bottom:22px">
        <div class="panel-head"><x-icon name="alert" :size="18" style="color:var(--orange)" /><h3 class="panel-title">Needs attention</h3></div>
        @forelse ($attention as $a)
            <a href="{{ $a['href'] }}" wire:navigate style="display:flex;align-items:center;gap:14px;padding:14px 22px;border-bottom:1px solid var(--surface3);cursor:pointer" onmouseover="this.style.background='var(--surface2)'" onmouseout="this.style.background=''">
                <div style="width:34px;height:34px;flex:0 0 auto;border-radius:9px;background:{{ $a['bg'] }};display:flex;align-items:center;justify-content:center;color:{{ $a['col'] }};font-size:var(--fs-md);font-weight:800">{{ $a['badge'] }}</div>
                <div style="flex:1;min-width:0"><div style="font-size:var(--fs-sm);font-weight:600;color:var(--ink)">{{ $a['title'] }}</div><div style="font-size:var(--fs-xs);color:var(--muted)">{{ $a['sub'] }}</div></div>
                <div class="tnum" style="font-size:var(--fs-sm);font-weight:700;color:{{ $a['metaColor'] }}">{{ $a['meta'] }}</div>
                <x-icon name="chevron-right" :size="16" style="color:var(--faint)" />
            </a>
        @empty
            <div class="empty-state">Nothing needs attention right now.</div>
        @endforelse
    </div>

    {{-- Recent registrations. Deliberately no money column: this panel renders
         for viewers without `revenue.view`, and the fee belongs on the challan
         where the permission that guards it is already enforced. --}}
    @if ($recent->isNotEmpty())
        <div class="panel">
            <div class="panel-head" style="display:flex;align-items:center;gap:12px">
                <x-icon name="registrations" :size="18" style="color:var(--iris)" />
                <h3 class="panel-title" style="flex:1">Recent registrations</h3>
                <a href="{{ route('registrations') }}" wire:navigate
                   style="font-size:var(--fs-xs);font-weight:600;color:var(--iris)">View all</a>
            </div>
            @foreach ($recent as $a)
                <a href="{{ route('registrations') }}" wire:navigate
                   style="display:flex;align-items:center;gap:14px;padding:13px 22px;border-bottom:1px solid var(--surface3)"
                   onmouseover="this.style.background='var(--surface2)'" onmouseout="this.style.background=''">
                    <x-ui.avatar :name="$a->student->name" :size="32" />
                    <div style="flex:1;min-width:0">
                        <div style="font-size:var(--fs-sm);font-weight:600;color:var(--ink)">{{ $a->student->name }}</div>
                        <div style="font-size:var(--fs-xs);color:var(--muted)">{{ $a->course->title }}</div>
                    </div>
                    <div class="tnum rec-id" style="font-size:var(--fs-2xs);font-weight:700;color:var(--iris)">{{ $a->reg_no }}</div>
                </a>
            @endforeach
        </div>
    @endif
</div>
