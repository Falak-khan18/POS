<?php

namespace App\Models;

use App\Services\LeadContactTimes;
use App\Support\Clock;
use App\Support\Contact;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A prospect working its way towards enrolment. See the leads migration.
 */
class Lead extends Model
{
    use SoftDeletes;

    /** Every stage a lead can be in, with its label, in pipeline order. */
    public const STAGES = [
        'unread' => 'Unread',
        'contacted' => 'Contacted',
        'not_answering' => 'Not answering',
        'outline_shared' => 'Outline shared',
        'demo' => 'Demo / workshop',
        'interested' => 'Interested',
        'low_cost' => 'Low cost',
        'not_interested' => 'Not interested',
        'not_eligible' => 'Not eligible',
        'won' => 'Won',
        'closed' => 'Closed',
    ];

    /** Stages a lead is finished in: nobody is working it any more. */
    public const FINISHED = ['won', 'closed', 'not_interested', 'not_eligible'];

    /**
     * The tabs on the Leads screen, each a step of the work and the stages it
     * covers. The exact stage shows on each lead; why is in its comment.
     */
    public const TABS = [
        'unread' => ['New', ['unread']],
        'contacted' => ['Contacted', ['contacted']],
        // On its own, as it is the list of people to call back.
        'not_answering' => ['Not answering', ['not_answering']],
        'follow_up' => ['Follow-up', ['outline_shared', 'demo', 'interested', 'low_cost']],
        'won' => ['Won', ['won']],
        'closed' => ['Closed', ['not_interested', 'not_eligible', 'closed']],
    ];

    /**
     * The Follow up now list: not a stage but a pick from several, so it is
     * kept out of TABS. See scopeDue().
     */
    public const DUE_TAB = 'due';

    public const DUE_LABEL = 'Follow up now';

    /** Days without a word after which a Follow-up lead is due another. */
    public const FOLLOW_UP_DAYS = 3;

    /** How far back the Leads screen and its export look, by when a lead came in. */
    public const PERIODS = [
        'today' => 'Today',
        'yesterday' => 'Yesterday',
        'week' => 'Last 7 days',
        '2weeks' => 'Last 2 weeks',
        'month' => 'Last month',
        '3months' => 'Last 3 months',
        '6months' => 'Last 6 months',
        'year' => 'Last year',
    ];

    protected $fillable = [
        'name', 'phone', 'email', 'source', 'external_id', 'course_interest',
        'notes', 'stage', 'stage_changed_at', 'created_by',
        'assigned_to', 'assigned_at', 'queued_at', 'contacted_by', 'contacted_at', 'followed_up_at',
        'comment', 'commented_by', 'commented_at',
    ];

    protected $casts = [
        'stage_changed_at' => 'datetime',
        'assigned_at' => 'datetime',
        'queued_at' => 'datetime',
        'contacted_at' => 'datetime',
        'followed_up_at' => 'datetime',
        'meta_reported_at' => 'datetime',
        'commented_at' => 'datetime',
    ];

    /**
     * Whenever a lead is handed to somebody (or to nobody), note when.
     * Bulk query updates skip this, so those set assigned_at themselves.
     */
    protected static function booted(): void
    {
        static::saving(function (Lead $lead) {
            if ($lead->isDirty('assigned_to') && ! $lead->isDirty('assigned_at')) {
                $lead->assigned_at = $lead->assigned_to === null ? null : now();
            }
            // Once somebody has it, it is no longer waiting for a shift.
            if ($lead->assigned_to !== null) {
                $lead->queued_at = null;
            }
            // A lead past Initial (Unread) has been contacted. Noted once, by
            // whoever moved it, or its assignee when nobody is logged in.
            if ($lead->stage !== 'unread' && $lead->contacted_at === null) {
                $lead->contacted_at = now();
                $lead->contacted_by ??= auth()->id() ?? $lead->assigned_to;
            }
        });

        // Keep the contacter's average time to contact for that day up to
        // date, and the day it used to count on if it has moved.
        static::saved(function (Lead $lead) {
            if (! $lead->wasRecentlyCreated && ! $lead->wasChanged(['contacted_by', 'contacted_at', 'assigned_at'])) {
                return;
            }
            $times = app(LeadContactTimes::class);
            $pairs = [
                [$lead->getOriginal('contacted_by'), $lead->getOriginal('contacted_at')],
                [$lead->contacted_by, $lead->contacted_at],
            ];
            $done = [];
            foreach ($pairs as [$by, $at]) {
                if ($by === null || $at === null) {
                    continue;
                }
                $day = Clock::local($at)->format('Y-m-d');
                if (! isset($done[$by.'|'.$day])) {
                    $done[$by.'|'.$day] = true;
                    $times->record((int) $by, $day);
                }
            }
        });
    }

