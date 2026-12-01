<?php

namespace App\Models;

use Database\Factories\TeamFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Laravel\Jetstream\Events\TeamCreated;
use Laravel\Jetstream\Events\TeamDeleted;
use Laravel\Jetstream\Events\TeamUpdated;
use Laravel\Jetstream\Team as JetstreamTeam;

/**
 * @property int|null $weekly_ordinary_hours above it, timesheet time is flagged as overtime (R-32 Phase 6a)
 * @property string|null $timezone the business's own IANA time zone; null uses HR_LOCAL_TIMEZONE (LocalTime)
 * @property-read User $owner
 * @property-read Collection<int, User> $users
 * @property-read Collection<int, TeamInvitation> $teamInvitations
 *
 * @method \Illuminate\Database\Eloquent\Relations\BelongsTo<User, $this> owner()
 * @method \Illuminate\Database\Eloquent\Relations\BelongsToMany<User, $this> users()
 * @method HasMany<TeamInvitation, $this> teamInvitations()
 * @method \Illuminate\Support\Collection<int, User> allUsers()
 */
class Team extends JetstreamTeam
{
    /** @use HasFactory<TeamFactory> */
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'personal_team',
    ];

    /**
     * The event map for the model.
     *
     * @var array<string, class-string>
     */
    protected $dispatchesEvents = [
        'created' => TeamCreated::class,
        'updated' => TeamUpdated::class,
        'deleted' => TeamDeleted::class,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'personal_team' => 'boolean',
            'weekly_ordinary_hours' => 'integer',
        ];
    }

    /** EA-2 (D-02): the tables whose rows are a business's employment records (statutory retention, BCEA s31). */
    public const HR_RECORD_TABLES = ['employees', 'leave_requests', 'vacancies', 'applications', 'hr_cases', 'hr_documents', 'timesheets', 'payroll_runs', 'engagements', 'reviews'];

    /**
     * EA-2 (D-02): does this team hold employment records? Read straight from the tables (soft-deleted rows count: they are
     * still inside their retention period), so a team holding any cannot be deleted from here.
     */
    public function holdsHrRecords(): bool
    {
        foreach (self::HR_RECORD_TABLES as $table) {
            if (DB::table($table)->where('team_id', $this->id)->exists()) {
                return true;
            }
        }

        return false;
    }

    /** Linked to a company in InfoDot (never a personal workspace). */
    public function isInfoDotCompany(): bool
    {
        return ! $this->personal_team && filled($this->infodot_team_uuid);
    }

    /**
     * EA-1 (T-04): may this team recruit (publish roles on the public board, count as an "employer" for profile visibility)?
     * Under enforced InfoDot sign-in only a company InfoDot knows does: every person owns a personal workspace, so letting
     * those recruit would make "employers only" mean "anyone" and open the board to roles no business stands behind. A
     * personal workspace keeps every other HR feature InfoDot entitles it to. Without InfoDot sign-in (local development and
     * the test suite) every team may.
     */
    public function recruits(): bool
    {
        return ! config('dotsso.enabled') || $this->isInfoDotCompany();
    }

    /** @param  Builder<Team>  $query */
    public function scopeRecruiting(Builder $query): void
    {
        $query->when(config('dotsso.enabled'), fn (Builder $q) => $q->where('personal_team', false)->whereNotNull('infodot_team_uuid'));
    }

    protected static function booted(): void
    {
        // Every team starts with the default leave types (editable at /leave-types).
        static::created(fn (Team $team) => LeaveType::seedDefaults($team));
    }

    /**
     * The owner and every member with the admin role — the people HR notices go to. One query
     * on the membership table, so callers never load each member's teams to ask.
     *
     * @return Collection<int, User>
     */
    public function administrators(): Collection
    {
        $ids = DB::table('team_user')->where('team_id', $this->id)->where('role', 'admin')->pluck('user_id')->push($this->user_id);

        return User::query()->whereIn('id', $ids->unique()->all())->get();
    }

    /** @return array<int, string> member user id => Jetstream role key */
    public function memberRoles(): array
    {
        return DB::table('team_user')->where('team_id', $this->id)->pluck('role', 'user_id')->all();
    }

    /** @return HasMany<LeaveType, $this> */
    public function leaveTypes(): HasMany
    {
        return $this->hasMany(LeaveType::class);
    }

    /** @return HasMany<Position, $this> */
    public function positions(): HasMany
    {
        return $this->hasMany(Position::class);
    }

    /** @return HasMany<Employee, $this> */
    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }

    /** @return HasMany<LeaveRequest, $this> */
    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class);
    }
}
