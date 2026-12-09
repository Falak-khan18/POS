<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person's average time to contact a lead, for one day.
 * Written only by App\Services\LeadContactTimes.
 */
class LeadContactAverage extends Model
{
    protected $fillable = ['user_id', 'date', 'leads', 'total_seconds', 'average_seconds'];

    protected $casts = [
        'date' => 'date',
        'leads' => 'integer',
        'total_seconds' => 'integer',
        'average_seconds' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