    /**
     * The colour a wait before contact is shown in: green within 15 minutes,
     * amber within the hour, red after that.
     */
    public static function contactTone(int $minutes): string
    {
        return $minutes <= 15 ? 'paid' : ($minutes <= 60 ? 'unpaid' : 'overdue');
    }

    /**
     * How long the lead waited to be contacted, in seconds, counting only from
     * the start of the contacter's shift: a lead that reached them at night
     * starts counting when they came on. Contacted before that shift began, it
     * waited no time at all. Null if it was not contacted, or was handed on
     * after it was contacted (that gap means nothing).
     */
    public function waitSeconds(?User $contacter = null): ?int
    {
        if ($this->assigned_at === null || $this->contacted_at === null || $this->contacted_at->lessThan($this->assigned_at)) {
            return null;
        }

        $who = $contacter ?? $this->contacter ?? $this->assignee;
        $from = $who ? $who->shiftStartFor($this->assigned_at) : $this->assigned_at;

        return max(0, $this->contacted_at->getTimestamp() - $from->getTimestamp());
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Whose list the lead is on. Removed staff still resolve to a name. */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to')->withTrashed();
    }

    /** The login that moved the lead to Contacted. */
    public function contacter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'contacted_by')->withTrashed();
    }

    /** Who wrote the comment. */
    public function commenter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'commented_by')->withTrashed();
    }

    /**
     * Staff see the leads assigned to them, and the earlier leads nobody has
     * been given yet (from before the rotation); leads.all sees everyone's.
     * Whoever first works one of those earlier leads takes it (see move()).
     * A lead waiting for somebody to come on shift (queued_at) is nobody's
     * yet, so staff do not see it: whoever grabbed it early would have a wait
     * of nothing to show for it.
     */
    public function scopeVisibleTo(Builder $q, User $user): Builder
    {
        if ($user->hasPermission('leads.all')) {
            return $q;
        }

        return $q->where(fn ($w) => $w->where('assigned_to', $user->id)
            ->orWhere(fn ($n) => $n->whereNull('assigned_to')->whereNull('queued_at')));
    }

    /**
     * Whether the lead may go to that stage from the one it is in. Out of
     * Initial (Unread) the only way is Contacted; from there on, anywhere.
     */
    public function canMoveTo(string $stage): bool
    {
        return $this->stage !== 'unread' || in_array($stage, ['unread', 'contacted'], true);
    }

    /**
     * The leads one tab of the Leads screen lists: those in one of its stages
     * now. A lead moved on from Contacted leaves that tab, though who contacted
     * it and when stay noted on it.
     */
    public function scopeInTab(Builder $q, string $tab): Builder
    {
        if ($tab === self::DUE_TAB) {
            return $q->due(Setting::current()->lead_news_at);
        }

        return $q->whereIn('stage', self::TABS[$tab][1] ?? [$tab]);
    }

    /** The name of a tab, or null if there is no such tab. */
    public static function tabLabel(string $tab): ?string
    {
        return $tab === self::DUE_TAB ? self::DUE_LABEL : (self::TABS[$tab][0] ?? null);
    }

    /**
     * Leads to get back to now: those in Follow-up (outline shared, demo,
     * interested, low cost) nobody has touched for FOLLOW_UP_DAYS, and, once
     * there is news, all of those and the not eligible ones who have not been
     * told it. Following a lead up, or moving it, takes it off the list.
     */
    public function scopeDue(Builder $q, ?CarbonInterface $newsAt): Builder
    {
        $untouchedSince = fn ($w, CarbonInterface $at) => $w
            ->whereRaw('coalesce(stage_changed_at, leads.created_at) < ?', [$at->format('Y-m-d H:i:s')])
            ->where(fn ($f) => $f->whereNull('followed_up_at')->orWhere('followed_up_at', '<', $at));

        $quiet = now()->subDays(self::FOLLOW_UP_DAYS);
        $since = $newsAt && $newsAt->greaterThan($quiet) ? $newsAt : $quiet;

        return $q->where(fn ($w) => $w
            ->where(fn ($f) => $untouchedSince($f->whereIn('stage', self::TABS['follow_up'][1]), $since))
            ->when($newsAt, fn ($w) => $w->orWhere(
                fn ($f) => $untouchedSince($f->where('stage', 'not_eligible'), $newsAt))));
    }

    /** Whether the lead was last touched before the news, so has not been told it. */
    public function awaitsNews(?CarbonInterface $newsAt): bool
    {
        $touched = collect([$this->stage_changed_at ?? $this->created_at, $this->followed_up_at])->filter()->max();

        return $newsAt !== null && ($touched === null || $touched->lessThan($newsAt));
    }

    /**
     * The chosen period as [from, until) UTC instants, or null for any time.
     * Days are the institute's days (Clock::tz()), not UTC ones: a lead sent at
     * 02:00 in Lahore counts as today's.
     */
    public static function periodBounds(string $period): ?array
    {
        if (! isset(self::PERIODS[$period])) {
            return null;
        }

        $today = Clock::now()->startOfDay();

        $from = match ($period) {
            'today' => $today->copy(),
            'yesterday' => $today->copy()->subDay(),
            'week' => $today->copy()->subDays(6),
            '2weeks' => $today->copy()->subDays(13),
            'month' => $today->copy()->subMonthNoOverflow(),
            '3months' => $today->copy()->subMonthsNoOverflow(3),
            '6months' => $today->copy()->subMonthsNoOverflow(6),
            'year' => $today->copy()->subYear(),
        };

        return [$from->utc(), $period === 'yesterday' ? $today->copy()->utc() : null];
    }

    /**
     * The Leads screen's filters, shared with its export so the file holds
     * the same leads the screen shows.
     *
     * $owner is '' for everything visible, 'none' for unassigned, 'mine'
     * (staff), or a user id (leads.all). $period is '' or a key of PERIODS.
     */
    public function scopeFilteredFor(Builder $q, User $user, string $owner = '', string $period = ''): Builder
    {
        $seeAll = $user->can('leads.all');
        $since = self::periodBounds($period);

        return $q->visibleTo($user)
            ->when($since, fn ($q) => $q->where('leads.created_at', '>=', $since[0])
                ->when($since[1], fn ($q) => $q->where('leads.created_at', '<', $since[1])))
            ->when($owner === 'none', fn ($q) => $q->whereNull('assigned_to'))
            ->when(! $seeAll && $owner === 'mine', fn ($q) => $q->where('assigned_to', $user->id))
            ->when($seeAll && ctype_digit($owner), fn ($q) => $q->where('assigned_to', (int) $owner));
    }

    /** Leads whose name, phone, email or course interest contains $term. */
    public function scopeSearch(Builder $q, string $term): Builder
    {
        $term = trim($term);

        return $q->when($term !== '', fn ($q) => $q->where(fn ($w) => $w
            ->where('name', 'like', '%'.$term.'%')
            ->orWhere('phone', 'like', '%'.$term.'%')
            ->orWhere('email', 'like', '%'.$term.'%')
            ->orWhere('course_interest', 'like', '%'.$term.'%')));
    }

    /** Leads still being worked: not won, closed, not interested or not eligible. */
    public function scopeOpen(Builder $q): Builder
    {
        return $q->whereNotIn('stage', self::FINISHED);
    }

    /**
     * A link that opens WhatsApp on a chat with the lead, the message already
     * typed, ready for staff to press Send. Null without a phone number
     * WhatsApp can reach.
     *
     * The message is $template with {name}, {course}, {institute} and
     * {officer} filled in. The officer is whoever is sending: WhatsApp sends
     * from the number logged in on their device, not one the link can choose.
     */
    public function whatsappUrl(string $template, string $institute, string $officer = ''): ?string
    {
        $phone = Contact::normalizePhone((string) $this->phone);
        if ($phone === null) {
            return null;
        }

        $text = strtr($template, [
            '{name}' => trim((string) $this->name),
            '{course}' => trim((string) $this->course_interest) ?: 'our courses',
            '{institute}' => trim($institute) ?: 'our institute',
            '{officer}' => trim($officer) ?: 'the admissions team',
        ]);

        return 'https://wa.me/'.preg_replace('/\D+/', '', $phone).'?text='.rawurlencode($text);
    }

    /**
     * The same chat and message, opened straight in WhatsApp Web. For PCs: the
     * wa.me link stops there on a page asking which WhatsApp to continue in.
     */
    public static function whatsappWebUrl(string $whatsappUrl): string
    {
        return str_replace(['https://wa.me/', '?text='], ['https://web.whatsapp.com/send?phone=', '&text='], $whatsappUrl);
    }

    public function stageLabel(): string
    {
        return self::STAGES[$this->stage] ?? $this->stage;
    }
}
