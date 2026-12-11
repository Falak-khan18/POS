<?php

namespace App\Models;

use App\Support\Clock;
use App\Support\Format;
use Carbon\CarbonInterface;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;

/**
 * A staff login (spec §2.1). Role is a thin string key into `roles`; all access
 * derives from the role's permission set, never from the role name.
 *
 * Soft-deleted rather than deleted: a removed officer's name still has to
 * resolve on every admission they ever signed (`admissions.enrolled_by` is the
 * source of truth for who registered whom, and is never editable). Permanent
 * removal is the super admin's separate, password-confirmed purge.
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, SoftDeletes;

    protected $fillable = [
        'name', 'username', 'email', 'phone', 'password',
        'role_id', 'is_active', 'must_reset_password',
    ];

    protected $hidden = [
        'password', 'remember_token',
        'two_factor_secret', 'two_factor_recovery_codes',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'receives_leads' => 'boolean',
            'must_reset_password' => 'boolean',
            'last_login_at' => 'datetime',
            'deactivated_at' => 'datetime',
        ];
    }

    // ---- Shift -------------------------------------------------------------

    /** The days of the week, ISO numbered, with the letter each shows as. */
    public const SHIFT_DAYS = ['1' => 'Mon', '2' => 'Tue', '3' => 'Wed', '4' => 'Thu', '5' => 'Fri', '6' => 'Sat', '7' => 'Sun'];

    /**
     * Whether they are on shift at $at (now by default), on the institute's
     * clock. A shift that ends before it starts runs past midnight and counts
     * as the day it started; one that ends when it starts lasts all day.
     */
    public function onShift(?CarbonInterface $at = null): bool
    {
        $t = Clock::local($at ?? now());
        $start = $this->shift_start ?: '10:00';
        $end = $this->shift_end ?: '20:00';
        $days = (string) ($this->shift_days ?? '1234567');
        $works = fn (CarbonInterface $day) => str_contains($days, (string) $day->dayOfWeekIso);
        $hm = $t->format('H:i');

        if ($start === $end) {
            return $works($t);
        }
        if ($start < $end) {
            return $works($t) && $hm >= $start && $hm < $end;
        }

        // Past midnight: the evening part is today's shift, the early hours yesterday's.
        return $hm >= $start ? $works($t) : ($hm < $end && $works($t->copy()->subDay()));
    }

    /**
     * When their shift time starts counting for something that reached them at
     * $at: $at itself if they were on shift, otherwise the start of their next
     * shift. With no working days at all, $at.
     */
    public function shiftStartFor(CarbonInterface $at): Carbon
    {
        $at = Carbon::instance($at);
        if ($this->onShift($at)) {
            return $at->copy();
        }

        $local = Clock::local($at);
        $days = (string) ($this->shift_days ?? '1234567');
        $start = $this->shift_start ?: '10:00';
        [$h, $m] = array_map('intval', explode(':', $this->shift_start === $this->shift_end ? '00:00' : $start));

        for ($d = 0; $d <= 7; $d++) {
            $candidate = $local->copy()->startOfDay()->addDays($d)->setTime($h, $m);
            if ($candidate->greaterThan($local) && str_contains($days, (string) $candidate->dayOfWeekIso)) {
                return $candidate->utc();
            }
        }

        return $at->copy();
    }

    /** "10:00–20:00 · Mon–Sat" style, for the screens. */
    public function shiftLabel(): string
    {
        $days = (string) ($this->shift_days ?? '1234567');
        $names = collect(self::SHIFT_DAYS)->only(str_split($days))->values();
        $daysLabel = match (true) {
            strlen($days) === 7 => 'every day',
            $days === '' => 'no days',
            default => $names->implode(' '),
        };
        $hours = $this->shift_start === $this->shift_end ? 'all day' : $this->shift_start.'–'.$this->shift_end;

        return $hours.' · '.$daysLabel;
    }

    // ---- Relationships -----------------------------------------------------

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /** Admissions this user created (the scoping anchor). */
    public function admissionsEnrolled(): HasMany
    {
        return $this->hasMany(Admission::class, 'enrolled_by');
    }

    /** Student records this user first created. */
    public function studentsCreated(): HasMany
    {
        return $this->hasMany(Student::class, 'created_by');
    }

    // ---- Permissions -------------------------------------------------------

    /** True when the user's role grants $key. Underlies Gate::before / can(). */
    public function hasPermission(string $key): bool
    {
        return (bool) $this->role?->hasPermission($key);
    }

    // ---- Display -----------------------------------------------------------

    public function initials(): string
    {
        return Format::initials($this->name);
    }

    public function roleLabel(): string
    {
        return $this->role?->name ?? '';
    }
}
