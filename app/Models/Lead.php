<?php

namespace App\Models;

use App\Services\LeadContactTimes;
use App\Support\Clock;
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
        'outline_shared' => 'Outline shared',
        'demo' => 'Demo / workshop',
        'interested' => 'Interested',
        'not_interested' => 'Not interested',
        'not_eligible' => 'Not eligible',
        'won' => 'Won',
        'closed' => 'Closed',
    ];

    /** Stages a lead is finished in: nobody is working it any more. */
    public const FINISHED = ['won', 'closed', 'not_interested', 'not_eligible'];

    /** The tabs on the Leads screen, each showing one or more stages. */
    public const TABS = [
        'unread' => ['Initial (Unread)', ['unread']],
        'contacted' => ['Contacted', ['contacted']],
        'outline_shared' => ['Outline shared', ['outline_shared']],
        'demo' => ['Demo / workshop', ['demo']],
        'interested' => ['Interested', ['interested']],
        'not_interested' => ['Not interested', ['not_interested']],
        'not_eligible' => ['Not eligible', ['not_eligible']],
        'won' => ['Won', ['won']],
        'closed' => ['Closed', ['closed']],
    ];

    protected $fillable = [
        'name', 'phone', 'email', 'source', 'external_id', 'course_interest',
        'notes', 'stage', 'stage_changed_at', 'created_by',
        'assigned_to', 'assigned_at', 'contacted_by', 'contacted_at',
        'comment', 'commented_by', 'commented_at',
    ];

    protected $casts = [
        'stage_changed_at' => 'datetime',
        'assigned_at' => 'datetime',
        'contacted_at' => 'datetime',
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
     */
    public function scopeVisibleTo(Builder $q, User $user): Builder
    {
        if ($user->hasPermission('leads.all')) {
            return $q;
        }

        return $q->where(fn ($w) => $w->where('assigned_to', $user->id)->orWhereNull('assigned_to'));
    }

    /** Leads still being worked: not won, closed, not interested or not eligible. */
    public function scopeOpen(Builder $q): Builder
    {
        return $q->whereNotIn('stage', self::FINISHED);
    }

    public function stageLabel(): string
    {
        return self::STAGES[$this->stage] ?? $this->stage;
    }
}
